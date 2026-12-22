<?php

namespace App\Domains\Finance\Resources;

use App\Domains\Finance\Services\CardCycle;
use App\Domains\Finance\Services\FinancialEffects;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TransactionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'account_id' => $this->account_id,
            'destination_account_id' => $this->destination_account_id,
            'card_id' => $this->card_id,
            'statement_month' => $this->statement_month,
            'card_cycle' => $this->cardCycle(),
            'category_id' => $this->category_id,
            'goal_id' => $this->goal_id,
            'type' => $this->type?->value,
            'amount' => (float) $this->amount,
            'economic_kind' => $this->economic_kind,
            'classification_status' => $this->classification_status,
            'reconciliation_status' => $this->reconciliation_status,
            'economic_effect' => app(FinancialEffects::class)->economic($this->resource),
            'original_purchase_on' => $this->original_purchase_on,
            'statement_due_on' => $this->statement_due_on,
            // Statement import or created from a bank transaction ("A lançar"): cash facts locked
            'recovery_locked' => $this->import_batch_id !== null || (bool) ($this->bank_imported ?? false),
            'description' => $this->description,
            'notes' => $this->notes,
            'transaction_date' => $this->transaction_date?->toDateString(),
            'is_recurring' => $this->is_recurring,
            'recurrence_config' => $this->recurrence_config,
            'status' => $this->status?->value,
            'recurrence_group_id' => $this->recurrence_group_id,
            'installment_number' => $this->installment_number,
            'total_installments' => $this->total_installments,
            'installment_group_id' => $this->installment_group_id,
            'account' => new BankAccountResource($this->whenLoaded('account')),
            'destination_account' => new BankAccountResource($this->whenLoaded('destinationAccount')),
            'card' => new CreditCardResource($this->whenLoaded('card')),
            'category' => new TransactionCategoryResource($this->whenLoaded('category')),
            'tags' => TransactionTagResource::collection($this->whenLoaded('tags')),
            'goal' => $this->whenLoaded('goal', fn () => [
                'id' => $this->goal->id,
                'name' => $this->goal->name,
                'color' => $this->goal->color,
                'icon' => $this->goal->icon,
            ]),
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }

    /**
     * The card bill ("YYYY-MM", named by its due month) this record belongs to, by the same rule as
     * CardStatementSummary: the bill written on it, else the cycle of its date. Recovered history without a
     * bill belongs to none. Only when the card is loaded (lists load it), to stay free of extra queries.
     */
    private function cardCycle(): ?string
    {
        if ($this->card_id === null) {
            return null;
        }
        if ($this->statement_month !== null) {
            return $this->statement_month;
        }
        if ($this->import_batch_id !== null || $this->type?->value === 'transfer' || ! $this->relationLoaded('card') || $this->card === null) {
            return null;
        }

        return CardCycle::cycleFor($this->card, $this->transaction_date);
    }
}
