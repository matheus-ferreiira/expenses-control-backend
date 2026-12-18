<?php

namespace Tests\Feature\Notifications;

use App\Domains\BankSync\Models\BankConnection;
use App\Domains\BankSync\Models\BankConnectionAccount;
use App\Domains\BankSync\Models\BankConnectionTransaction;
use App\Domains\Calendar\Models\CalendarEvent;
use App\Domains\Finance\Enums\TransactionStatus;
use App\Domains\Finance\Models\Transaction;
use App\Domains\Notifications\Models\PushSubscription;
use App\Domains\Notifications\Services\NotificationPreferences;
use App\Domains\Notifications\Services\PushResult;
use App\Domains\Tasks\Enums\TaskStatus;
use App\Domains\Tasks\Models\Task;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Times: the user lives in Brasília (UTC-3). 2026-11-19 is a Thursday; 2026-11-22 is a Sunday.
 */
class ReminderSendTest extends TestCase
{
    use RefreshDatabase, UsesFakePush;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFakePush();
    }

    private function sendReminders(): void
    {
        $this->artisan('reminders:send')->assertSuccessful();
    }

    private function onlyTasks(User $user): void
    {
        app(NotificationPreferences::class)->update($user, [
            'events' => false, 'evening_review' => false, 'weekly_review' => false, 'morning_summary' => false,
        ]);
    }

    private function task(User $user, string $due, array $attributes = []): Task
    {
        return Task::factory()->create([
            'user_id' => $user->id,
            'due_date' => $due,
            'has_due_time' => true,
            ...$attributes,
        ]);
    }

    public function test_task_is_notified_at_its_local_due_time_once(): void
    {
        $user = $this->brtUser();
        $this->subscribe($user);
        $this->onlyTasks($user);

        // due_date keeps the wall-clock time the user typed (Brasília)
        $due = $this->task($user, '2026-11-19 14:00:00', ['title' => 'Ligar para o banco']);
        $this->task($user, '2026-11-19 17:00:00', ['title' => 'Seria agora em UTC']);
        $this->task($user, '2026-11-19 13:20:00', ['title' => 'Atrasada demais']);
        $this->task($user, '2026-11-19 14:00:00', ['title' => 'Sem horário', 'has_due_time' => false]);
        $this->task($user, '2026-11-19 14:00:00', ['title' => 'Feita', 'status' => TaskStatus::Completed, 'completed_at' => now()]);
        $this->task($user, '2026-11-19 14:00:00', ['title' => 'Arquivada', 'is_archived' => true]);

        // 13:55 in Brasília: nothing yet
        $this->travelTo(Carbon::parse('2026-11-19 16:55:00', 'UTC'));
        $this->sendReminders();
        $this->assertSame([], $this->push->titles());

        // 14:00 in Brasília (17:00 UTC)
        $this->travelTo(Carbon::parse('2026-11-19 17:00:30', 'UTC'));
        $this->sendReminders();
        $this->assertSame(['Ligar para o banco'], $this->push->titles());

        $message = $this->push->sent[0]['message'];
        $this->assertSame('Tarefa para as 14:00', $message['body']);
        $this->assertSame('/tasks?task='.$due->id, $message['url']);
        $this->assertSame(['complete', 'snooze'], array_column($message['actions'], 'action'));
        $this->assertSame(['Concluir', 'Adiar 1h'], array_column($message['actions'], 'title'));
        $this->assertStringStartsWith('https://api.vault.test/api/v1/push/actions/tasks/'.$due->id.'/complete?', $message['actions'][0]['url']);

        $this->assertDatabaseHas('reminder_deliveries', [
            'user_id' => $user->id, 'kind' => 'task', 'reference' => $due->id, 'scheduled_for' => '2026-11-19 17:00:00',
        ]);

        // Next runs do not send it again
        $this->push->reset();
        $this->travelTo(Carbon::parse('2026-11-19 17:05:00', 'UTC'));
        $this->sendReminders();
        $this->travelTo(Carbon::parse('2026-11-19 17:10:00', 'UTC'));
        $this->sendReminders();
        $this->assertSame([], $this->push->sent);
    }

    public function test_late_scheduler_still_sends_within_catch_up_window(): void
    {
        $user = $this->brtUser();
        $this->subscribe($user);
        $this->onlyTasks($user);
        $this->task($user, '2026-11-19 14:00:00', ['title' => 'Remédio']);

        // 14:25 in Brasília: 25 min late, still inside the 30 min window
        $this->travelTo(Carbon::parse('2026-11-19 17:25:00', 'UTC'));
        $this->sendReminders();

        $this->assertSame(['Remédio'], $this->push->titles());
    }

    public function test_only_users_with_devices_and_tasks_enabled_are_notified(): void
    {
        $user = $this->brtUser();
        $withoutDevice = $this->brtUser();
        $optedOut = $this->brtUser();
        $this->subscribe($user);
        $this->subscribe($optedOut);
        $this->onlyTasks($user);
        $this->onlyTasks($optedOut);
        app(NotificationPreferences::class)->update($optedOut, ['tasks' => false]);

        $this->task($user, '2026-11-19 14:00:00', ['title' => 'Minha']);
        $this->task($withoutDevice, '2026-11-19 14:00:00', ['title' => 'Sem aparelho']);
        $this->task($optedOut, '2026-11-19 14:00:00', ['title' => 'Desligado']);

        $this->travelTo(Carbon::parse('2026-11-19 17:00:00', 'UTC'));
        $this->sendReminders();

        $this->assertSame(['Minha'], $this->push->titles());
        $this->assertSame($user->id, $this->push->sent[0]['user_id']);
    }

    public function test_snoozed_task_is_notified_again_at_the_new_time(): void
    {
        $user = $this->brtUser();
        $this->subscribe($user);
        $this->onlyTasks($user);
        $task = $this->task($user, '2026-11-19 14:00:00', ['title' => 'Pagar boleto']);

        $this->travelTo(Carbon::parse('2026-11-19 17:00:00', 'UTC'));
        $this->sendReminders();
        $snoozeUrl = $this->push->sent[0]['message']['actions'][1]['url'];

        $this->travelTo(Carbon::parse('2026-11-19 17:02:00', 'UTC'));
        $this->postJson($snoozeUrl)->assertOk()->assertJsonPath('data.due_time', '15:02');
        $this->assertSame('2026-11-19 15:02:00', $task->fresh()->due_date->format('Y-m-d H:i:s'));

        $this->push->reset();
        $this->travelTo(Carbon::parse('2026-11-19 18:05:00', 'UTC'));
        $this->sendReminders();
        $this->assertSame(['Pagar boleto'], $this->push->titles());
        $this->assertSame('Tarefa para as 15:02', $this->push->sent[0]['message']['body']);
    }

    public function test_event_is_notified_minutes_before_it_starts(): void
    {
        $user = $this->brtUser();
        $this->subscribe($user);
        $this->onlyTasks($user);
        app(NotificationPreferences::class)->update($user, ['events' => true, 'events_minutes_before' => 15]);

        // Events are stored in UTC: 14:10 and 14:40 in Brasília
        $dentist = CalendarEvent::factory()->create(['user_id' => $user->id, 'title' => 'Dentista', 'location' => 'Rua A, 10',
            'start_date' => '2026-11-19 17:10:00', 'end_date' => '2026-11-19 18:00:00']);
        CalendarEvent::factory()->create(['user_id' => $user->id, 'title' => 'Mais tarde',
            'start_date' => '2026-11-19 17:40:00', 'end_date' => '2026-11-19 18:00:00']);
        CalendarEvent::factory()->allDay()->create(['user_id' => $user->id, 'title' => 'Feriado',
            'start_date' => '2026-11-19 03:00:00', 'end_date' => '2026-11-20 02:59:59']);
        CalendarEvent::factory()->create(['user_id' => $user->id, 'title' => 'Já começou',
            'start_date' => '2026-11-19 16:55:00', 'end_date' => '2026-11-19 18:00:00']);

        // 14:00 in Brasília
        $this->travelTo(Carbon::parse('2026-11-19 17:00:00', 'UTC'));
        $this->sendReminders();
        $this->assertSame(['Dentista'], $this->push->titles());
        $this->assertSame('Às 14:10 (em 10 min) · Rua A, 10', $this->push->sent[0]['message']['body']);
        $this->assertSame('/calendar?event='.$dentist->id, $this->push->sent[0]['message']['url']);

        $this->push->reset();
        $this->travelTo(Carbon::parse('2026-11-19 17:05:00', 'UTC'));
        $this->sendReminders();
        $this->assertSame([], $this->push->titles());

        $this->travelTo(Carbon::parse('2026-11-19 17:25:00', 'UTC'));
        $this->sendReminders();
        $this->assertSame(['Mais tarde'], $this->push->titles());
    }

    public function test_recurring_event_reminds_each_occurrence(): void
    {
        $user = $this->brtUser();
        $this->subscribe($user);
        $this->onlyTasks($user);
        app(NotificationPreferences::class)->update($user, ['events' => true]);

        // Daily at 08:00 in Brasília since Monday
        $gym = CalendarEvent::factory()->create(['user_id' => $user->id, 'title' => 'Academia', 'recurrence_rule' => 'FREQ=DAILY',
            'start_date' => '2026-11-16 11:00:00', 'end_date' => '2026-11-16 12:00:00']);

        $this->travelTo(Carbon::parse('2026-11-19 10:50:00', 'UTC'));
        $this->sendReminders();
        $this->travelTo(Carbon::parse('2026-11-20 10:50:00', 'UTC'));
        $this->sendReminders();

        $this->assertSame(['Academia', 'Academia'], $this->push->titles());
        // A repetition opens its own day: "{series id}:{date}"
        $this->assertSame('/calendar?event='.$gym->id.'%3A2026-11-19', $this->push->sent[0]['message']['url']);
        $this->assertDatabaseCount('reminder_deliveries', 2);
    }

    public function test_evening_review_goes_out_at_local_time_with_the_day_summary(): void
    {
        $user = $this->brtUser();
        $this->subscribe($user);

        // Today (Brasília): 2 done, 1 open (due today) and 1 overdue; one done yesterday does not count
        Task::factory()->count(2)->create(['user_id' => $user->id, 'status' => TaskStatus::Completed, 'completed_at' => '2026-11-19 15:00:00']);
        Task::factory()->create(['user_id' => $user->id, 'status' => TaskStatus::Completed, 'completed_at' => '2026-11-19 02:00:00']);
        Task::factory()->create(['user_id' => $user->id, 'due_date' => '2026-11-19 00:00:00']);
        Task::factory()->create(['user_id' => $user->id, 'due_date' => '2026-11-17 00:00:00']);
        Task::factory()->create(['user_id' => $user->id, 'due_date' => '2026-11-21 00:00:00']);

        $bank = BankConnectionAccount::factory()->create([
            'bank_connection_id' => BankConnection::factory()->create(['user_id' => $user->id])->id,
        ]);
        foreach (['new', 'new', 'new', 'matched'] as $status) {
            BankConnectionTransaction::create([
                'bank_connection_account_id' => $bank->id, 'user_id' => $user->id, 'external_transaction_id' => (string) Str::uuid(),
                'date' => '2026-11-19', 'description' => 'Pix', 'amount_cents' => 1000, 'direction' => 'out',
                'status' => 'posted', 'payload' => [], 'review_status' => $status,
            ]);
        }
        Transaction::factory()->expense()->create(['user_id' => $user->id, 'amount' => 120.5, 'status' => TransactionStatus::Pending, 'transaction_date' => '2026-11-20']);
        Transaction::factory()->expense()->create(['user_id' => $user->id, 'amount' => 80, 'status' => TransactionStatus::Pending, 'transaction_date' => '2026-11-21']);

        // 20:55 in Brasília: not yet
        $this->travelTo(Carbon::parse('2026-11-19 23:55:00', 'UTC'));
        $this->sendReminders();
        $this->assertSame([], $this->push->titles());

        // 21:00 in Brasília = 00:00 UTC of the next day
        $this->travelTo(Carbon::parse('2026-11-20 00:00:00', 'UTC'));
        $this->sendReminders();
        $this->assertSame(['Fechar o dia'], $this->push->titles());
        $message = $this->push->sent[0]['message'];
        $this->assertSame('/dashboard?ritual=evening', $message['url']);
        $this->assertSame(
            '2 tarefas feitas, 2 abertas. 3 itens do banco em A lançar. 1 conta vence amanhã (R$ 120,50).',
            $message['body'],
        );
        // The local day names it, not the UTC one
        $this->assertDatabaseHas('reminder_deliveries', ['user_id' => $user->id, 'kind' => 'evening_review', 'reference' => '2026-11-19']);

        $this->push->reset();
        $this->travelTo(Carbon::parse('2026-11-20 00:05:00', 'UTC'));
        $this->sendReminders();
        $this->assertSame([], $this->push->titles());
    }

    public function test_evening_review_follows_the_chosen_time_and_can_be_turned_off(): void
    {
        $user = $this->brtUser();
        $this->subscribe($user);
        app(NotificationPreferences::class)->update($user, ['evening_review_time' => '22:30']);

        $this->travelTo(Carbon::parse('2026-11-20 00:00:00', 'UTC'));
        $this->sendReminders();
        $this->assertSame([], $this->push->titles());

        $this->travelTo(Carbon::parse('2026-11-20 01:30:00', 'UTC'));
        $this->sendReminders();
        $this->assertSame(['Fechar o dia'], $this->push->titles());
        $this->assertSame('Tudo em dia. Bom descanso!', $this->push->sent[0]['message']['body']);

        app(NotificationPreferences::class)->update($user->fresh(), ['evening_review' => false]);
        $this->push->reset();
        $this->travelTo(Carbon::parse('2026-11-21 01:30:00', 'UTC'));
        $this->sendReminders();
        $this->assertSame([], $this->push->titles());
    }

    public function test_weekly_review_only_on_sunday_at_local_time(): void
    {
        $user = $this->brtUser();
        $this->subscribe($user);
        Task::factory()->count(3)->create(['user_id' => $user->id, 'status' => TaskStatus::Completed, 'completed_at' => '2026-11-20 12:00:00']);

        // Saturday 18:00 in Brasília
        $this->travelTo(Carbon::parse('2026-11-21 21:00:00', 'UTC'));
        $this->sendReminders();
        $this->assertNotContains('Revisão da semana', $this->push->titles());

        // Sunday 17:55 in Brasília
        $this->travelTo(Carbon::parse('2026-11-22 20:55:00', 'UTC'));
        $this->sendReminders();
        $this->assertNotContains('Revisão da semana', $this->push->titles());

        // Sunday 18:00 in Brasília
        $this->travelTo(Carbon::parse('2026-11-22 21:00:00', 'UTC'));
        $this->sendReminders();
        $weekly = array_values(array_filter($this->push->sent, fn ($s) => $s['message']['title'] === 'Revisão da semana'));
        $this->assertCount(1, $weekly);
        $this->assertSame('/dashboard?ritual=weekly', $weekly[0]['message']['url']);
        $this->assertStringContainsString('3 tarefas feitas na semana.', $weekly[0]['message']['body']);
        $this->assertDatabaseHas('reminder_deliveries', ['kind' => 'weekly_review', 'reference' => '2026-11-22', 'scheduled_for' => '2026-11-22 21:00:00']);

        $this->push->reset();
        $this->travelTo(Carbon::parse('2026-11-22 21:10:00', 'UTC'));
        $this->sendReminders();
        $this->assertNotContains('Revisão da semana', $this->push->titles());
    }

    public function test_morning_summary_only_when_enabled(): void
    {
        $user = $this->brtUser();
        $this->subscribe($user);
        Task::factory()->count(2)->create(['user_id' => $user->id, 'due_date' => '2026-11-19 00:00:00']);
        CalendarEvent::factory()->create(['user_id' => $user->id, 'title' => 'Reunião',
            'start_date' => '2026-11-19 12:30:00', 'end_date' => '2026-11-19 13:00:00']);

        // 07:30 in Brasília, disabled by default
        $this->travelTo(Carbon::parse('2026-11-19 10:30:00', 'UTC'));
        $this->sendReminders();
        $this->assertSame([], $this->push->titles());

        app(NotificationPreferences::class)->update($user, ['morning_summary' => true]);
        $this->travelTo(Carbon::parse('2026-11-19 10:35:00', 'UTC'));
        $this->sendReminders();
        $this->assertSame(['Bom dia'], $this->push->titles());
        $this->assertSame('Hoje: 2 tarefas e 1 evento (o primeiro às 09:30).', $this->push->sent[0]['message']['body']);
        $this->assertSame('/dashboard', $this->push->sent[0]['message']['url']);
    }

    public function test_hidden_modules_send_nothing_and_stay_out_of_the_rituals(): void
    {
        $user = $this->brtUser(['settings' => ['modules' => ['tasks' => false, 'calendar' => false]]]);
        $this->subscribe($user);
        app(NotificationPreferences::class)->update($user, ['morning_summary' => true, 'morning_summary_time' => '14:00', 'evening_review_time' => '14:00']);

        $this->task($user->fresh(), '2026-11-19 14:00:00', ['title' => 'Tarefa escondida']);
        Task::factory()->create(['user_id' => $user->id, 'due_date' => '2026-11-19 00:00:00']);
        CalendarEvent::factory()->create(['user_id' => $user->id, 'title' => 'Evento escondido',
            'start_date' => '2026-11-19 17:10:00', 'end_date' => '2026-11-19 18:00:00']);

        // 14:00 in Brasília: the task and the event would be due, and both rituals go out without them
        $this->travelTo(Carbon::parse('2026-11-19 17:00:30', 'UTC'));
        $this->sendReminders();

        $this->assertEqualsCanonicalizing(['Bom dia', 'Fechar o dia'], $this->push->titles());
        $bodies = array_column(array_column($this->push->sent, 'message'), 'body', 'title');
        $this->assertSame('Nada marcado para hoje.', $bodies['Bom dia']);
        $this->assertSame('Tudo em dia. Bom descanso!', $bodies['Fechar o dia']);
    }

    public function test_expired_subscription_is_removed_and_others_still_receive(): void
    {
        $user = $this->brtUser();
        $gone = $this->subscribe($user, 'https://fcm.googleapis.com/fcm/send/gone');
        $alive = $this->subscribe($user, 'https://fcm.googleapis.com/fcm/send/alive');
        $this->onlyTasks($user);
        $this->task($user, '2026-11-19 14:00:00', ['title' => 'Reunião']);
        $this->push->results[$gone->endpoint] = PushResult::Expired;

        $this->travelTo(Carbon::parse('2026-11-19 17:00:00', 'UTC'));
        $this->sendReminders();

        $this->assertCount(2, $this->push->sent);
        $this->assertModelMissing($gone);
        $this->assertNotNull($alive->fresh()->last_used_at);
        $this->assertNotNull(DB::table('reminder_deliveries')->value('sent_at'));
    }

    public function test_reminder_no_device_accepted_is_retried_on_next_run(): void
    {
        $user = $this->brtUser();
        $sub = $this->subscribe($user);
        $this->onlyTasks($user);
        $this->task($user, '2026-11-19 14:00:00', ['title' => 'Treino']);
        $this->push->results[$sub->endpoint] = PushResult::Failed;

        $this->travelTo(Carbon::parse('2026-11-19 17:00:00', 'UTC'));
        $this->sendReminders();
        $this->assertDatabaseCount('reminder_deliveries', 0);
        $this->assertTrue(PushSubscription::whereKey($sub->id)->exists());

        unset($this->push->results[$sub->endpoint]);
        $this->travelTo(Carbon::parse('2026-11-19 17:05:00', 'UTC'));
        $this->sendReminders();
        $this->assertSame(['Treino', 'Treino'], $this->push->titles());
        $this->assertDatabaseCount('reminder_deliveries', 1);
    }

    public function test_nothing_is_sent_without_vapid_keys(): void
    {
        $user = $this->brtUser();
        $this->subscribe($user);
        $this->task($user, '2026-11-19 14:00:00');
        $this->push->configured = false;

        $this->travelTo(Carbon::parse('2026-11-19 17:00:00', 'UTC'));
        $this->sendReminders();

        $this->assertSame([], $this->push->sent);
        $this->assertDatabaseCount('reminder_deliveries', 0);
    }
}
