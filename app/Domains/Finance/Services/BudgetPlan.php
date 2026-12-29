<?php

namespace App\Domains\Finance\Services;

use App\Domains\Finance\Enums\TransactionStatus;
use App\Domains\Finance\Enums\TransactionType;
use App\Domains\Finance\Models\Budget;
use App\Domains\Finance\Models\FinanceGoal;
use App\Domains\Finance\Models\Transaction;
use App\Models\User;

/**
 * The month's budget as one plan (Orçamento screen and the Visão Geral category limits):
 * what comes in − fixed bills − day to day = what is left.
 *
 * - income: every income dated in the month, received or still to receive (own share: a reimbursement is not income).
 * - fixed: every expense of a fixed series or an installment plan dated in the month, on an account or on a card. It
 *   comes from what is scheduled: the user never types it into the budget.
 * - day_to_day: the budget's limits per category. A limit covers only what is not fixed, so the car installments filed
 *   under Transporte do not use up its fuel limit. A one-off still to pay inside the category counts in it.
 * - outside: what is neither fixed nor inside a category with a limit (uncategorized included).
 * - leftover: income − fixed − each limit (or what its category already used, when more) − outside.
 *
 * Amounts are the user's own share (FinancialEffects::economic), as in the reports. A card purchase counts in the
 * month it is made; the bill is only its payment and never counts again.
 */
final class BudgetPlan
{
    public function __construct(
        private readonly FinancialEffects $effects,
        private readonly FinanceReportService $reports,
    ) {}

