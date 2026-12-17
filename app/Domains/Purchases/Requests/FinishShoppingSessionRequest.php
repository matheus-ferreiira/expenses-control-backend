<?php

namespace App\Domains\Purchases\Requests;

use App\Http\Requests\BaseFormRequest;
use Illuminate\Validation\Rule;

class FinishShoppingSessionRequest extends BaseFormRequest
{
    public function rules(): array
    {
        $userId = $this->user()->id;
        $owned = fn (string $table) => Rule::exists($table, 'id')->where('user_id', $userId)->whereNull('deleted_at');

        return [
            'total' => ['required', 'numeric', 'min:0', 'max:9999999.99'],
            // The expense goes to one of the user's own accounts OR cards
            'bank_account_id' => ['sometimes', 'nullable', 'uuid', $owned('bank_accounts'), 'prohibits:credit_card_id'],
            'credit_card_id' => ['sometimes', 'nullable', 'uuid', $owned('credit_cards')],
            'category_id' => ['sometimes', 'nullable', 'uuid', Rule::exists('transaction_categories', 'id')
                ->where('user_id', $userId)->where('type', 'expense')->whereNull('deleted_at')],
        ];
    }

    public function messages(): array
    {
        return [
            'bank_account_id.exists' => 'Escolha uma das suas contas.',
            'credit_card_id.exists' => 'Escolha um dos seus cartões.',
            'category_id.exists' => 'Escolha uma categoria de despesa.',
            'bank_account_id.prohibits' => 'Escolha a conta ou o cartão, não os dois.',
        ];
    }
}
