<?php

namespace App\Domains\Finance\Resources;

use App\Domains\Finance\Models\Budget;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The budget record: the day-to-day limit of each category for the month. What was spent, the fixed bills and the
 * leftover are not here: they come from GET budgets/plan (BudgetPlan), the only place that adds them up.
 */
class BudgetResource extends JsonResource
{
    public function __construct(Budget $resource)
    {
        parent::__construct($resource);
    }

    public function toArray(Request $request): array
    {
        /** @var Budget $budget */
        $budget = $this->resource;

        return [
            'id' => $budget->id,
            'month' => $budget->month,
            'year' => $budget->year,
            'is_template' => $budget->is_template,
            'items' => $budget->items->map(fn ($item) => [
                'id' => $item->id,
                'category_id' => $item->category_id,
                'category_name' => $item->category?->name,
                'category_color' => $item->category?->color,
                'category_icon' => $item->category?->icon,
                'amount' => (float) $item->amount,
            ])->values(),
            'created_at' => $budget->created_at,
            'updated_at' => $budget->updated_at,
        ];
    }
}
