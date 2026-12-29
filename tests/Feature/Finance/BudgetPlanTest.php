<?php

namespace Tests\Feature\Finance;

use App\Domains\Finance\Models\BankAccount;
use App\Domains\Finance\Models\CreditCard;
use App\Domains\Finance\Models\FinanceGoal;
use App\Domains\Finance\Models\Transaction;
use App\Domains\Finance\Models\TransactionCategory;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Orçamento as one plan: what comes in − fixed bills − day to day = what is left. */
class BudgetPlanTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function user(): User
    {
        Carbon::setTestNow(Carbon::parse('2027-01-10 12:00:00'));

        return User::factory()->create(['timezone' => 'America/Sao_Paulo']);
    }

    private function category(User $user, string $name, string $type = 'expense'): TransactionCategory
    {
        return TransactionCategory::factory()->create(['user_id' => $user->id, 'name' => $name, 'type' => $type]);
    }

    /** @param array<string, mixed> $extra */
    private function entry(User $user, string $type, string $amount, string $date, array $extra = []): Transaction
    {
        return Transaction::factory()->create([
            'user_id' => $user->id, 'type' => $type, 'amount' => $amount, 'transaction_date' => $date,
            'status' => 'confirmed', 'description' => 'Lançamento', ...$extra,
        ]);
    }

    private function plan(User $user, string $query = 'year=2027&month=1'): array
    {
        return $this->actingAs($user, 'sanctum')->getJson("/api/v1/finance/budgets/plan?{$query}")->assertOk()->json('data');
    }

    public function test_the_month_is_income_minus_fixed_bills_minus_day_to_day(): void
    {
        $user = $this->user();
        $nubank = BankAccount::factory()->create(['user_id' => $user->id, 'type' => 'checking', 'name' => 'Nubank']);
        $box = BankAccount::factory()->create(['user_id' => $user->id, 'type' => 'investment', 'name' => 'Caixinha']);
        $card = CreditCard::factory()->create(['user_id' => $user->id, 'name' => 'Cartão Nubank']);
        $salary = $this->category($user, 'Salário', 'income');
        $housing = $this->category($user, 'Moradia');
        $transport = $this->category($user, 'Transporte');
        $groceries = $this->category($user, 'Mercado');
        $leisure = $this->category($user, 'Lazer');
        $onAccount = ['account_id' => $nubank->id];
        $onCard = ['card_id' => $card->id];

        // Comes in: received and still to receive; a reimbursement is not income
        $this->entry($user, 'income', '2500.00', '2027-01-05', [...$onAccount, 'category_id' => $salary->id, 'description' => 'Salário']);
        $this->entry($user, 'income', '2500.00', '2027-01-30', [...$onAccount, 'category_id' => $salary->id, 'description' => 'Salário', 'status' => 'pending']);
        $this->entry($user, 'income', '50.00', '2027-01-08', $onAccount)->forceFill(['economic_kind' => 'reimbursement'])->save();
        // Fixed bills: a series on the account, an installment and a subscription on the card
        $this->entry($user, 'expense', '700.00', '2027-01-30', [...$onAccount, 'category_id' => $housing->id, 'description' => 'Aluguel', 'status' => 'pending', 'recurrence_group_id' => (string) Str::uuid()]);
        $this->entry($user, 'expense', '350.00', '2027-01-28', [...$onCard, 'category_id' => $transport->id, 'description' => 'Carro (2/5)', 'status' => 'pending', 'installment_group_id' => (string) Str::uuid()]);
        $this->entry($user, 'expense', '23.90', '2027-01-12', [...$onCard, 'description' => 'Spotify', 'recurrence_group_id' => (string) Str::uuid()]);
        // Day to day inside the limits: fuel and a one-off still to pay; groceries above its limit
        $this->entry($user, 'expense', '80.00', '2027-01-06', [...$onAccount, 'category_id' => $transport->id]);
        $this->entry($user, 'expense', '30.00', '2027-01-20', [...$onAccount, 'category_id' => $transport->id, 'status' => 'pending']);
        $this->entry($user, 'expense', '520.00', '2027-01-07', [...$onCard, 'category_id' => $groceries->id]);
        // Outside the budget: a category without a limit and one without a category
        $this->entry($user, 'expense', '40.00', '2027-01-09', [...$onAccount, 'category_id' => $leisure->id]);
        $this->entry($user, 'expense', '15.00', '2027-01-09', $onAccount);
        // Saved this month; neither the next month nor another user count
        $this->entry($user, 'transfer', '600.00', '2027-01-06', [...$onAccount, 'destination_account_id' => $box->id]);
        $this->entry($user, 'expense', '999.00', '2027-02-01', [...$onAccount, 'category_id' => $groceries->id]);
        $other = User::factory()->create();
        $this->entry($other, 'income', '9000.00', '2027-01-05');
        FinanceGoal::factory()->create(['user_id' => $user->id, 'status' => 'active', 'monthly_contribution' => 100]);

        $this->actingAs($user, 'sanctum')->postJson('/api/v1/finance/budgets', [
            'year' => 2027, 'month' => 1,
            'items' => [['category_id' => $transport->id, 'amount' => 200], ['category_id' => $groceries->id, 'amount' => 500]],
        ])->assertCreated()->assertJsonMissingPath('data.summary');

        $plan = $this->plan($user);

        $this->assertSame('2027-01', $plan['month']);
        $this->assertNotNull($plan['budget_id']);
        $this->assertEqualsWithDelta([5000, 2500, 2500], [$plan['income']['total'], $plan['income']['confirmed'], $plan['income']['pending']], 0.001);
        $this->assertCount(2, $plan['income']['items']);

        $this->assertEqualsWithDelta([1073.90, 23.90, 1050], [$plan['fixed']['total'], $plan['fixed']['confirmed'], $plan['fixed']['pending']], 0.001);
        $this->assertSame(['Spotify', 'Carro (2/5)', 'Aluguel'], array_column($plan['fixed']['items'], 'description'));
        $this->assertSame(['recurring', 'installment', 'recurring'], array_column($plan['fixed']['items'], 'kind'));
        $this->assertSame(['card', 'card', 'account'], array_column($plan['fixed']['items'], 'via'));
        $this->assertSame(['Cartão Nubank', 'Cartão Nubank', 'Nubank'], array_column($plan['fixed']['items'], 'source'));

        // The car installment filed under Transporte does not use up the fuel limit
        [$fuel, $market] = $plan['day_to_day']['items'];
        $this->assertSame('Transporte', $fuel['category_name']);
        $this->assertEqualsWithDelta([200, 80, 30, 90, 55], [$fuel['amount'], $fuel['spent'], $fuel['scheduled'], $fuel['remaining'], $fuel['percentage']], 0.001);
        $this->assertSame('on_track', $fuel['status']);
        $this->assertEqualsWithDelta([500, 520, 0], [$market['amount'], $market['spent'], $market['remaining']], 0.001);
        $this->assertSame('exceeded', $market['status']);
        // A limit counts whole until it is passed: then what was really spent counts
        $this->assertEqualsWithDelta([700, 720, 600, 30], [$plan['day_to_day']['limits'], $plan['day_to_day']['planned'], $plan['day_to_day']['spent'], $plan['day_to_day']['scheduled']], 0.001);

        $this->assertEqualsWithDelta([55, 15], [$plan['outside']['total'], $plan['outside']['uncategorized']], 0.001);
        $this->assertSame(['Lazer', 'Sem categoria'], array_column($plan['outside']['categories'], 'category_name'));

        // 5000 − 1073.90 − 720 − 55
        $this->assertEqualsWithDelta(1848.90, $plan['spending']['total'], 0.001);
        $this->assertEqualsWithDelta(678.90, $plan['spending']['done'], 0.001);
        $this->assertEqualsWithDelta(3151.10, $plan['leftover'], 0.001);
        $this->assertEqualsWithDelta(600, $plan['saved']['confirmed'], 0.001);
        $this->assertEqualsWithDelta(100, $plan['goals']['total'], 0.001);
    }

    public function test_a_month_without_a_budget_still_shows_income_and_fixed_bills(): void
    {
        $user = $this->user();
        $nubank = BankAccount::factory()->create(['user_id' => $user->id, 'type' => 'checking']);
        $this->entry($user, 'income', '2500.00', '2027-03-15', ['account_id' => $nubank->id, 'status' => 'pending', 'recurrence_group_id' => (string) Str::uuid()]);
        $this->entry($user, 'expense', '700.00', '2027-03-30', ['account_id' => $nubank->id, 'status' => 'pending', 'recurrence_group_id' => (string) Str::uuid()]);
        $this->entry($user, 'expense', '60.00', '2027-03-02', ['account_id' => $nubank->id, 'category_id' => $this->category($user, 'Lazer')->id, 'status' => 'pending']);

        $plan = $this->plan($user, 'year=2027&month=3');

        $this->assertNull($plan['budget_id']);
        $this->assertSame([], $plan['day_to_day']['items']);
        $this->assertEqualsWithDelta([2500, 700, 60, 1740], [$plan['income']['total'], $plan['fixed']['total'], $plan['outside']['total'], $plan['leftover']], 0.001);
        $this->assertEqualsWithDelta(0, $plan['spending']['done'], 0.001);
    }

    public function test_limits_above_what_comes_in_are_saved_and_the_leftover_goes_negative(): void
    {
        $user = $this->user();
        $groceries = $this->category($user, 'Mercado');
        $budget = $this->actingAs($user, 'sanctum')->postJson('/api/v1/finance/budgets', [
            'year' => 2027, 'month' => 1, 'items' => [['category_id' => $groceries->id, 'amount' => 800]],
        ])->assertCreated()->json('data');
        $this->assertSame([['category_id' => $groceries->id, 'amount' => 800]], array_map(
            fn (array $item) => ['category_id' => $item['category_id'], 'amount' => (int) $item['amount']], $budget['items'],
        ));

        $this->actingAs($user, 'sanctum')->putJson("/api/v1/finance/budgets/{$budget['id']}", [
            'items' => [['category_id' => $groceries->id, 'amount' => 1200]],
        ])->assertOk();

        $plan = $this->plan($user);
        $this->assertEqualsWithDelta([0, 1200, -1200], [$plan['income']['total'], $plan['day_to_day']['planned'], $plan['leftover']], 0.001);
    }

    public function test_the_month_is_validated_and_the_route_needs_a_login(): void
    {
        $user = $this->user();
        foreach (['month=13&year=2027', 'month=1', 'month=a&year=2027'] as $query) {
            $this->actingAs($user, 'sanctum')->getJson("/api/v1/finance/budgets/plan?{$query}")->assertUnprocessable();
        }
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/finance/budgets/plan?month=1&year=2027')->assertUnauthorized();
    }
}
