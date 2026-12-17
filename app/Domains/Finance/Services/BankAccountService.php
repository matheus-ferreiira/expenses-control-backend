<?php

namespace App\Domains\Finance\Services;

use App\Domains\Finance\DTOs\BankAccountDTO;
use App\Domains\Finance\Enums\TransactionType;
use App\Domains\Finance\Models\BankAccount;
use App\Domains\Finance\Models\CreditCard;
use App\Domains\Finance\Models\Transaction;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class BankAccountService
{
    public function list(User $user): Collection
    {
        // Return ALL accounts (active + archived) so the frontend can show archived separately.
        // The frontend filters via activeAccounts/archivedAccounts computed properties.
        return BankAccount::forUser($user->id)->with('creditCards')->get();
    }

    public function create(User $user, BankAccountDTO $dto): BankAccount
    {
        $account = BankAccount::create([
            'user_id' => $user->id,
            'name' => $dto->name,
            'type' => $dto->type,
            'bank_name' => $dto->bankName,
            'balance' => $dto->balance,
            'currency' => $dto->currency,
            'color' => $dto->color,
            'is_active' => $dto->isActive,
        ]);
        // Users whose balances are rebuilt from verified openings get one for the new account too,
        // so it enters the projected balance like the others (D-17).
        if (DB::table('account_balance_checkpoints')->where('user_id', $user->id)->where('kind', 'opening')->exists()) {
            DB::table('account_balance_checkpoints')->insert([
                'id' => (string) Str::uuid(), 'user_id' => $user->id, 'account_id' => $account->id,
                'observed_on' => UserClock::today($user), 'balance_cents' => FinancialEffects::cents(number_format((float) $dto->balance, 2, '.', '')),
                'kind' => 'opening', 'evidence' => 'Saldo informado ao criar a conta', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return $account;
    }

    public function update(BankAccount $account, BankAccountDTO $dto): BankAccount
    {
        $account->update([
            'name' => $dto->name,
            'type' => $dto->type,
            'bank_name' => $dto->bankName,
            'color' => $dto->color,
            'is_active' => $dto->isActive,
        ]);

        return $account;
    }

    /** An account with history is archived, never deleted: its transactions would lose their account (D-25). */
    public function delete(BankAccount $account): void
    {
        $used = Transaction::withTrashed()->where(fn ($q) => $q->where('account_id', $account->id)->orWhere('destination_account_id', $account->id))->exists()
            || DB::table('account_balance_checkpoints')->where('account_id', $account->id)->exists();
        if ($used) {
            throw ValidationException::withMessages(['account' => ['Esta conta tem lançamentos. Arquive-a para escondê-la sem perder o histórico.']]);
        }
        $account->delete();
    }

    public function getHistoricalBalance(User $user, int $year, int $month): array
    {
        // Reserve accounts (savings box, investments) are money put away: they are reported apart as
        // "reserve_balance" and stay out of the available and projected balance.
        $all = BankAccount::forUser($user->id)->active()->get();
        [$reserves, $accounts] = $all->partition(fn (BankAccount $account) => $account->isReserve());
        $reserveIds = $reserves->pluck('id')->all();
        if (DB::table('account_balance_checkpoints')->where('user_id', $user->id)->where('kind', 'opening')->exists()) {
            $date = Carbon::createFromDate($year, $month, 1)->endOfMonth()->toDateString();
            $today = UserClock::today($user);
            // Same base as the current balance (D-17): an account without a verified opening (e.g. a wallet)
            // counts with its recorded balance for today and the future, flagged as unverified.
            // Past months cannot be rebuilt for it, so there it stays out.
            $sum = fn ($balances) => $balances->sum(fn ($b) => $b['balance_cents'] ?? ($date >= $today ? FinancialEffects::cents((string) $b['current_recorded_balance']) : 0));
            $balances = $accounts->values()->map(fn ($account) => app(AccountBalanceHistory::class)->at($account, $date));
            $reserveBalances = $reserves->values()->map(fn ($account) => app(AccountBalanceHistory::class)->at($account, $date));
            $known = $sum($balances);
            $reserved = $sum($reserveBalances);
            // Overdue forecasts are still owed, so they count too (only from today on: past months are history).
            // Scheduled statement payments are covered by the statements themselves (below).
            $pending = $date < $today ? collect() : Transaction::forUser($user->id)->pending()->whereNotNull('account_id')->where('transaction_date', '<=', $date)
                ->whereRaw("COALESCE(reconciliation_status, '') <> 'conflict'")
                ->where(fn ($q) => $q->where('type', '!=', TransactionType::Transfer->value)->orWhereNull('card_id'))->get();
            $delta = 0;
            $reserveDelta = 0;
            foreach ($pending as $t) {
                $cents = FinancialEffects::cents($t->amount);
                $signed = $t->type === TransactionType::Income ? $cents : -$cents;
                if (in_array($t->account_id, $reserveIds, true)) {
                    $reserveDelta += $signed;
                } else {
                    $delta += $signed;
                }
                if ($t->type === TransactionType::Transfer && $t->destination_account_id) {
                    if (in_array($t->destination_account_id, $reserveIds, true)) {
                        $reserveDelta += $cents;
                    } else {
                        $delta += $cents;
                    }
                }
            }
            $cards = $this->cardStatementsDue($user, $date);

            return [
                'balance' => $known / 100, 'projected_balance' => ($known + $delta - $cards['cents']) / 100,
                'reserve_balance' => $reserved / 100, 'projected_reserve_balance' => ($reserved + $reserveDelta) / 100,
                'card_due' => $cards['cents'] / 100, 'card_statements' => $cards['items'],
                'accounts' => $balances->concat($reserveBalances)->values(),
                'unverified_accounts' => $balances->concat($reserveBalances)->whereNull('balance_cents')->pluck('account_id')->values(),
            ];
        }
        $currentBalance = (float) $accounts->sum('balance');
        $today = Carbon::parse(UserClock::today($user));

        $endOfMonth = Carbon::createFromDate($year, $month, 1)->endOfMonth();
        $isFutureMonth = ($year > $today->year) || ($year === $today->year && $month > $today->month);

        $incomeAfter = (float) Transaction::forUser($user->id)
            ->confirmed()
            ->where('type', TransactionType::Income)
            ->whereNull('card_id')
            ->whereNotIn('account_id', $reserveIds)
            ->where('transaction_date', '>', $endOfMonth->toDateString())
            ->sum('amount');

        $expenseAfter = (float) Transaction::forUser($user->id)
            ->confirmed()
            ->where('type', TransactionType::Expense)
            ->whereNull('card_id')
            ->whereNotIn('account_id', $reserveIds)
            ->where('transaction_date', '>', $endOfMonth->toDateString())
            ->sum('amount');

        $historicalBalance = $currentBalance - $incomeAfter + $expenseAfter;

        // Card purchases never leave an account directly: they are covered by the card statements below.
        $isCurrentMonth = $year === $today->year && $month === $today->month;
        if ($isFutureMonth || $isCurrentMonth) {
            // Current and future months: accumulate ALL pending transactions up to the end of the
            // target month, overdue ones included (they are still owed), so navigating forward
            // deducts each intermediate month's pending (e.g. July includes June+July pending).
            $pendingIncome = (float) Transaction::forUser($user->id)
                ->pending()
                ->where('type', TransactionType::Income)
                ->whereNull('card_id')
                ->whereNotIn('account_id', $reserveIds)
                ->where('transaction_date', '<=', $endOfMonth->toDateString())
                ->sum('amount');

            $pendingExpense = (float) Transaction::forUser($user->id)
                ->pending()
                ->where('type', TransactionType::Expense)
                ->whereNull('card_id')
                ->whereNotIn('account_id', $reserveIds)
                ->where('transaction_date', '<=', $endOfMonth->toDateString())
                ->sum('amount');
        } else {
            // Past months: only count pending within that specific month.
            $pendingIncome = (float) Transaction::forUser($user->id)
                ->pending()
                ->where('type', TransactionType::Income)
                ->whereNull('card_id')
                ->whereNotIn('account_id', $reserveIds)
                ->inMonth($year, $month)
                ->sum('amount');

            $pendingExpense = (float) Transaction::forUser($user->id)
                ->pending()
                ->where('type', TransactionType::Expense)
                ->whereNull('card_id')
                ->whereNotIn('account_id', $reserveIds)
                ->inMonth($year, $month)
                ->sum('amount');
        }
        $cards = $this->cardStatementsDue($user, $endOfMonth->toDateString());

        return [
            'balance' => $historicalBalance,
            'projected_balance' => $historicalBalance + $pendingIncome - $pendingExpense - $cards['cents'] / 100,
            'reserve_balance' => (float) $reserves->sum('balance'),
            'card_due' => $cards['cents'] / 100,
            'card_statements' => $cards['items'],
        ];
    }

    /**
     * What is still owed on card statements due up to $until (including overdue ones).
     * Only applies to the present and the future: past months are already settled history.
     * Also used by Hoje (DashboardService) for the bills due in the next days.
     *
     * @return array{cents: int, items: list<array{card_id: string, card_name: string, cycle: string, due_on: string, remaining_cents: int}>}
     */
    public function cardStatementsDue(User $user, string $until): array
    {
        $today = Carbon::now($user->timezone ?: 'America/Sao_Paulo')->toDateString();
        if ($until < $today) {
            return ['cents' => 0, 'items' => []];
        }
        $items = [];
        foreach (CreditCard::forUser($user->id)->where('is_active', true)->get() as $card) {
            foreach (app(CardOverview::class)->statements($card) as $statement) {
                if ($statement['remaining_cents'] > 0 && $statement['due_on'] <= $until) {
                    $items[] = ['card_id' => $card->id, 'card_name' => $card->name, 'cycle' => $statement['cycle'], 'due_on' => $statement['due_on'], 'remaining_cents' => $statement['remaining_cents']];
                }
            }
        }

        return ['cents' => array_sum(array_column($items, 'remaining_cents')), 'items' => $items];
    }

    public function getConsolidatedBalance(User $user): array
    {
        $accounts = BankAccount::forUser($user->id)->active()->get();

        [$reserves, $available] = $accounts->partition(fn (BankAccount $account) => $account->isReserve());
        $totalBalance = $available->sum('balance');
        $byCurrency = $available->groupBy('currency')->map(fn ($group) => $group->sum('balance'));

        return [
            'total' => $totalBalance,
            'reserve' => $reserves->sum('balance'),
            'by_currency' => $byCurrency,
            'accounts' => $accounts->map(fn ($a) => ['id' => $a->id, 'name' => $a->name, 'balance' => $a->balance, 'is_reserve' => $a->isReserve()])->values(),
        ];
    }

    public function createCreditCard(BankAccount $account, array $data): CreditCard
    {
        return $account->creditCards()->create([
            'user_id' => $account->user_id,
            ...$data,
            'is_active' => true,
        ]);
    }

    public function updateCreditCard(CreditCard $card, array $data): CreditCard
    {
        $card->update($data);

        return $card;
    }

    /** A card with purchases or payments is archived, never deleted (D-25). */
    public function deleteCreditCard(CreditCard $card): void
    {
        if (Transaction::withTrashed()->where('card_id', $card->id)->exists()) {
            throw ValidationException::withMessages(['card' => ['Este cartão tem compras ou pagamentos. Arquive-o para escondê-lo sem perder o histórico.']]);
        }
        $card->delete();
    }
}
