<?php

namespace Tests\Feature\Finance;

use App\Domains\Finance\Models\Transaction;
use App\Domains\Finance\Models\TransactionCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CategoryBreakdownTest extends TestCase
{
    use RefreshDatabase;

    public function test_income_breakdown_and_drill_down_use_the_same_month_and_economic_policy(): void
    {
        $user = User::factory()->create();
        $category = TransactionCategory::factory()->create(['user_id' => $user->id, 'type' => 'income', 'name' => 'Salário']);
        $base = ['user_id' => $user->id, 'category_id' => $category->id, 'type' => 'income', 'status' => 'confirmed', 'transaction_date' => '2026-10-10'];
        $salary = Transaction::factory()->create([...$base, 'amount' => 3000]);
        $extra = Transaction::factory()->create([...$base, 'amount' => 1000, 'category_id' => null]);
        Transaction::factory()->create([...$base, 'amount' => 500, 'economic_kind' => 'reimbursement']);
        Transaction::factory()->create([...$base, 'amount' => 500, 'status' => 'pending']);
        Transaction::factory()->create([...$base, 'amount' => 500, 'transaction_date' => '2026-09-10']);
        Transaction::factory()->create([...$base, 'amount' => 500, 'user_id' => User::factory()->create()->id]);

        $report = $this->actingAs($user, 'sanctum')->getJson('/api/v1/finance/reports/monthly?year=2026&month=10')->assertOk()->json('data');
        $rows = collect($report['income_by_category']);
        $this->assertCount(2, $rows);
        $this->assertEquals(4000, $rows->sum('total'));
        $this->assertEquals(75, $rows->firstWhere('category_id', $category->id)['percentage']);
        $this->assertSame(1, $rows->firstWhere('category_id', $category->id)['count']);
        // Six-digit hex: the screens append an alpha ("#888" + "cc" was an invalid colour, drawn black)
        $this->assertSame('#888888', $rows->firstWhere('category_id', null)['color']);

        $this->getJson('/api/v1/finance/reports/category-transactions?year=2026&month=10&type=income&category_id='.$category->id)
            ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $salary->id);
        $this->getJson('/api/v1/finance/reports/category-transactions?year=2026&month=10&type=income')
            ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $extra->id);
        $this->getJson('/api/v1/finance/reports/category-transactions?year=2026&month=9&type=income&category_id='.$category->id)
            ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.transaction_date', '2026-09-10');
    }

    public function test_expense_drill_down_keeps_own_share_and_paginates_after_exclusions(): void
    {
        $user = User::factory()->create();
        $base = ['user_id' => $user->id, 'category_id' => null, 'type' => 'expense', 'status' => 'confirmed', 'transaction_date' => '2026-10-10'];
        $shared = Transaction::factory()->create([...$base, 'amount' => 100, 'economic_income_cents' => 0, 'economic_expense_cents' => 2500]);
        $ordinary = Transaction::factory()->create([...$base, 'amount' => 40, 'transaction_date' => '2026-10-09']);
        Transaction::factory()->create([...$base, 'amount' => 999, 'economic_kind' => 'card_payment']);
        Transaction::factory()->create([...$base, 'amount' => 999, 'reconciliation_status' => 'conflict']);
        Transaction::factory()->create([...$base, 'amount' => 999, 'status' => 'pending']);
        Transaction::factory()->create([...$base, 'amount' => 999, 'type' => 'income']);

        $this->actingAs($user, 'sanctum')->getJson('/api/v1/finance/reports/monthly?year=2026&month=10')
            ->assertOk()->assertJsonPath('data.expenses_by_category.0.count', 2)
            ->assertJsonPath('data.expenses_by_category.0.total', 65);
        $url = '/api/v1/finance/reports/category-transactions?year=2026&month=10&type=expense&per_page=1';
        $this->getJson($url)->assertOk()->assertJsonPath('meta.total', 2)->assertJsonPath('meta.last_page', 2)
            ->assertJsonPath('data.0.id', $shared->id)->assertJsonPath('data.0.economic_effect.expense', 2500);
        $this->getJson($url.'&page=2')->assertOk()->assertJsonPath('data.0.id', $ordinary->id);
    }

    public function test_forecasts_are_broken_down_apart_and_listed_with_their_category_on_request(): void
    {
        $user = User::factory()->create();
        $home = TransactionCategory::factory()->create(['user_id' => $user->id, 'type' => 'expense', 'name' => 'Moradia']);
        $salary = TransactionCategory::factory()->create(['user_id' => $user->id, 'type' => 'income', 'name' => 'Salário']);
        $base = ['user_id' => $user->id, 'category_id' => $home->id, 'type' => 'expense', 'transaction_date' => '2026-10-05'];
        $paid = Transaction::factory()->create([...$base, 'amount' => 100, 'status' => 'confirmed']);
        $rent = Transaction::factory()->create([...$base, 'amount' => 700, 'status' => 'pending', 'transaction_date' => '2026-10-30']);
        Transaction::factory()->create([...$base, 'amount' => 50, 'status' => 'pending', 'category_id' => null]);
        // Paying a card bill is not spending, forecast or not
        Transaction::factory()->create([...$base, 'amount' => 999, 'status' => 'pending', 'economic_kind' => 'card_payment']);
        Transaction::factory()->create([...$base, 'amount' => 2500, 'status' => 'pending', 'type' => 'income', 'category_id' => $salary->id]);
        Transaction::factory()->create([...$base, 'amount' => 300, 'status' => 'pending', 'user_id' => User::factory()->create()->id]);

        $report = $this->actingAs($user, 'sanctum')->getJson('/api/v1/finance/reports/monthly?year=2026&month=10')->assertOk()->json('data');
        // What happened stays as it was: forecasts never enter the confirmed breakdown
        $this->assertSame([100], collect($report['expenses_by_category'])->pluck('total')->map(fn ($v) => (int) $v)->all());
        $forecast = collect($report['pending_expenses_by_category']);
        $this->assertEquals(700, $forecast->firstWhere('category_id', $home->id)['total']);
        $this->assertSame(1, $forecast->firstWhere('category_id', $home->id)['count']);
        $this->assertEquals(50, $forecast->firstWhere('category_id', null)['total']);
        $this->assertEquals(750, $forecast->sum('total'));
        $this->assertEquals(750, $report['pending_expenses']);
        $this->assertEquals(2500, collect($report['pending_income_by_category'])->firstWhere('category_id', $salary->id)['total']);
        $this->assertSame(4, $report['pending_count']);

        $url = '/api/v1/finance/reports/category-transactions?year=2026&month=10&type=expense&category_id='.$home->id;
        $this->getJson($url)->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $paid->id);
        $this->getJson($url.'&status=all')->assertOk()->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.0.id', $rent->id)->assertJsonPath('data.0.status', 'pending')
            ->assertJsonPath('data.1.id', $paid->id);
        $this->getJson($url.'&status=pending')->assertUnprocessable()->assertJsonValidationErrors(['status']);

        $october = $this->getJson('/api/v1/finance/reports/yearly?year=2026')->assertOk()->json('data.months.9');
        $this->assertSame(4, $october['pending_count']);
        $this->assertEquals(750, $october['pending_expenses']);
    }

    public function test_category_transactions_validate_filters_and_isolate_users(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $category = TransactionCategory::factory()->create(['user_id' => $other->id]);
        Transaction::factory()->create(['user_id' => $other->id, 'category_id' => $category->id, 'status' => 'confirmed', 'transaction_date' => '2026-10-10']);
        $url = '/api/v1/finance/reports/category-transactions?year=2026&month=10';
        $this->actingAs($user, 'sanctum')->getJson($url.'&type=expense&category_id='.$category->id)
            ->assertOk()->assertJsonPath('meta.total', 0)->assertJsonCount(0, 'data');
        $this->getJson($url.'&type=transfer&page=0&per_page=101&category_id=invalid')
            ->assertUnprocessable()->assertJsonValidationErrors(['type', 'page', 'per_page', 'category_id']);
    }
}
