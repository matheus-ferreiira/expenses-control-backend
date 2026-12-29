<?php

namespace Tests\Feature\Finance;

use App\Domains\Finance\Models\BankAccount;
use App\Domains\Finance\Models\Transaction;
use App\Domains\Finance\Models\TransactionCategory;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/** "Próximos meses": end-of-month balance ahead, with only what is scheduled and with the budget's day to day. */
class BalanceProjectionTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function user(): User
    {
        Carbon::setTestNow(Carbon::parse('2026-12-23 12:00:00'));

        return User::factory()->create(['timezone' => 'America/Sao_Paulo']);
    }

    private function category(User $user, string $name): TransactionCategory
    {
        return TransactionCategory::factory()->create(['user_id' => $user->id, 'name' => $name, 'type' => 'expense']);
    }

    private function entry(BankAccount $account, string $type, string $amount, string $date, ?TransactionCategory $category = null, string $status = 'pending'): void
    {
        Transaction::factory()->create([
            'user_id' => $account->user_id, 'account_id' => $account->id, 'type' => $type, 'amount' => $amount,
            'status' => $status, 'transaction_date' => $date, 'category_id' => $category?->id,
        ]);
    }

    private function budget(User $user, int $year, int $month, array $items): void
    {
        $this->actingAs($user, 'sanctum')->postJson('/api/v1/finance/budgets', [
            'year' => $year, 'month' => $month, 'base_amount' => 5000,
            'items' => array_map(fn (array $item) => ['category_id' => $item[0]->id, 'amount' => $item[1]], $items),
        ])->assertCreated();
    }

    public function test_months_ahead_add_the_budget_left_after_what_is_already_scheduled(): void
    {
        $user = $this->user();
        $nubank = BankAccount::factory()->create(['user_id' => $user->id, 'type' => 'checking', 'balance' => '1000.00']);
        $housing = $this->category($user, 'Moradia');
        $food = $this->category($user, 'Alimentação');
        $this->entry($nubank, 'expense', '150.00', '2026-12-10', $food, 'confirmed');
        foreach (['2026-12-30', '2027-01-30', '2027-02-28'] as $on) {
            $this->entry($nubank, 'expense', '700.00', $on, $housing);
        }
        $this->entry($nubank, 'income', '2500.00', '2027-01-15');
        $this->entry($nubank, 'income', '2500.00', '2027-02-15');
        $this->entry($nubank, 'expense', '100.00', '2027-01-10');
        // December's budget holds until February brings its own
        $this->budget($user, 2026, 12, [[$housing, 700], [$food, 1000]]);
        $this->budget($user, 2027, 2, [[$food, 600]]);

        $data = $this->actingAs($user, 'sanctum')->getJson('/api/v1/finance/balance/projection?months=3')->assertOk()->json('data');

        $this->assertTrue($data['has_budget']);
        $this->assertSame(['2026-12', '2027-01', '2027-02'], array_column($data['months'], 'month'));
        // Scheduled only: 1000 − 700 · + 2500 − 700 − 100 · + 2500 − 700
        $this->assertEqualsWithDelta([300, 2000, 3800], array_column($data['months'], 'balance'), 0.001);
        // Rent is already scheduled inside its limit; food keeps what is left (December already spent 150)
        $this->assertEqualsWithDelta([850, 1000, 600], array_column($data['months'], 'day_to_day'), 0.001);
        $this->assertEqualsWithDelta([300 - 850, 2000 - 1850, 3800 - 2450], array_column($data['months'], 'balance_with_day_to_day'), 0.001);
        $this->assertSame(['2026-12', '2026-12', '2027-02'], array_column($data['months'], 'budget_month'));

        // Same number as the Saldo card of each month
        foreach ($data['months'] as $row) {
            [$year, $month] = array_map('intval', explode('-', $row['month']));
            $historical = $this->getJson("/api/v1/finance/balance/historical?year={$year}&month={$month}")->json('data.projected_balance');
            $this->assertEqualsWithDelta($historical, $row['balance'], 0.001);
        }
    }

    public function test_fixed_bills_and_installments_never_use_up_a_limit(): void
    {
        $user = $this->user();
        $nubank = BankAccount::factory()->create(['user_id' => $user->id, 'type' => 'checking', 'balance' => '1000.00']);
        $transport = $this->category($user, 'Transporte');
        // Car installments filed under Transporte: already in the balance, so the 200 for fuel stays whole
        foreach (['2027-01-28' => 'installment_group_id', '2027-02-28' => 'installment_group_id', '2027-01-05' => 'recurrence_group_id'] as $on => $group) {
            Transaction::factory()->create([
                'user_id' => $user->id, 'account_id' => $nubank->id, 'type' => 'expense', 'amount' => '350.00',
                'status' => 'pending', 'transaction_date' => $on, 'category_id' => $transport->id, $group => (string) Str::uuid(),
            ]);
        }
        $this->entry($nubank, 'expense', '50.00', '2027-02-10', $transport);
        $this->budget($user, 2027, 1, [[$transport, 200]]);

        $data = $this->actingAs($user, 'sanctum')->getJson('/api/v1/finance/balance/projection?months=3')->assertOk()->json('data');

        $this->assertEqualsWithDelta([1000, 300, -100], array_column($data['months'], 'balance'), 0.001);
        // January: 200 whole beside 700 of fixed bills; February: one-off fuel of 50 inside the 200
        $this->assertEqualsWithDelta([null, 200, 150], array_column($data['months'], 'day_to_day'), 0.001);
    }

    public function test_without_a_budget_in_force_only_the_scheduled_part_is_given(): void
    {
        $user = $this->user();
        BankAccount::factory()->create(['user_id' => $user->id, 'type' => 'checking', 'balance' => '500.00']);
        // A budget after the six months does not count, nor does another user's
        $this->budget($user, 2027, 6, [[$this->category($user, 'Lazer'), 300]]);
        $other = User::factory()->create(['timezone' => 'America/Sao_Paulo']);
        $otherAccount = BankAccount::factory()->create(['user_id' => $other->id, 'type' => 'checking', 'balance' => '9000.00']);
        $this->entry($otherAccount, 'expense', '400.00', '2027-01-05');
        $this->budget($other, 2026, 12, [[$this->category($other, 'Lazer'), 800]]);

        $data = $this->actingAs($user, 'sanctum')->getJson('/api/v1/finance/balance/projection')->assertOk()->json('data');

        $this->assertFalse($data['has_budget']);
        $this->assertSame(['2026-12', '2027-01', '2027-02', '2027-03', '2027-04', '2027-05'], array_column($data['months'], 'month'));
        $this->assertEqualsWithDelta(array_fill(0, 6, 500), array_column($data['months'], 'balance'), 0.001);
        $this->assertSame(array_fill(0, 6, null), array_column($data['months'], 'day_to_day'));
        $this->assertSame(array_fill(0, 6, null), array_column($data['months'], 'balance_with_day_to_day'));
    }

    public function test_the_number_of_months_is_validated_and_the_route_needs_a_login(): void
    {
        $user = $this->user();
        foreach (['0', '13', 'abc'] as $months) {
            $this->actingAs($user, 'sanctum')->getJson("/api/v1/finance/balance/projection?months={$months}")->assertUnprocessable();
        }
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/finance/balance/projection')->assertUnauthorized();
    }
}
