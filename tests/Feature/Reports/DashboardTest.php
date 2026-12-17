<?php

namespace Tests\Feature\Reports;

use App\Domains\BankSync\Models\BankConnection;
use App\Domains\BankSync\Models\BankConnectionAccount;
use App\Domains\BankSync\Models\BankConnectionTransaction;
use App\Domains\Calendar\Models\CalendarEvent;
use App\Domains\Finance\Models\BankAccount;
use App\Domains\Finance\Models\CreditCard;
use App\Domains\Finance\Models\Transaction;
use App\Domains\Habits\Models\Habit;
use App\Domains\Habits\Models\HabitLog;
use App\Domains\Tasks\Enums\TaskStatus;
use App\Domains\Tasks\Models\Task;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Hoje (GET /dashboard): the day as the user lives it in São Paulo, while the server runs in UTC. */
class DashboardTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function user(array $attributes = []): User
    {
        return User::factory()->create($attributes + ['timezone' => 'America/Sao_Paulo']);
    }

    private function dashboard(User $user): array
    {
        return $this->actingAs($user, 'sanctum')->getJson('/api/v1/dashboard')->assertOk()->json('data');
    }

    private function task(User $user, ?string $due, array $attributes = []): Task
    {
        return Task::factory()->create($attributes + [
            'user_id' => $user->id,
            'due_date' => $due,
            'has_due_time' => $due !== null && strlen($due) > 10,
        ]);
    }

    public function test_requires_authentication(): void
    {
        $this->getJson('/api/v1/dashboard')->assertUnauthorized();
    }

    public function test_today_is_the_users_date_not_the_servers(): void
    {
        // 01:30 UTC on the 20th is still 22:30 of the 19th in São Paulo
        Carbon::setTestNow(Carbon::parse('2026-11-20 01:30:00', 'UTC'));

        $date = $this->dashboard($this->user())['date'];

        $this->assertSame('2026-11-19', $date['today']);
        $this->assertSame('2026-11-20', $date['tomorrow']);
        $this->assertSame(4, $date['weekday']);
        $this->assertSame('quinta-feira', $date['weekday_name']);
        $this->assertSame('22:30', $date['now']);
    }

    public function test_overdue_tasks_are_apart_from_todays_and_today_is_split_by_time(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-20 01:30:00', 'UTC'));
        $user = $this->user();
        $late = $this->task($user, '2026-11-18', ['title' => 'Pagar boleto']);
        $this->task($user, '2026-11-17', ['title' => 'Feita ontem', 'status' => TaskStatus::Completed, 'completed_at' => now()]);
        $this->task($user, '2026-11-16', ['title' => 'Arquivada', 'is_archived' => true]);
        $untimed = $this->task($user, '2026-11-19', ['title' => 'Comprar pão', 'priority' => 'normal']);
        $urgent = $this->task($user, '2026-11-19', ['title' => 'Ligar no banco', 'priority' => 'urgent']);
        $timed = $this->task($user, '2026-11-19 09:00:00', ['title' => 'Dentista']);
        $done = $this->task($user, '2026-11-19', ['title' => 'Regar plantas', 'status' => TaskStatus::Completed, 'completed_at' => now()]);
        $this->task($user, '2026-11-19', ['title' => 'Cancelada', 'status' => TaskStatus::Cancelled]);
        // Tomorrow in São Paulo, although it is already the 20th on the server
        $this->task($user, '2026-11-20', ['title' => 'Amanhã']);
        $this->task($user, null, ['title' => 'Sem data']);

        $tasks = $this->dashboard($user)['tasks'];

        $this->assertSame([$late->id], array_column($tasks['overdue'], 'id'));
        $this->assertSame([$timed->id], array_column($tasks['today_with_time'], 'id'));
        $this->assertSame('09:00', $tasks['today_with_time'][0]['due_time']);
        // Open ones first, the urgent on top; the done one stays visible at the end
        $this->assertSame([$urgent->id, $untimed->id, $done->id], array_column($tasks['today_without_time'], 'id'));
        $this->assertTrue($tasks['today_without_time'][2]['is_done']);
        $this->assertNull($tasks['today_without_time'][0]['due_time']);
        $this->assertSame(['overdue' => 1, 'today' => 4, 'today_done' => 1, 'today_open' => 3], $tasks['counts']);
    }

    public function test_an_event_at_22h_in_sao_paulo_is_today_and_the_timeline_merges_timed_tasks(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-19 15:00:00', 'UTC')); // 12:00 in São Paulo
        $user = $this->user();
        // 22:00–23:00 BRT on the 19th is already the 20th in UTC
        $evening = CalendarEvent::factory()->create(['user_id' => $user->id, 'title' => 'Jantar', 'start_date' => '2026-11-20 01:00:00', 'end_date' => '2026-11-20 02:00:00']);
        // 23:00 BRT on the 18th is the 19th in UTC: not today
        CalendarEvent::factory()->create(['user_id' => $user->id, 'title' => 'Ontem à noite', 'start_date' => '2026-11-19 02:00:00', 'end_date' => '2026-11-19 02:30:00']);
        // 00:30 BRT on the 20th: tomorrow
        CalendarEvent::factory()->create(['user_id' => $user->id, 'title' => 'Madrugada', 'start_date' => '2026-11-20 03:30:00', 'end_date' => '2026-11-20 04:00:00']);
        // Weekly series started last Thursday at 19:00 BRT: today's repetition is on the timeline
        $series = CalendarEvent::factory()->create(['user_id' => $user->id, 'title' => 'Inglês', 'start_date' => '2026-11-12 22:00:00', 'end_date' => '2026-11-12 23:00:00', 'recurrence_rule' => 'FREQ=WEEKLY']);
        // All-day on the 19th, stored at UTC midnight as the agenda saves dates
        $holiday = CalendarEvent::factory()->allDay()->create(['user_id' => $user->id, 'title' => 'Feriado', 'start_date' => '2026-11-19 00:00:00', 'end_date' => '2026-11-19 00:00:00']);
        $morning = $this->task($user, '2026-11-19 09:00:00', ['title' => 'Academia']);
        $afternoon = $this->task($user, '2026-11-19 14:00:00', ['title' => 'Reunião']);

        $agenda = $this->dashboard($user)['agenda'];

        $this->assertSame(3, $agenda['events_count']);
        $this->assertSame([$holiday->id, $morning->id, $afternoon->id, $series->id.':2026-11-19', $evening->id], array_column($agenda['items'], 'id'));
        $this->assertSame(['event', 'task', 'task', 'event', 'event'], array_column($agenda['items'], 'type'));
        $this->assertSame([null, '09:00', '14:00', '19:00', '22:00'], array_column($agenda['items'], 'time'));
        $this->assertTrue($agenda['items'][0]['all_day']);
        $this->assertSame($series->id, $agenda['items'][3]['event_id']);
        $this->assertSame('23:00', $agenda['items'][4]['end_time']);
        // 09:00 has passed; 14:00 is next (the all-day event is never "next")
        $this->assertSame($afternoon->id, $agenda['next']['id']);
        $this->assertFalse($agenda['next']['in_progress']);
    }

    public function test_the_event_happening_now_is_next(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-19 13:15:00', 'UTC')); // 10:15 in São Paulo
        $user = $this->user();
        $meeting = CalendarEvent::factory()->create(['user_id' => $user->id, 'start_date' => '2026-11-19 13:00:00', 'end_date' => '2026-11-19 14:00:00']);
        $this->task($user, '2026-11-19 16:00:00');

        $next = $this->dashboard($user)['agenda']['next'];

        $this->assertSame($meeting->id, $next['id']);
        $this->assertTrue($next['in_progress']);
    }

    public function test_bills_cover_the_next_seven_days_and_what_is_overdue(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-19 15:00:00', 'UTC'));
        $user = $this->user();
        $account = BankAccount::factory()->create(['user_id' => $user->id, 'name' => 'Nubank', 'balance' => '1000.00']);
        $card = CreditCard::factory()->create(['user_id' => $user->id, 'bank_account_id' => $account->id, 'name' => 'Roxinho', 'closing_day' => 13, 'due_day' => 20]);
        $pending = fn (string $date, string $amount, array $extra = []) => Transaction::factory()->create($extra + [
            'user_id' => $user->id, 'account_id' => $account->id, 'type' => 'expense', 'amount' => $amount, 'status' => 'pending', 'transaction_date' => $date,
        ]);
        $rent = $pending('2026-11-25', '1500.00', ['description' => 'Aluguel']);
        $late = $pending('2026-11-15', '89.90', ['description' => 'Internet']);
        $pending('2026-11-27', '300.00'); // 8 days ahead: not yet
        $pending('2026-11-20', '5000.00', ['type' => 'income']); // to receive, not to pay
        $pending('2026-11-21', '70.00', ['status' => 'confirmed']); // already paid
        // Card purchases are paid through the statement, never one by one
        $pending('2026-11-21', '45.00', ['account_id' => null, 'card_id' => $card->id, 'statement_month' => '2026-12']);
        // November statement (closed on the 13th, due on the 20th) and December's (due 20/12)
        foreach ([['2026-11', '2026-11-07', '342.42'], ['2026-12', '2026-11-16', '120.00']] as [$cycle, $date, $amount]) {
            Transaction::factory()->create(['user_id' => $user->id, 'account_id' => null, 'card_id' => $card->id, 'statement_month' => $cycle, 'type' => 'expense', 'amount' => $amount, 'transaction_date' => $date, 'status' => 'confirmed']);
        }

        $bills = $this->dashboard($user)['bills'];

        $this->assertSame('2026-11-26', $bills['until']);
        $this->assertSame([$late->id, $card->id.':2026-11', $rent->id], array_column($bills['items'], 'id'));
        $this->assertSame(['forecast', 'card_statement', 'forecast'], array_column($bills['items'], 'kind'));
        $this->assertSame([8990, 34242, 150000], array_column($bills['items'], 'amount_cents'));
        $this->assertSame([-4, 1, 6], array_column($bills['items'], 'days_until'));
        $this->assertSame([true, false, false], array_column($bills['items'], 'overdue'));
        $this->assertSame('Fatura Roxinho', $bills['items'][1]['title']);
        $this->assertSame('Nubank', $bills['items'][0]['account_name']);
        $this->assertSame(3, $bills['count']);
        $this->assertSame(1, $bills['overdue_count']);
        $this->assertSame(8990 + 34242 + 150000, $bills['total_cents']);
    }

    public function test_counts_what_waits_in_a_lancar_and_the_latest_bank_update(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-19 15:00:00', 'UTC'));
        $user = $this->user();
        $connection = BankConnection::factory()->create(['user_id' => $user->id, 'provider_updated_at' => '2026-11-19 11:00:00']);
        BankConnection::factory()->create(['user_id' => $user->id, 'provider_updated_at' => '2026-11-18 09:00:00']);
        $account = BankConnectionAccount::factory()->create(['bank_connection_id' => $connection->id]);
        foreach (['new', 'new', 'imported', 'ignored', null] as $status) {
            $this->bankTransaction($account, $status);
        }

        $review = $this->dashboard($user)['bank_review'];

        $this->assertSame(2, $review['to_review_count']);
        $this->assertSame(2, $review['connections_count']);
        $this->assertSame('2026-11-19T11:00:00+00:00', $review['last_updated_at']);
    }

    public function test_habits_are_left_out_while_the_module_is_off(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-20 01:30:00', 'UTC')); // 22:30 of the 19th in São Paulo
        $off = $this->user();
        Habit::factory()->create(['user_id' => $off->id]);
        $this->assertNull($this->dashboard($off)['habits']);

        $explicitlyOff = $this->user(['settings' => ['modules' => ['habits' => false]]]);
        Habit::factory()->create(['user_id' => $explicitlyOff->id]);
        $this->assertNull($this->dashboard($explicitlyOff)['habits']);

        $on = $this->user(['settings' => ['modules' => ['habits' => true]]]);
        $read = Habit::factory()->create(['user_id' => $on->id, 'name' => 'Ler', 'start_date' => '2026-11-01']);
        $walk = Habit::factory()->create(['user_id' => $on->id, 'name' => 'Caminhar', 'start_date' => '2026-11-01']);
        Habit::factory()->archived()->create(['user_id' => $on->id, 'start_date' => '2026-11-01']);
        HabitLog::factory()->create(['habit_id' => $read->id, 'completed_date' => '2026-11-19']);

        $habits = collect($this->dashboard($on)['habits']['items'])->keyBy('id');

        $this->assertCount(2, $habits);
        $this->assertTrue($habits[$read->id]['done_today']);
        $this->assertFalse($habits[$walk->id]['done_today']);
        $this->assertSame(1, $habits[$read->id]['current_streak']);
        $this->assertSame('day', $habits[$read->id]['streak_unit']);
        $this->assertSame(1, $this->dashboard($on)['habits']['done']);
    }

    public function test_a_hidden_module_does_not_show_up(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-19 15:00:00', 'UTC')); // 12:00 in São Paulo
        $fill = function (User $user): void {
            $this->task($user, '2026-11-18', ['title' => 'Atrasada']);
            $this->task($user, '2026-11-19 16:00:00', ['title' => 'Reunião']);
            CalendarEvent::factory()->create(['user_id' => $user->id, 'title' => 'Jantar', 'start_date' => '2026-11-19 22:00:00', 'end_date' => '2026-11-19 23:00:00']);
        };
        $noTasks = $this->user(['settings' => ['modules' => ['tasks' => false]]]);
        $noCalendar = $this->user(['settings' => ['modules' => ['calendar' => false]]]);
        $fill($noTasks);
        $fill($noCalendar);

        $data = $this->dashboard($noTasks);
        $this->assertSame(0, $data['tasks']['counts']['overdue']);
        $this->assertSame(['Jantar'], array_column($data['agenda']['items'], 'title'));

        $data = $this->dashboard($noCalendar);
        $this->assertSame(1, $data['tasks']['counts']['overdue']);
        $this->assertSame(['Reunião'], array_column($data['agenda']['items'], 'title'));
        $this->assertSame(0, $data['agenda']['events_count']);
    }

    public function test_nothing_from_another_user_shows_up(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-19 15:00:00', 'UTC'));
        $user = $this->user(['settings' => ['modules' => ['habits' => true]]]);
        $other = $this->user(['settings' => ['modules' => ['habits' => true]]]);
        $this->task($other, '2026-11-18');
        $this->task($other, '2026-11-19');
        $this->task($other, '2026-11-19 10:00:00');
        CalendarEvent::factory()->create(['user_id' => $other->id, 'start_date' => '2026-11-19 18:00:00', 'end_date' => '2026-11-19 19:00:00']);
        $account = BankAccount::factory()->create(['user_id' => $other->id, 'balance' => '900.00']);
        Transaction::factory()->create(['user_id' => $other->id, 'account_id' => $account->id, 'type' => 'expense', 'amount' => '10.00', 'status' => 'pending', 'transaction_date' => '2026-11-20']);
        $connection = BankConnection::factory()->create(['user_id' => $other->id, 'provider_updated_at' => '2026-11-19 11:00:00']);
        $this->bankTransaction(BankConnectionAccount::factory()->create(['bank_connection_id' => $connection->id]), 'new');
        Habit::factory()->create(['user_id' => $other->id]);

        $data = $this->dashboard($user);

        $this->assertSame(['overdue' => 0, 'today' => 0, 'today_done' => 0, 'today_open' => 0], $data['tasks']['counts']);
        $this->assertSame([], $data['tasks']['overdue']);
        $this->assertSame([], $data['agenda']['items']);
        $this->assertNull($data['agenda']['next']);
        $this->assertSame([], $data['bills']['items']);
        $this->assertSame(0, $data['finance']['available_cents']);
        $this->assertSame(0, $data['bank_review']['to_review_count']);
        $this->assertNull($data['bank_review']['last_updated_at']);
        $this->assertSame([], $data['habits']['items']);
    }

    private function bankTransaction(BankConnectionAccount $account, ?string $reviewStatus): BankConnectionTransaction
    {
        return BankConnectionTransaction::create([
            'bank_connection_account_id' => $account->id, 'user_id' => $account->user_id,
            'external_transaction_id' => (string) Str::uuid(), 'date' => '2026-11-18', 'description' => 'PIX',
            'amount_cents' => 1000, 'direction' => 'out', 'status' => 'posted', 'payload' => [], 'review_status' => $reviewStatus,
        ]);
    }
}
