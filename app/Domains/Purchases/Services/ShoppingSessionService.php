<?php

namespace App\Domains\Purchases\Services;

use App\Domains\Finance\DTOs\TransactionDTO;
use App\Domains\Finance\Enums\TransactionType;
use App\Domains\Finance\Models\Transaction;
use App\Domains\Finance\Services\TransactionService;
use App\Domains\Finance\Services\UserClock;
use App\Domains\Purchases\Models\ShoppingSession;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Finishing a shopping list can record the expense. It goes through the Finance actions like any other
 * expense (account balance, card bill, the user's "today"), and reopening the list takes that expense back,
 * so finishing again never counts the purchase twice.
 */
final class ShoppingSessionService
{
    public function __construct(private readonly TransactionService $transactions) {}

    /** @param array{total: float|string, bank_account_id?: ?string, credit_card_id?: ?string, category_id?: ?string} $data */
    public function finish(User $user, ShoppingSession $session, array $data): ShoppingSession
    {
        return DB::transaction(function () use ($user, $session, $data) {
            $session = ShoppingSession::whereKey($session->id)->lockForUpdate()->firstOrFail();
            if ($session->status !== 'active') {
                throw ValidationException::withMessages(['session' => 'Esta lista já foi finalizada.']);
            }

            $transactionId = null;
            $accountId = $data['bank_account_id'] ?? null;
            $cardId = $data['credit_card_id'] ?? null;
            if (($accountId || $cardId) && (float) $data['total'] > 0) {
                $transaction = $this->transactions->create($user, new TransactionDTO(
                    type: TransactionType::Expense,
                    amount: round((float) $data['total'], 2),
                    description: $session->title,
                    transactionDate: UserClock::today($user),
                    accountId: $cardId ? null : $accountId,
                    cardId: $cardId,
                    categoryId: $data['category_id'] ?? null,
                ));
                $transactionId = $transaction->id;
            }

            $session->update([
                'status' => 'finished',
                'total' => $data['total'],
                'finished_at' => now(),
                'transaction_id' => $transactionId,
            ]);

            return $session->load('items');
        });
    }

    /** Reopening takes back the expense recorded on finish (its account gets the money back). */
    public function reopen(ShoppingSession $session): ShoppingSession
    {
        return DB::transaction(function () use ($session) {
            $session = ShoppingSession::whereKey($session->id)->lockForUpdate()->firstOrFail();
            if ($session->status !== 'finished') {
                throw ValidationException::withMessages(['session' => 'Esta lista já está aberta.']);
            }
            if ($session->transaction_id && $transaction = Transaction::forUser($session->user_id)->find($session->transaction_id)) {
                $this->transactions->delete($transaction);
            }
            $session->update(['status' => 'active', 'finished_at' => null, 'total' => null, 'transaction_id' => null]);

            return $session->load('items');
        });
    }
}
