<?php

namespace App\Domains\Finance\Controllers;

use App\Domains\Finance\Actions\SyncBudgetCategoryLimitsAction;
use App\Domains\Finance\Models\Budget;
use App\Domains\Finance\Requests\StoreBudgetRequest;
use App\Domains\Finance\Requests\UpdateBudgetRequest;
use App\Domains\Finance\Resources\BudgetResource;
use App\Domains\Finance\Services\BudgetPlan;
use App\Http\Controllers\Controller;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Budgets hold the day-to-day limits per category. The numbers of the month (what comes in, fixed bills, day to
 * day, leftover) come from GET budgets/plan (BudgetPlan), never from the budget record.
 */
class BudgetController extends Controller
{
    public function __construct(
        private readonly SyncBudgetCategoryLimitsAction $syncCategoryLimits,
        private readonly BudgetPlan $plan,
    ) {}

    public function index(Request $request): JsonResponse
    {
        [$month, $year] = $this->monthOf($request);

        $budget = Budget::with('items.category')
            ->forUser($request->user()->id)
            ->where('month', $month)
            ->where('year', $year)
            ->first();

        return $this->success($budget ? new BudgetResource($budget) : null);
    }

    /** The month as one plan: comes in − fixed − day to day = leftover. Given also for a month without a budget. */
    public function plan(Request $request): JsonResponse
    {
        [$month, $year] = $this->monthOf($request);

        return $this->success($this->plan->forMonth($request->user(), $year, $month));
    }

    public function store(StoreBudgetRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $budget = Budget::create([
            'user_id' => $request->user()->id,
            'month' => $validated['month'],
            'year' => $validated['year'],
            // What comes in is read from the month's income (BudgetPlan); the old typed base is optional
            'base_amount' => $validated['base_amount'] ?? 0,
            'is_template' => $validated['is_template'] ?? false,
        ]);

        $this->replaceItems($budget, $validated['items'] ?? []);
        $this->syncCategoryLimits->execute($budget);

        return $this->created(new BudgetResource($budget->load('items.category')), 'Budget created');
    }

    public function update(UpdateBudgetRequest $request, Budget $budget): JsonResponse
    {
        $this->authorize('update', $budget);
        $validated = $request->validated();

        if (isset($validated['base_amount'])) {
            $budget->update(['base_amount' => $validated['base_amount']]);
        }
        if (isset($validated['is_template'])) {
            $budget->update(['is_template' => $validated['is_template']]);
        }
        if (isset($validated['items'])) {
            $budget->items()->delete();
            $this->replaceItems($budget, $validated['items']);
        }

        $this->syncCategoryLimits->execute($budget);

        return $this->success(new BudgetResource($budget->load('items.category')), 'Budget updated');
    }

    public function destroy(Budget $budget): JsonResponse
    {
        $this->authorize('delete', $budget);
        $budget->items()->delete();
        // With no items left, the category limits mirrored from this month's budget are cleared too.
        $this->syncCategoryLimits->execute($budget);
        $budget->delete();

        return $this->noContent();
    }

    public function previous(Request $request): JsonResponse
    {
        [$month, $year] = $this->monthOf($request);
        $date = Carbon::create($year, $month, 1)->subMonth();

        $budget = Budget::with('items.category')
            ->forUser($request->user()->id)
            ->where('month', $date->month)
            ->where('year', $date->year)
            ->first();

        return $this->success($budget ? new BudgetResource($budget) : null);
    }

    /** @return array{int, int} month and year from the query */
    private function monthOf(Request $request): array
    {
        $request->validate([
            'month' => ['required', 'integer', 'min:1', 'max:12'],
            'year' => ['required', 'integer', 'min:2000', 'max:2100'],
        ]);

        return [(int) $request->query('month'), (int) $request->query('year')];
    }

    /** @param list<array{category_id: string, amount: numeric, percentage?: numeric}> $items */
    private function replaceItems(Budget $budget, array $items): void
    {
        $base = (float) $budget->base_amount;
        foreach ($items as $item) {
            $budget->items()->create([
                'category_id' => $item['category_id'],
                'amount' => $item['amount'],
                'percentage' => $item['percentage'] ?? ($base > 0 ? round(($item['amount'] / $base) * 100, 2) : 0),
            ]);
        }
    }
}
