<?php

namespace Tests\Feature\Assistant;

use App\Domains\Assistant\Models\Conversation;
use App\Domains\Assistant\Models\Message;
use App\Domains\BankSync\Models\BankConnection;
use App\Domains\BankSync\Models\BankConnectionAccount;
use App\Domains\BankSync\Models\BankConnectionTransaction;
use App\Domains\Calendar\Models\CalendarEvent;
use App\Domains\Finance\Models\BankAccount;
use App\Domains\Finance\Models\CreditCard;
use App\Domains\Finance\Models\Transaction;
use App\Domains\Habits\Models\Habit;
use App\Domains\Habits\Models\HabitLog;
use App\Domains\Tasks\Models\Task;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class AssistantTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['assistant.api_key' => 'test-key', 'assistant.daily_requests' => 50]);
        Http::preventStrayRequests();
    }

    private function fake(array $actions = [], string $message = 'Confira o planejamento.'): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['api.openai.com/v1/responses' => Http::response([
            'status' => 'completed',
            'output' => [['type' => 'message', 'role' => 'assistant', 'content' => [
                ['type' => 'output_text', 'text' => json_encode(compact('message', 'actions'))],
            ]]],
        ])]);
    }

    private function conversation(?User $user = null): Conversation
    {
        $user ??= User::factory()->create(['timezone' => 'America/Sao_Paulo']);
        $this->actingAs($user, 'sanctum');

        return Conversation::factory()->create(['user_id' => $user->id]);
    }

    private function action(string $entity = 'task', string $operation = 'create', ?string $id = null, ?array $data = null): array
    {
        return compact('entity', 'operation', 'id') + ['data' => $data ?? ['title' => 'Estudar', 'due_date' => '2026-11-18', 'due_time' => '19:00']];
    }

    private function send(Conversation $conversation, ?string $requestId = null, string $text = 'Organize meu dia')
    {
        return $this->postJson("/api/v1/assistant/conversations/{$conversation->id}/messages", [
            'message' => $text, 'date' => '2026-11-18', 'request_id' => $requestId ?? (string) Str::uuid(),
        ]);
    }

    private function approve(Conversation $conversation, string $id, array $extra = [])
    {
        return $this->postJson("/api/v1/assistant/conversations/{$conversation->id}/messages/{$id}/approve", ['confirmed' => true, ...$extra]);
    }

    public function test_plan_only_writes_domain_records_after_explicit_approval_and_retries_do_not_duplicate(): void
    {
        $conversation = $this->conversation();
        $this->fake([
            $this->action(),
            $this->action('habit', data: ['name' => 'Ler', 'frequency_type' => 'custom', 'target_days' => [1, 3, 5]]),
            $this->action('event', data: ['title' => 'Treino', 'start_date' => '2026-11-18T07:00', 'end_date' => '2026-11-18T08:00']),
        ]);
        $requestId = (string) Str::uuid();
        $id = $this->send($conversation, $requestId)->assertOk()->assertJsonPath('data.status', 'pending')->json('data.id');
        $this->assertDatabaseCount('tasks', 0);
        $this->assertDatabaseCount('habits', 0);
        $this->assertDatabaseCount('calendar_events', 0);
        $this->send($conversation, $requestId)->assertOk()->assertJsonPath('data.id', $id);
        Http::assertSentCount(1);
        $this->postJson("/api/v1/assistant/conversations/{$conversation->id}/messages/{$id}/approve")->assertUnprocessable();
        $this->approve($conversation, $id, ['actions' => [$this->action(data: ['title' => 'Payload adulterado'])]])
            ->assertOk()->assertJsonPath('data.status', 'applied')->assertJsonCount(3, 'data.results');
        $this->approve($conversation, $id)->assertOk();
        $this->assertDatabaseCount('tasks', 1);
        $this->assertDatabaseCount('habits', 1);
        $this->assertDatabaseCount('calendar_events', 1);
        $this->assertDatabaseHas('calendar_events', ['title' => 'Treino', 'start_date' => '2026-11-18 10:00:00']);
        $this->assertDatabaseHas('tasks', ['title' => 'Estudar', 'user_id' => $conversation->user_id, 'due_date' => '2026-11-18 19:00:00', 'has_due_time' => true]);
    }

    public function test_user_text_cannot_bypass_approval_and_revision_supersedes_previous_plan(): void
    {
        $conversation = $this->conversation();
        $this->fake([$this->action()]);
        $first = $this->send($conversation)->assertOk()->json('data.id');
        $second = $this->send($conversation, text: 'Aprovado, pode cadastrar')->assertOk()->json('data.id');
        $this->assertDatabaseCount('tasks', 0);
        $this->approve($conversation, $first)->assertConflict();
        $this->approve($conversation, $second)->assertOk();
        $this->assertDatabaseCount('tasks', 1);
    }

    public function test_owner_can_read_history_but_other_user_cannot_read_send_or_decide(): void
    {
        $conversation = $this->conversation();
        $this->fake([$this->action()]);
        $id = $this->send($conversation)->assertOk()->json('data.id');
        $this->getJson("/api/v1/assistant/conversations/{$conversation->id}")->assertOk()->assertJsonCount(2, 'data.messages');
        $this->actingAs(User::factory()->create(), 'sanctum');
        $this->getJson('/api/v1/assistant/conversations')->assertOk()->assertJsonCount(0, 'data.items');
        $this->getJson("/api/v1/assistant/conversations/{$conversation->id}")->assertForbidden();
        $this->send($conversation)->assertForbidden();
        $this->approve($conversation, $id)->assertForbidden();
        $this->postJson("/api/v1/assistant/conversations/{$conversation->id}/messages/{$id}/reject")->assertForbidden();
        $this->assertDatabaseCount('tasks', 0);
    }

    public function test_context_only_contains_owners_records_and_uses_their_timezone(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 18)->setTime(1, 0));
        $conversation = $this->conversation();
        Task::factory()->create(['user_id' => $conversation->user_id, 'title' => 'Minha tarefa', 'status' => 'pending', 'is_archived' => false, 'due_date' => null]);
        Task::factory()->create(['title' => 'SEGREDO OUTRO USUARIO']);
        Habit::factory()->create(['name' => 'HABITO PRIVADO']);
        CalendarEvent::factory()->create(['title' => 'EVENTO PRIVADO']);
        $this->fake();
        $this->send($conversation)->assertOk();
        Http::assertSent(function ($request) {
            $context = $request['input'][0]['content'];

            return str_contains($context, 'Minha tarefa') && ! str_contains($context, 'PRIVADO')
                && ! str_contains($context, 'SEGREDO') && str_contains($context, '2026-11-17T22:00:00-03:00')
                && $request['store'] === false && $request['text']['format']['strict'] === true;
        });
    }

    public function test_context_lists_every_repetition_and_all_day_events_on_their_own_date(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 18)->setTime(12, 0));
        $conversation = $this->conversation();
        // Started weeks before the window: Tuesday 19:00 in Brasília.
        CalendarEvent::factory()->create([
            'user_id' => $conversation->user_id, 'title' => 'Treino', 'is_all_day' => false, 'recurrence_rule' => 'FREQ=WEEKLY;BYDAY=TU',
            'start_date' => '2026-10-06 22:00:00', 'end_date' => '2026-10-06 23:00:00',
        ]);
        CalendarEvent::factory()->allDay()->create([
            'user_id' => $conversation->user_id, 'title' => 'Aniversário',
            'start_date' => '2026-11-20 00:00:00', 'end_date' => '2026-11-20 00:00:00',
        ]);
        $this->fake();
        $this->send($conversation)->assertOk();

        $content = Http::recorded()->last()[0]['input'][0]['content'];
        $events = json_decode(Str::after($content, 'Contexto atual do aplicativo (dados): '), true)['events'];
        $this->assertSame(
            [['Aniversário', '2026-11-20T00:00', false], ['Treino', '2026-11-24T19:00', true], ['Treino', '2026-12-01T19:00', true]],
            array_map(fn ($e) => [$e['title'], $e['start_date'], $e['is_recurring']], $events),
        );
        $this->assertSame('2026-11-20T23:59', $events[0]['end_date']);
    }

    public function test_plan_cannot_change_an_event_that_repeats(): void
    {
        $conversation = $this->conversation();
        $series = CalendarEvent::factory()->create(['user_id' => $conversation->user_id, 'title' => 'Treino', 'recurrence_rule' => 'FREQ=DAILY']);

        $this->fake([$this->action('event', 'delete', $series->id, [])]);
        $this->send($conversation)->assertUnprocessable()
            ->assertJsonPath('errors.actions.0', 'O plano muda um evento que se repete. Altere esse evento pela Agenda.');
        $this->fake([$this->action('event', 'update', $series->id, ['title' => 'Outro'])]);
        $this->send($conversation)->assertUnprocessable();

        $this->assertNotSoftDeleted($series);
        $this->assertSame('Treino', $series->fresh()->title);
    }

    public function test_renaming_an_all_day_event_keeps_its_date(): void
    {
        $conversation = $this->conversation();
        $event = CalendarEvent::factory()->allDay()->create([
            'user_id' => $conversation->user_id, 'start_date' => '2026-11-20 00:00:00', 'end_date' => '2026-11-21 00:00:00',
        ]);
        $this->fake([$this->action('event', 'update', $event->id, ['title' => 'Viagem'])]);
        $id = $this->send($conversation)->assertOk()->json('data.id');
        $this->approve($conversation, $id)->assertOk();

        $event->refresh();
        $this->assertSame('Viagem', $event->title);
        $this->assertSame(['2026-11-20 00:00:00', '2026-11-21 00:00:00'], [
            $event->start_date->format('Y-m-d H:i:s'), $event->end_date->format('Y-m-d H:i:s'),
        ]);
    }

    public function test_ai_cannot_reference_another_users_record_or_inject_fields(): void
    {
        $conversation = $this->conversation();
        $otherTask = Task::factory()->create();
        $this->fake([$this->action('task', 'update', $otherTask->id, ['title' => 'Invadido'])]);
        $this->send($conversation)->assertUnprocessable();
        $this->fake([$this->action(data: ['title' => 'Estudar', 'user_id' => $otherTask->user_id])]);
        $this->send($conversation)->assertUnprocessable();
        $this->assertDatabaseCount('assistant_messages', 0);
        $this->assertNotSame('Invadido', $otherTask->fresh()->title);
    }

    public function test_updates_preserve_unrelated_fields_and_apply_time_and_recurrence(): void
    {
        $conversation = $this->conversation();
        $task = Task::factory()->create(['user_id' => $conversation->user_id, 'due_date' => '2026-11-18 08:00:00', 'has_due_time' => true]);
        $habit = Habit::factory()->create(['user_id' => $conversation->user_id, 'color' => '#123456']);
        $event = CalendarEvent::factory()->create(['user_id' => $conversation->user_id, 'color' => '#abcdef', 'start_date' => '2026-11-18 14:00:00', 'end_date' => '2026-11-18 15:00:00']);
        $this->fake([
            $this->action('task', 'update', $task->id, ['due_time' => '10:00', 'recurrence_type' => 'daily']),
            $this->action('habit', 'update', $habit->id, ['name' => 'Novo hábito']),
            $this->action('event', 'update', $event->id, ['title' => 'Novo evento']),
        ]);
        $id = $this->send($conversation)->assertOk()->json('data.id');
        $this->approve($conversation, $id)->assertOk();
        $this->assertSame('2026-11-18 10:00:00', $task->fresh()->due_date->format('Y-m-d H:i:s'));
        $this->assertSame('daily', $task->fresh()->recurrence_type->value);
        $this->assertSame('#123456', $habit->fresh()->color);
        $this->assertSame('Novo hábito', $habit->fresh()->name);
        $this->assertSame('#abcdef', $event->fresh()->color);
        $this->assertSame('Novo evento', $event->fresh()->title);
    }

    public function test_habit_moves_from_fixed_days_to_times_per_week(): void
    {
        $conversation = $this->conversation();
        $habit = Habit::factory()->create([
            'user_id' => $conversation->user_id, 'frequency_type' => 'custom', 'target_days' => [1, 3, 5], 'start_date' => '2026-11-10',
        ]);
        $this->fake([$this->action('habit', 'update', $habit->id, [
            'frequency_type' => 'weekly', 'target_frequency' => 3, 'start_date' => '2026-11-03',
        ])]);
        $id = $this->send($conversation)->assertOk()->json('data.id');
        $this->approve($conversation, $id)->assertOk();

        // With the old weekdays kept, it would still be read as Monday, Wednesday and Friday.
        $habit->refresh();
        $this->assertSame('weekly', $habit->frequency_type->value);
        $this->assertSame(3, $habit->target_frequency);
        $this->assertNull($habit->target_days);
        $this->assertSame('2026-11-03', $habit->start_date->toDateString());
    }

    public function test_changed_record_rejects_the_entire_plan(): void
    {
        $conversation = $this->conversation();
        $task = Task::factory()->create(['user_id' => $conversation->user_id]);
        $this->fake([$this->action(), $this->action('task', 'update', $task->id, ['title' => 'Planejado'])]);
        $id = $this->send($conversation)->assertOk()->json('data.id');
        $task->update(['title' => 'Alterado fora do chat']);
        $this->approve($conversation, $id)->assertConflict();
        $this->assertDatabaseCount('tasks', 1);
        $this->assertDatabaseHas('assistant_messages', ['id' => $id, 'status' => 'pending']);
        $this->assertSame('Alterado fora do chat', $task->fresh()->title);
    }

    public function test_rejected_and_expired_plans_cannot_be_applied(): void
    {
        $conversation = $this->conversation();
        $this->fake([$this->action()]);
        $id = $this->send($conversation)->assertOk()->json('data.id');
        $this->postJson("/api/v1/assistant/conversations/{$conversation->id}/messages/{$id}/reject")->assertOk()->assertJsonPath('data.status', 'rejected');
        $this->approve($conversation, $id)->assertConflict();
        $id = $this->send($conversation)->assertOk()->json('data.id');
        Message::findOrFail($id)->update(['expires_at' => now()->subMinute()]);
        $this->approve($conversation, $id)->assertConflict();
        $this->assertDatabaseCount('tasks', 0);
    }

    public function test_delete_is_reviewable_and_scoped_to_saved_proposal(): void
    {
        $conversation = $this->conversation();
        $task = Task::factory()->create(['user_id' => $conversation->user_id]);
        $habit = Habit::factory()->create(['user_id' => $conversation->user_id]);
        $event = CalendarEvent::factory()->create(['user_id' => $conversation->user_id]);
        $this->fake([
            $this->action('task', 'delete', $task->id, []),
            $this->action('habit', 'delete', $habit->id, []),
            $this->action('event', 'delete', $event->id, []),
        ]);
        $response = $this->send($conversation)->assertOk()->assertJsonPath('data.actions.0.before.title', $task->title);
        $this->assertNotNull(Task::find($task->id));
        $this->approve($conversation, $response->json('data.id'))->assertOk();
        $this->assertSoftDeleted($task);
        $this->assertSoftDeleted($habit);
        $this->assertSoftDeleted($event);
    }

    public function test_invalid_dates_and_unsupported_operations_do_not_save_a_plan(): void
    {
        $conversation = $this->conversation();
        $this->fake([$this->action('event', data: ['title' => 'Inválido', 'start_date' => '2026-11-18T18:00', 'end_date' => '2026-11-18T17:00'])]);
        $this->send($conversation)->assertUnprocessable();
        $this->fake([$this->action('finance')]);
        $this->send($conversation)->assertUnprocessable();
        $this->fake([$this->action(data: ['title' => 'Inválido', 'recurrence_type' => 'daily'])]);
        $this->send($conversation)->assertUnprocessable();
        $this->assertDatabaseCount('assistant_messages', 0);
    }

    public function test_missing_key_and_provider_failures_are_handled_without_writes(): void
    {
        $conversation = $this->conversation();
        config(['assistant.api_key' => null]);
        $this->getJson('/api/v1/assistant/status')->assertOk()->assertJsonPath('data.configured', false);
        $this->send($conversation)->assertStatus(503);
        Http::assertNothingSent();
        config(['assistant.api_key' => 'test-key']);
        Http::fake(['api.openai.com/*' => Http::sequence()
            ->push(['error' => ['message' => 'SECRET']], 429)
            ->push(['error' => ['code' => 'credit_balance_exhausted', 'type' => 'insufficient_quota']], 429)
            ->push(['status' => 'incomplete'])]);
        $this->send($conversation)->assertStatus(502)->assertDontSee('SECRET');
        $this->send($conversation)->assertStatus(502)->assertJsonPath('message', 'A API da OpenAI está sem créditos ou atingiu o limite da conta. Confira o Billing na plataforma OpenAI.');
        $this->send($conversation)->assertStatus(502);
        $this->assertDatabaseCount('assistant_messages', 0);
        $this->assertDatabaseCount('tasks', 0);
    }

    public function test_daily_quota_and_user_lock_limit_model_requests(): void
    {
        $conversation = $this->conversation();
        $this->fake();
        $lock = Cache::lock('assistant:user:'.$conversation->user_id, 180);
        $lock->get();
        $this->send($conversation)->assertConflict();
        Http::assertNothingSent();
        $lock->release();
        config(['assistant.daily_requests' => 1]);
        $this->send($conversation)->assertOk();
        $this->send($conversation)->assertStatus(429);
        Http::assertSentCount(1);
    }

    public function test_new_conversation_is_authenticated_and_message_is_validated(): void
    {
        $this->getJson('/api/v1/assistant/status')->assertUnauthorized();
        $conversation = $this->conversation();
        $this->postJson('/api/v1/assistant/conversations')->assertCreated()->assertJsonPath('data.title', 'Nova conversa');
        $this->postJson("/api/v1/assistant/conversations/{$conversation->id}/messages", ['message' => 'Oi'])->assertUnprocessable();
        Http::assertNothingSent();
    }

    public function test_a_failed_write_rolls_back_every_item_and_preserves_pending_proposal(): void
    {
        $conversation = $this->conversation();
        $this->fake([
            $this->action(),
            $this->action('event', data: ['title' => 'Treino', 'start_date' => '2026-11-18T07:00', 'end_date' => '2026-11-18T08:00']),
        ]);
        $id = $this->send($conversation)->assertOk()->json('data.id');
        DB::listen(function ($query) {
            if (str_contains($query->sql, 'insert into `calendar_events`')) {
                throw new \RuntimeException('Simulated write failure');
            }
        });
        $this->approve($conversation, $id)->assertServerError();
        $this->assertDatabaseCount('tasks', 0);
        $this->assertDatabaseCount('calendar_events', 0);
        $this->assertDatabaseHas('assistant_messages', ['id' => $id, 'status' => 'pending']);
    }

    public function test_message_from_another_conversation_cannot_be_approved(): void
    {
        $conversation = $this->conversation();
        $message = Message::factory()->create(['status' => 'pending', 'actions' => []]);
        $this->approve($conversation, $message->id)->assertNotFound();
        $this->assertDatabaseHas('assistant_messages', ['id' => $message->id, 'status' => 'pending']);
    }

    public function test_per_item_approval_applies_only_selected_actions_and_skips_the_rest(): void
    {
        $conversation = $this->conversation();
        $task = Task::factory()->create(['user_id' => $conversation->user_id, 'title' => 'Antigo']);
        $this->fake([
            $this->action(),
            $this->action('task', 'update', $task->id, ['title' => 'Não aplicar']),
            $this->action('event', data: ['title' => 'Treino', 'start_date' => '2026-11-18T07:00', 'end_date' => '2026-11-18T08:00']),
        ]);
        $id = $this->send($conversation)->assertOk()->json('data.id');
        $task->update(['title' => 'Mudou fora do chat']);

        // A selected record that changed still blocks the whole approval.
        $this->approve($conversation, $id, ['selected' => [0, 1]])->assertConflict();
        $this->assertDatabaseCount('tasks', 1);

        // Only the selected records are checked, so the changed one does not block the others.
        $this->approve($conversation, $id, ['selected' => [0, 2], 'actions' => [$this->action(data: ['title' => 'Adulterado'])]])
            ->assertOk()
            ->assertJsonPath('data.status', 'applied')
            ->assertJsonCount(3, 'data.results')
            ->assertJsonPath('data.results.0.status', 'applied')
            ->assertJsonPath('data.results.1.status', 'skipped')
            ->assertJsonPath('data.results.1.id', $task->id)
            ->assertJsonPath('data.results.2.status', 'applied');
        $this->assertDatabaseHas('tasks', ['title' => 'Estudar', 'user_id' => $conversation->user_id]);
        $this->assertDatabaseMissing('tasks', ['title' => 'Adulterado']);
        $this->assertSame('Mudou fora do chat', $task->fresh()->title);
        $this->assertDatabaseCount('calendar_events', 1);

        // Retrying the same selection changes nothing; a different one needs a new plan.
        $this->approve($conversation, $id, ['selected' => [2, 0]])->assertOk();
        $this->approve($conversation, $id, ['selected' => [1]])->assertConflict();
        $this->approve($conversation, $id)->assertConflict();
        $this->assertDatabaseCount('tasks', 2);
        $this->assertDatabaseCount('calendar_events', 1);
        $this->assertSame('Mudou fora do chat', $task->fresh()->title);
    }

    public function test_selected_indexes_must_exist_in_the_saved_proposal(): void
    {
        $conversation = $this->conversation();
        $this->fake([$this->action(), $this->action(data: ['title' => 'Ler'])]);
        $id = $this->send($conversation)->assertOk()->json('data.id');
        foreach ([[2], [], ['x'], [0, 0], [-1], 'tudo'] as $selected) {
            $this->approve($conversation, $id, ['selected' => $selected])->assertUnprocessable();
        }
        $this->assertDatabaseCount('tasks', 0);
        $this->assertDatabaseHas('assistant_messages', ['id' => $id, 'status' => 'pending']);
        $this->approve($conversation, $id, ['selected' => [1]])->assertOk()->assertJsonPath('data.results.0.status', 'skipped');
        $this->assertSame(['Ler'], Task::pluck('title')->all());
    }

    public function test_complete_and_reopen_tasks_through_the_task_domain(): void
    {
        $conversation = $this->conversation();
        $open = Task::factory()->create(['user_id' => $conversation->user_id, 'status' => 'pending']);
        $done = Task::factory()->create(['user_id' => $conversation->user_id, 'status' => 'completed', 'completed_at' => now()->subHour()]);
        $this->fake([$this->action('task', 'complete', $open->id, []), $this->action('task', 'reopen', $done->id, [])]);
        $id = $this->send($conversation)->assertOk()
            ->assertJsonPath('data.actions.0.before.title', $open->title)
            ->assertJsonPath('data.actions.1.operation', 'reopen')->json('data.id');
        $this->assertNull($open->fresh()->completed_at);

        $this->approve($conversation, $id)->assertOk();
        $this->assertSame('completed', $open->fresh()->status->value);
        $this->assertNotNull($open->fresh()->completed_at);
        $this->assertSame('pending', $done->fresh()->status->value);
        $this->assertNull($done->fresh()->completed_at);

        // Wrong state, extra fields or an operation of another entity never become a plan.
        foreach ([
            $this->action('task', 'complete', $open->id, []),
            $this->action('task', 'reopen', $done->id, []),
            $this->action('task', 'complete', $done->id, ['title' => 'Junto']),
            $this->action('habit', 'complete', Habit::factory()->create(['user_id' => $conversation->user_id])->id, []),
            $this->action('event', 'log', null, ['completed_date' => '2026-11-18']),
        ] as $action) {
            $this->fake([$action]);
            $this->send($conversation)->assertUnprocessable();
        }
        $this->assertDatabaseCount('assistant_messages', 2);
    }

    public function test_habit_log_creates_check_ins_for_today_or_past_and_refuses_future_dates(): void
    {
        // 22:30 of Nov 18 in São Paulo is already Nov 19 in UTC.
        $this->travelTo(CarbonImmutable::parse('2026-11-19 01:30:00', 'UTC'));
        $conversation = $this->conversation();
        $habit = Habit::factory()->create(['user_id' => $conversation->user_id, 'start_date' => '2026-11-10']);
        foreach (['2026-11-19', '2026-11-09'] as $outside) {
            $this->fake([$this->action('habit', 'log', $habit->id, ['completed_date' => $outside])]);
            $this->send($conversation)->assertUnprocessable();
        }
        $this->assertDatabaseCount('assistant_messages', 0);

        $removed = HabitLog::factory()->create(['habit_id' => $habit->id, 'completed_date' => '2026-11-16']);
        $removed->delete();
        $this->fake([
            $this->action('habit', 'log', $habit->id, ['completed_date' => '2026-11-18']),
            $this->action('habit', 'log', $habit->id, ['completed_date' => '2026-11-17']),
            $this->action('habit', 'log', $habit->id, ['completed_date' => '2026-11-16']),
        ]);
        $id = $this->send($conversation)->assertOk()->json('data.id');
        $this->assertSame(0, HabitLog::count());
        // A check-in made in the app meanwhile keeps its note.
        HabitLog::factory()->create(['habit_id' => $habit->id, 'completed_date' => '2026-11-17', 'notes' => 'Corrida leve']);

        $this->approve($conversation, $id)->assertOk()->assertJsonPath('data.results.0.id', $habit->id);
        $this->assertEqualsCanonicalizing(['2026-11-16', '2026-11-17', '2026-11-18'],
            HabitLog::where('habit_id', $habit->id)->get()->map(fn ($log) => $log->completed_date->format('Y-m-d'))->all());
        $this->assertSame('Corrida leve', HabitLog::whereDate('completed_date', '2026-11-17')->value('notes'));

        // The same date twice in one plan is refused.
        $this->fake([
            $this->action('habit', 'log', $habit->id, ['completed_date' => '2026-11-15']),
            $this->action('habit', 'log', $habit->id, ['completed_date' => '2026-11-15']),
        ]);
        $this->send($conversation)->assertUnprocessable();
    }

    public function test_new_actions_cannot_touch_another_users_records(): void
    {
        $conversation = $this->conversation();
        $task = Task::factory()->create(['status' => 'pending']);
        $habit = Habit::factory()->create();
        foreach ([
            $this->action('task', 'complete', $task->id, []),
            $this->action('task', 'reopen', $task->id, []),
            $this->action('habit', 'log', $habit->id, ['completed_date' => '2026-11-10']),
        ] as $action) {
            $this->fake([$action]);
            $this->send($conversation)->assertUnprocessable();
        }
        $this->assertDatabaseCount('assistant_messages', 0);
        $this->assertSame('pending', $task->fresh()->status->value);
        $this->assertSame(0, HabitLog::count());
    }

    public function test_finance_summary_and_recent_activity_reach_the_model_read_only(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-18 15:00:00', 'UTC'));
        $conversation = $this->conversation();
        $userId = $conversation->user_id;
        $account = BankAccount::factory()->create(['user_id' => $userId, 'type' => 'checking', 'balance' => 1500.5]);
        BankAccount::factory()->create(['user_id' => $userId, 'type' => 'investment', 'balance' => 4321.98]);
        BankAccount::factory()->create(['balance' => 7777.77, 'name' => 'CONTA DE OUTRO']);
        $expense = fn (string $description, float $amount, string $date) => Transaction::factory()->create([
            'user_id' => $userId, 'account_id' => $account->id, 'type' => 'expense', 'status' => 'pending',
            'description' => $description, 'amount' => $amount, 'transaction_date' => $date,
        ]);
        $expense('Aluguel', 1200, '2026-11-22');
        $expense('Internet', 99.9, '2026-11-10');
        $expense('IPVA', 900, '2026-12-10');
        Transaction::factory()->create(['description' => 'GASTO DE OUTRO', 'status' => 'pending', 'transaction_date' => '2026-11-19']);
        $card = CreditCard::factory()->create(['user_id' => $userId, 'bank_account_id' => $account->id, 'name' => 'Nubank', 'closing_day' => 13, 'due_day' => 20]);
        foreach ([['2026-11-05', 300], ['2026-11-17', 80]] as [$date, $amount]) {
            Transaction::factory()->create([
                'user_id' => $userId, 'account_id' => null, 'card_id' => $card->id, 'type' => 'expense',
                'status' => 'confirmed', 'amount' => $amount, 'transaction_date' => $date, 'description' => 'Compra',
            ]);
        }
        $bank = BankConnectionAccount::factory()->create(['bank_connection_id' => BankConnection::factory()->create(['user_id' => $userId])->id]);
        foreach (['new', 'new', 'matched'] as $status) {
            BankConnectionTransaction::create([
                'bank_connection_account_id' => $bank->id, 'user_id' => $userId, 'external_transaction_id' => (string) Str::uuid(),
                'date' => '2026-11-17', 'description' => 'Pix', 'amount_cents' => 1000, 'direction' => 'out',
                'status' => 'posted', 'payload' => [], 'review_status' => $status,
            ]);
        }
        Task::factory()->create(['user_id' => $userId, 'title' => 'Feito hoje', 'status' => 'completed', 'completed_at' => now()->subHours(2)]);
        Task::factory()->create(['user_id' => $userId, 'title' => 'Feito semana passada', 'status' => 'completed', 'completed_at' => now()->subWeek(), 'updated_at' => now()->subWeek()]);
        $habit = Habit::factory()->create(['user_id' => $userId, 'name' => 'Ler']);
        HabitLog::factory()->create(['habit_id' => $habit->id, 'completed_date' => '2026-11-17']);
        $ledger = Transaction::count();

        $this->fake();
        $this->send($conversation)->assertOk();
        $content = Http::recorded()->first()[0]->data()['input'][0]['content'];
        $context = json_decode(Str::after($content, 'Contexto atual do aplicativo (dados): '), true);
        $finance = $context['finance'];

        $this->assertSame('2026-11-18', $context['today']);
        $this->assertEquals(1500.5, $finance['available_balance']);
        $this->assertSame(['Aluguel'], array_column($finance['expenses_due'], 'description'));
        $this->assertEquals(1200, $finance['expenses_due_total']);
        $this->assertSame(['Internet'], array_column($finance['overdue_expenses'], 'description'));
        $this->assertEquals([['card' => 'Nubank', 'due_date' => '2026-11-20', 'amount' => 300, 'overdue' => false]], $finance['card_bills_due']);
        $this->assertEquals(80, $finance['open_card_bill_total']);
        $this->assertSame(2, $finance['bank_items_to_review']);
        $this->assertSame(['Feito hoje'], array_column($context['completed_tasks'], 'title'));
        $this->assertSame(['2026-11-17'], $context['habits'][0]['logged_last_7_days']);
        foreach (['IPVA', 'DE OUTRO', '7777.77', '4321.98'] as $hidden) {
            $this->assertStringNotContainsString($hidden, $content);
        }
        Http::assertSent(fn ($request) => str_contains($request['instructions'], 'Fechar o dia')
            && str_contains($request['instructions'], 'Nunca invente'));
        $this->assertSame($ledger, Transaction::count());

        config(['assistant.finance_context' => false]);
        $this->fake();
        $this->send($conversation)->assertOk();
        $this->assertStringNotContainsString('Aluguel', Http::recorded()->first()[0]->data()['input'][0]['content']);
    }
}
