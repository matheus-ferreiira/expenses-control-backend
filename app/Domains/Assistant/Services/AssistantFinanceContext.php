<?php

namespace App\Domains\Assistant\Services;

use App\Domains\BankSync\Models\BankConnectionTransaction;
use App\Domains\Finance\Models\CreditCard;
use App\Domains\Finance\Models\Transaction;
use App\Domains\Finance\Services\BankAccountService;
use App\Domains\Finance\Services\CardOverview;
use App\Domains\Finance\Services\UserClock;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Str;
use Throwable;

/**
 * Read-only finance summary for the assistant: the same numbers the Visão Geral shows, already computed,
 * so the model never adds lists or invents values. It never writes and offers no finance actions.
 */
final class AssistantFinanceContext
{
    private const DAYS_AHEAD = 7;

    private const MAX_UPCOMING = 20;

    private const MAX_OVERDUE = 10;

    private const MAX_BILLS = 10;

    public function __construct(
        private readonly BankAccountService $accounts,
        private readonly CardOverview $cards,
    ) {}

    public function summary(User $user): array
    {
        try {
            return $this->build($user);
        } catch (Throwable $error) {
            // Finance trouble must not take the routine assistant down with it.
            report($error);

            return ['available' => false, 'note' => 'Resumo financeiro indisponível agora. Não cite valores.'];
        }
    }

    private function build(User $user): array
    {
        $today = Carbon::parse(UserClock::today($user), UserClock::timezone($user))->startOfDay();
        $todayDate = $today->toDateString();
        $until = $today->copy()->addDays(self::DAYS_AHEAD)->toDateString();

        // Pending expenses outside cards: card purchases are covered by the bills below.
        $pending = fn () => Transaction::forUser($user->id)->pending()->expenses()->whereNull('card_id');
        $upcoming = $pending()->whereBetween('transaction_date', [$todayDate, $until])
            ->orderBy('transaction_date')->orderBy('id')->limit(self::MAX_UPCOMING + 1)
            ->get(['description', 'transaction_date', 'amount']);
        $overdue = $pending()->where('transaction_date', '<', $todayDate)
            ->orderByDesc('transaction_date')->orderBy('id')->limit(self::MAX_OVERDUE + 1)
            ->get(['description', 'transaction_date', 'amount']);

        $bills = [];
        $openCents = 0;
        foreach (CreditCard::forUser($user->id)->where('is_active', true)->orderBy('name')->orderBy('id')->get() as $card) {
            $overview = $this->cards->get($card, $today);
            $openCents += $overview['open']['remaining_cents'];
            foreach ([...$overview['to_pay'], $overview['open']] as $statement) {
                if ($statement['remaining_cents'] > 0 && $statement['due_on'] <= $until) {
                    $bills[] = [
                        'card' => Str::limit((string) $card->name, 80),
                        'due_date' => $statement['due_on'],
                        'amount' => $statement['remaining_cents'] / 100,
                        'overdue' => $statement['due_on'] < $todayDate,
                    ];
                }
            }
        }
        usort($bills, fn (array $a, array $b) => $a['due_date'] <=> $b['due_date']);

        return [
            'currency' => 'BRL',
            'today' => $todayDate,
            'window_end' => $until,
            'available_balance' => round((float) $this->accounts->getConsolidatedBalance($user)['total'], 2),
            'expenses_due' => $this->items($upcoming->take(self::MAX_UPCOMING), $todayDate),
            'expenses_due_total' => round((float) $pending()->whereBetween('transaction_date', [$todayDate, $until])->sum('amount'), 2),
            'overdue_expenses' => $this->items($overdue->take(self::MAX_OVERDUE), $todayDate),
            'overdue_expenses_total' => round((float) $pending()->where('transaction_date', '<', $todayDate)->sum('amount'), 2),
            'card_bills_due' => array_slice($bills, 0, self::MAX_BILLS),
            'open_card_bill_total' => round($openCents / 100, 2),
            'bank_items_to_review' => BankConnectionTransaction::where('user_id', $user->id)
                ->where('review_status', BankConnectionTransaction::NEW)->count(),
            'truncated' => [
                'expenses_due' => $upcoming->count() > self::MAX_UPCOMING,
                'overdue_expenses' => $overdue->count() > self::MAX_OVERDUE,
                'card_bills_due' => count($bills) > self::MAX_BILLS,
            ],
        ];
    }

    private function items($transactions, string $today): array
    {
        return $transactions->map(fn (Transaction $transaction) => [
            'description' => Str::limit((string) $transaction->description, 120),
            'date' => $transaction->transaction_date->toDateString(),
            'amount' => round((float) $transaction->amount, 2),
        ])->values()->all();
    }
}
