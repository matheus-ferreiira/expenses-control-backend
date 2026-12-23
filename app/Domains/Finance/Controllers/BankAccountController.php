<?php

namespace App\Domains\Finance\Controllers;

use App\Domains\Finance\DTOs\BankAccountDTO;
use App\Domains\Finance\Models\BankAccount;
use App\Domains\Finance\Requests\StoreBankAccountRequest;
use App\Domains\Finance\Requests\UpdateBankAccountRequest;
use App\Domains\Finance\Resources\BankAccountResource;
use App\Domains\Finance\Services\AccountBalanceHistory;
use App\Domains\Finance\Services\AccountMovements;
use App\Domains\Finance\Services\BalanceObservationService;
use App\Domains\Finance\Services\BalanceProjection;
use App\Domains\Finance\Services\BankAccountService;
use App\Domains\Finance\Services\UserClock;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BankAccountController extends Controller
{
    public function __construct(
        private readonly BankAccountService $service,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $accounts = $this->service->list($request->user());

        return $this->success(BankAccountResource::collection($accounts));
    }

    public function store(StoreBankAccountRequest $request): JsonResponse
    {
        $account = $this->service->create($request->user(), BankAccountDTO::fromArray($request->validated()));

        return $this->created(new BankAccountResource($account), 'Account created');
    }

    public function show(Request $request, BankAccount $account): JsonResponse
    {
        $this->authorize('view', $account);

        return $this->success(new BankAccountResource($account->load('creditCards')));
    }

    public function update(UpdateBankAccountRequest $request, BankAccount $account): JsonResponse
    {
        $this->authorize('update', $account);

        // A partial update (archiving sends only is_active) keeps every field it does not send:
        // the DTO used to require the name and reset type, bank and colour to their defaults
        $validated = array_merge([
            'name' => $account->name,
            'type' => $account->type?->value,
            'bank_name' => $account->bank_name,
            'balance' => (float) $account->balance,
            'currency' => $account->currency,
            'color' => $account->color,
            'is_active' => $account->is_active,
        ], $request->validated());

        $updated = $this->service->update($account, BankAccountDTO::fromArray($validated));

        return $this->success(new BankAccountResource($updated), 'Account updated');
    }

    public function destroy(Request $request, BankAccount $account): JsonResponse
    {
        $this->authorize('delete', $account);
        $this->service->delete($account);

        return $this->noContent();
    }

    public function consolidatedBalance(Request $request): JsonResponse
    {
        return $this->success($this->service->getConsolidatedBalance($request->user()));
    }

    public function historicalBalance(Request $request): JsonResponse
    {
        $request->validate([
            'month' => ['sometimes', 'integer', 'min:1', 'max:12'],
            'year' => ['sometimes', 'integer', 'min:2000', 'max:2100'],
        ]);

        $month = (int) $request->query('month', date('n'));
        $year = (int) $request->query('year', date('Y'));

        return $this->success($this->service->getHistoricalBalance($request->user(), $year, $month));
    }

    /** "Próximos meses": balance at the end of this month and the next ones, scheduled only and with the budget. */
    public function balanceProjection(Request $request, BalanceProjection $projection): JsonResponse
    {
        $request->validate(['months' => ['sometimes', 'integer', 'min:1', 'max:12']]);

        return $this->success($projection->forUser($request->user(), (int) $request->query('months', 6)));
    }

    public function balanceAt(Request $request, BankAccount $account): JsonResponse
    {
        $this->authorize('view', $account);
        $data = $request->validate(['date' => ['required', 'date_format:Y-m-d']]);

        return $this->success(app(AccountBalanceHistory::class)->at($account, $data['date']));
    }

    public function observeBalance(Request $request, BankAccount $account): JsonResponse
    {
        $this->authorize('update', $account);
        $data = $request->validate(['date' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.UserClock::today($request->user())], 'balance' => ['required', 'regex:/^-?\d{1,13}(\.\d{1,2})?$/'], 'evidence' => ['required', 'string', 'max:1000']]);

        return $this->created(app(BalanceObservationService::class)->observe($account, $data['date'], (string) $data['balance'], $data['evidence']), 'Balance observation recorded');
    }

    /** Balance checks of the account, newest first (D-42). */
    /** What came in and went out of each account in a month (cash, as the bank statement shows it). */
    public function movements(Request $request): JsonResponse
    {
        $data = $request->validate(['year' => ['required', 'integer', 'min:2000', 'max:2100'], 'month' => ['required', 'integer', 'min:1', 'max:12']]);

        return $this->success(app(AccountMovements::class)->forMonth($request->user(), (int) $data['year'], (int) $data['month']));
    }

    public function balanceObservations(BankAccount $account): JsonResponse
    {
        $this->authorize('view', $account);

        return $this->success(app(BalanceObservationService::class)->history($account));
    }
}