    /** Fixed: part of a fixed series or of an installment plan. Everything else is day to day. */
    public static function isFixed(Transaction $transaction): bool
    {
        return $transaction->recurrence_group_id !== null || $transaction->installment_group_id !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function forMonth(User $user, int $year, int $month): array
    {
        $budget = Budget::with('items.category')->forUser($user->id)
            ->where('year', $year)->where('month', $month)
            ->first();

        $transactions = Transaction::forUser($user->id)
            ->inMonth($year, $month)
            ->whereIn('type', [TransactionType::Income->value, TransactionType::Expense->value])
            ->with(['category', 'account', 'card'])
            ->orderBy('transaction_date')->orderBy('created_at')
            ->get();

        $income = ['total' => 0, 'confirmed' => 0, 'pending' => 0, 'items' => []];
        $fixed = ['total' => 0, 'confirmed' => 0, 'pending' => 0, 'items' => []];
        // Day-to-day spending per category (cents): confirmed and still to pay apart
        $daily = [];
        $categories = [];

        foreach ($transactions as $t) {
            $effect = $this->effects->economic($t);
            $pending = $t->status === TransactionStatus::Pending;

            if ($t->type === TransactionType::Income) {
                if ($effect['income'] <= 0) {
                    continue;
                }
                $this->add($income, $effect['income'], $pending);
                $income['items'][] = $this->row($t, $effect['income']);

                continue;
            }

            if ($effect['expense'] <= 0) {
                continue;
            }
            if (self::isFixed($t)) {
                $this->add($fixed, $effect['expense'], $pending);
                $fixed['items'][] = [
                    ...$this->row($t, $effect['expense']),
                    'kind' => $t->installment_group_id !== null ? 'installment' : 'recurring',
                    'via' => $t->card_id !== null ? 'card' : 'account',
                    'source' => $t->card?->name ?? $t->account?->name,
                ];

                continue;
            }

            $key = $t->category_id ?? '';
            $daily[$key][$pending ? 'pending' : 'confirmed'] = ($daily[$key][$pending ? 'pending' : 'confirmed'] ?? 0) + $effect['expense'];
            $categories[$key] ??= $t->category;
        }

        // Limits: what the budget lets each category spend beyond its fixed bills
        $limited = [];
        $day = ['limits' => 0, 'planned' => 0, 'spent' => 0, 'scheduled' => 0, 'items' => []];
        foreach ($budget?->items ?? [] as $item) {
            $limit = FinancialEffects::cents((string) $item->amount);
            $spent = $daily[$item->category_id]['confirmed'] ?? 0;
            $scheduled = $daily[$item->category_id]['pending'] ?? 0;
            $used = $spent + $scheduled;
            $limited[$item->category_id] = true;

            $day['limits'] += $limit;
            $day['planned'] += max($limit, $used);
            $day['spent'] += $spent;
            $day['scheduled'] += $scheduled;
            $percentage = $limit > 0 ? round($used / $limit * 100, 2) : 0;
            $day['items'][] = [
                'category_id' => $item->category_id,
                'category_name' => $item->category?->name,
                'category_color' => $item->category?->color,
                'category_icon' => $item->category?->icon,
                'amount' => $limit / 100,
                'spent' => $spent / 100,
                'scheduled' => $scheduled / 100,
                'remaining' => max(0, $limit - $used) / 100,
                'percentage' => $percentage,
                // Spending exactly the limit (a fixed amount paid in full) is on target, not exceeded (D-36)
                'status' => $used > $limit ? 'exceeded' : ($percentage >= 70 && $used < $limit ? 'warning' : 'on_track'),
            ];
        }

        // Day to day that no limit covers
        $outside = ['total' => 0, 'confirmed' => 0, 'pending' => 0, 'uncategorized' => 0, 'categories' => []];
        foreach ($daily as $key => $parts) {
            if (isset($limited[$key])) {
                continue;
            }
            $total = ($parts['confirmed'] ?? 0) + ($parts['pending'] ?? 0);
            $outside['total'] += $total;
            $outside['confirmed'] += $parts['confirmed'] ?? 0;
            $outside['pending'] += $parts['pending'] ?? 0;
            if ($key === '') {
                $outside['uncategorized'] += $total;
            }
            $category = $categories[$key];
            $outside['categories'][] = [
                'category_id' => $key === '' ? null : $key,
                'category_name' => $category?->name ?? 'Sem categoria',
                'category_color' => $category?->color,
                'category_icon' => $category?->icon,
                'total' => $total / 100,
            ];
        }
        usort($outside['categories'], fn (array $a, array $b) => $b['total'] <=> $a['total']);

        $spending = $fixed['total'] + $day['planned'] + $outside['total'];
        $summary = $this->reports->getMonthlySummary($user, $year, $month);
        $goals = FinanceGoal::where('user_id', $user->id)->where('status', 'active')->where('monthly_contribution', '>', 0)->get();

        return [
            'month' => sprintf('%04d-%02d', $year, $month),
            'budget_id' => $budget?->id,
            'income' => $this->money($income, ['total', 'confirmed', 'pending']),
            'fixed' => $this->money($fixed, ['total', 'confirmed', 'pending']),
            'day_to_day' => $this->money($day, ['limits', 'planned', 'spent', 'scheduled']),
            'outside' => $this->money($outside, ['total', 'confirmed', 'pending', 'uncategorized']),
            'spending' => [
                'total' => $spending / 100,
                'done' => ($fixed['confirmed'] + $day['spent'] + $outside['confirmed']) / 100,
            ],
            'leftover' => ($income['total'] - $spending) / 100,
            // What the leftover already became: money put in the savings boxes and goals this month
            'saved' => ['confirmed' => (float) $summary['saved'], 'pending' => (float) $summary['pending_saved']],
            'goals' => [
                'total' => round((float) $goals->sum('monthly_contribution'), 2),
                'items' => $goals->map(fn (FinanceGoal $goal) => [
                    'id' => $goal->id,
                    'name' => $goal->name,
                    'color' => $goal->color,
                    'icon' => $goal->icon ?? 'Flag',
                    'amount' => (float) $goal->monthly_contribution,
                ])->values()->all(),
            ],
        ];
    }

    /** @param array<string, mixed> $group */
    private function add(array &$group, int $cents, bool $pending): void
    {
        $group['total'] += $cents;
        $group[$pending ? 'pending' : 'confirmed'] += $cents;
    }

    /** @return array<string, mixed> */
    private function row(Transaction $t, int $cents): array
    {
        return [
            'id' => $t->id,
            'description' => $t->description,
            'date' => $t->transaction_date->toDateString(),
            'amount' => $cents / 100,
            'status' => $t->status->value,
            'category_id' => $t->category_id,
            'category_name' => $t->category?->name,
            'category_color' => $t->category?->color,
            'category_icon' => $t->category?->icon,
        ];
    }

    /**
     * Cents to reais for the given keys; lists stay as they are.
     *
     * @param  array<string, mixed>  $group
     * @param  list<string>  $keys
     * @return array<string, mixed>
     */
    private function money(array $group, array $keys): array
    {
        foreach ($keys as $key) {
            $group[$key] = $group[$key] / 100;
        }

        return $group;
    }
}
