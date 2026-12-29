<?php

namespace App\Domains\Finance\Requests;

use App\Http\Requests\BaseFormRequest;
use Illuminate\Validation\Rule;

/**
 * Limits above what the month can afford are allowed: the plan (GET budgets/plan) shows the leftover going
 * negative instead of refusing the save.
 */
class UpdateBudgetRequest extends BaseFormRequest
{
    public function rules(): array
    {
        return [
            'base_amount' => ['sometimes', 'numeric', 'min:0', 'max:9999999999'],
            'is_template' => ['sometimes', 'boolean'],
            'items' => ['sometimes', 'array'],
            'items.*.category_id' => ['required_with:items', 'uuid', Rule::exists('transaction_categories', 'id')->where('user_id', $this->user()->id)->where('type', 'expense')],
            'items.*.amount' => ['required_with:items', 'numeric', 'min:0.01', 'max:9999999999'],
            'items.*.percentage' => ['sometimes', 'numeric', 'min:0', 'max:100'],
        ];
    }
}
