<?php

namespace App\Domains\Finance\Requests;

use App\Http\Requests\BaseFormRequest;
use Illuminate\Validation\Rule;

/**
 * Limits above what the month can afford are allowed: the plan (GET budgets/plan) shows the leftover going
 * negative instead of refusing the save.
 */
class StoreBudgetRequest extends BaseFormRequest
{
    public function rules(): array
    {
        return [
            'month' => ['required', 'integer', 'min:1', 'max:12',
                // One budget per month (D-24): a duplicate used to fail with a 500.
                Rule::unique('budgets')->where('user_id', $this->user()->id)->where('year', (int) $this->input('year'))],
            'year' => ['required', 'integer', 'min:2000', 'max:2100'],
            // Optional: what comes in is read from the month's income (BudgetPlan)
            'base_amount' => ['sometimes', 'numeric', 'min:0', 'max:9999999999'],
            'is_template' => ['sometimes', 'boolean'],
            'items' => ['sometimes', 'array'],
            'items.*.category_id' => ['required_with:items', 'uuid', Rule::exists('transaction_categories', 'id')->where('user_id', $this->user()->id)->where('type', 'expense')],
            'items.*.amount' => ['required_with:items', 'numeric', 'min:0.01', 'max:9999999999'],
            'items.*.percentage' => ['sometimes', 'numeric', 'min:0', 'max:100'],
        ];
    }

    public function messages(): array
    {
        return ['month.unique' => 'Já existe um orçamento para este mês. Edite o existente.'];
    }
}
