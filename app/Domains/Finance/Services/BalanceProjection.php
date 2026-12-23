<?php

namespace App\Domains\Finance\Services;

use App\Domains\Finance\Enums\TransactionType;
use App\Domains\Finance\Models\Budget;
use App\Domains\Finance\Models\Transaction;
use App\Models\User;
use Carbon\Carbon;

/**
 * "Próximos meses" on the overview: the available balance at the end of this month and the next ones.
 *
 * - balance: only what is recorded or scheduled, the same number the Saldo card shows for that month
 *   (BankAccountService::getHistoricalBalance: balance + forecasts − card statements due by then).
 * - day_to_day: what the month's budget still leaves to spend after what is already recorded or scheduled in each
 *   category (a 700 rent forecast inside a 700 housing limit adds nothing). A month without its own budget uses the
 *   latest one before it. No budget at all: null, and the screen shows the scheduled part only.
 * - balance_with_day_to_day: balance minus every month's day_to_day up to that one.
 *
 * The day-to-day estimate is taken in the month it is spent, also for what goes on the card (whose bill really
 * leaves the account the month after): the estimate errs on the careful side.
 */
final class BalanceProjection
{
    public function __construct(
        private readonly BankAccountService $accounts,
        private readonly FinancialEffects $effects,
    ) {}

    /**
     * @return array{has_budget: bool, months: list<array{month: string, balance: float, day_to_day: float|null, balance_with_day_to_day: float|null, budget_month: string|null}>}
     */
    public function forUser(User $user, int $months = 6): array
    {
        $first = Carbon::parse(UserClock::today($user))->startOfMonth();
        $last = $first->copy()->addMonthsNoOverflow($months - 1)->endOfMonth();

        // Latest first: the budget in force in a month is the first one at or before it.
        $budgets = Budget::with('items')->forUser($user->id)
            ->whereRaw('year * 100 + month <= ?', [$last->year * 100 + $last->month])
            ->orderByDesc('year')->orderByDesc('month')
            ->get();

        // What each category already has in each month: spent so far and still scheduled (own share only).
        $covered = [];
        Transaction::forUser($user->id)
            ->where('type', TransactionType::Expense->value)
            ->whereNotNull('category_id')
            ->whereBetween('transaction_date', [$first->toDateString(), $last->toDateString()])
            ->get()
            ->each(function (Transaction $t) use (&$covered) {
                $ym = $t->transaction_date->format('Y-m');
                $covered[$ym][$t->category_id] = ($covered[$ym][$t->category_id] ?? 0) + $this->effects->economic($t)['expense'];
            });

        $rows = [];
        $spentAhead = 0;
        foreach (range(0, $months - 1) as $offset) {
            $month = $first->copy()->addMonthsNoOverflow($offset);
            $ym = $month->format('Y-m');
            $balance = (int) round($this->accounts->getHistoricalBalance($user, $month->year, $month->month)['projected_balance'] * 100);

            $budget = $budgets->first(fn (Budget $b) => $b->year * 100 + $b->month <= $month->year * 100 + $month->month);
            $dayToDay = null;
            if ($budget) {
                $dayToDay = $budget->items->sum(fn ($item) => max(0, FinancialEffects::cents((string) $item->amount) - ($covered[$ym][$item->category_id] ?? 0)));
                $spentAhead += $dayToDay;
            }

            $rows[] = [
                'month' => $ym,
                'balance' => $balance / 100,
                'day_to_day' => $dayToDay === null ? null : $dayToDay / 100,
                'balance_with_day_to_day' => $dayToDay === null ? null : ($balance - $spentAhead) / 100,
                'budget_month' => $budget ? sprintf('%04d-%02d', $budget->year, $budget->month) : null,
            ];
        }

        return ['has_budget' => $budgets->isNotEmpty(), 'months' => $rows];
    }
}
