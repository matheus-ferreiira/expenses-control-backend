<?php

namespace Tests\Feature\Tasks;

use App\Domains\Tasks\Actions\RollRecurringTaskOccurrencesAction;
use App\Domains\Tasks\Enums\RecurrenceType;
use App\Domains\Tasks\Models\Task;
use App\Domains\Tasks\Models\TaskList;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * O que vale para a rotina inteira: encerrar, mudar a regra e o histórico.
 */
class TaskSeriesTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-11-19 15:00:00');
        $this->user = User::factory()->create();
    }

    /** Rotina diária: feita ontem-ontem, esquecida ontem e em aberto hoje. */
    private function dailySeries(): array
    {
        $base = ['user_id' => $this->user->id, 'title' => 'Alongar', 'recurrence_type' => RecurrenceType::Daily];
        $first = Task::factory()->create($base + [
            'due_date' => '2026-11-17', 'status' => 'completed', 'completed_at' => '2026-11-17 12:00:00',
        ]);
        $missed = Task::factory()->create($base + ['parent_task_id' => $first->id, 'due_date' => '2026-11-18']);
        $today = Task::factory()->create($base + ['parent_task_id' => $first->id, 'due_date' => '2026-11-19']);

        return [$first, $missed, $today];
    }

    private function rollTomorrow(): int
    {
        $this->travelTo('2026-11-20 15:00:00');

        return app(RollRecurringTaskOccurrencesAction::class)->executeForUser($this->user->id);
    }

    // ── Excluir ───────────────────────────────────────────────────────────────

    public function test_deleting_one_occurrence_keeps_the_routine(): void
    {
        [, $missed, $today] = $this->dailySeries();

        $this->actingAs($this->user, 'sanctum')->deleteJson("/api/v1/tasks/{$today->id}")->assertNoContent();

        $this->assertSoftDeleted($today);
        $this->assertNotSoftDeleted($missed);
        $this->assertSame(1, $this->rollTomorrow());
    }

    public function test_deleting_the_series_ends_the_routine_and_keeps_what_was_done(): void
    {
        [$first, $missed, $today] = $this->dailySeries();

        $this->actingAs($this->user, 'sanctum')
            ->deleteJson("/api/v1/tasks/{$missed->id}?scope=series")
            ->assertNoContent();

        $this->assertSoftDeleted($missed);
        $this->assertSoftDeleted($today);
        $this->assertNotSoftDeleted($first);
        $this->assertSame('completed', $first->fresh()->status->value);
        $this->assertSame(0, $this->rollTomorrow());
    }

    public function test_deleting_the_series_does_not_bring_back_a_skipped_last_day(): void
    {
        [$first, , $today] = $this->dailySeries();
        $today->delete();

        $this->actingAs($this->user, 'sanctum')
            ->deleteJson("/api/v1/tasks/{$first->id}?scope=series")
            ->assertNoContent();

        $this->assertSame(0, $this->rollTomorrow());
    }

    public function test_deleting_a_series_leaves_other_tasks_alone(): void
    {
        [, , $today] = $this->dailySeries();
        $other = Task::factory()->create(['user_id' => $this->user->id, 'recurrence_type' => 'daily', 'due_date' => '2026-11-19']);
        $foreign = Task::factory()->create(['recurrence_type' => 'daily', 'due_date' => '2026-11-19']);

        $this->actingAs($this->user, 'sanctum')->deleteJson("/api/v1/tasks/{$today->id}?scope=series")->assertNoContent();

        foreach ([$other, $foreign] as $task) {
            $this->assertNotSoftDeleted($task);
            $this->assertSame(RecurrenceType::Daily, $task->fresh()->recurrence_type);
        }
    }

    public function test_user_cannot_delete_another_users_series(): void
    {
        [, , $today] = $this->dailySeries();

        $this->actingAs(User::factory()->create(), 'sanctum')
            ->deleteJson("/api/v1/tasks/{$today->id}?scope=series")
            ->assertForbidden();

        $this->assertNotSoftDeleted($today);
        $this->assertSame(RecurrenceType::Daily, $today->fresh()->recurrence_type);
    }

    public function test_delete_rejects_unknown_scope(): void
    {
        [, , $today] = $this->dailySeries();

        $this->actingAs($this->user, 'sanctum')
            ->deleteJson("/api/v1/tasks/{$today->id}?scope=tudo")
            ->assertUnprocessable();

        $this->assertNotSoftDeleted($today);
    }

    // ── Regra ─────────────────────────────────────────────────────────────────

    public function test_stopping_on_an_overdue_occurrence_stops_the_routine(): void
    {
        [, $missed, $today] = $this->dailySeries();

        $this->actingAs($this->user, 'sanctum')
            ->putJson("/api/v1/tasks/{$missed->id}", ['recurrence_type' => 'none'])
            ->assertOk();

        $this->assertSame(RecurrenceType::None, $today->fresh()->recurrence_type);
        $this->assertSame(0, $this->rollTomorrow());
    }

    public function test_changing_the_rule_reaches_every_occurrence(): void
    {
        [, $missed, $today] = $this->dailySeries();

        $this->actingAs($this->user, 'sanctum')
            ->putJson("/api/v1/tasks/{$missed->id}", [
                'recurrence_type' => 'weekly',
                'recurrence_config' => ['days_of_week' => [1]],
            ])
            ->assertOk();

        $fresh = $today->fresh();
        $this->assertSame(RecurrenceType::Weekly, $fresh->recurrence_type);
        $this->assertSame(['days_of_week' => [1]], $fresh->recurrence_config);
        $this->assertSame('2026-11-19', $fresh->due_date->toDateString());
    }

    public function test_editing_other_fields_does_not_touch_other_occurrences(): void
    {
        [, $missed, $today] = $this->dailySeries();

        $this->actingAs($this->user, 'sanctum')
            ->putJson("/api/v1/tasks/{$missed->id}", ['title' => 'Alongar 10 min', 'priority' => 'high'])
            ->assertOk();

        $this->assertSame('Alongar', $today->fresh()->title);
        $this->assertSame(RecurrenceType::Daily, $today->fresh()->recurrence_type);
    }

    // ── Histórico ─────────────────────────────────────────────────────────────

    public function test_history_ignores_today_still_open_and_the_next_one(): void
    {
        [, $missed, $today] = $this->dailySeries();
        $missed->update(['status' => 'completed', 'completed_at' => '2026-11-18 12:00:00']);
        $url = "/api/v1/tasks/{$today->id}/recurrence-history";

        $this->actingAs($this->user, 'sanctum')->getJson($url)
            ->assertJsonPath('data.current_streak', 2)
            ->assertJsonPath('data.completion_rate', 100)
            ->assertJsonPath('data.total_count', 2);

        // Concluir a de hoje gera a de amanhã: a sequência cresce, não zera
        $this->actingAs($this->user, 'sanctum')->patchJson("/api/v1/tasks/{$today->id}/complete")->assertOk();
        $this->actingAs($this->user, 'sanctum')->getJson($url)
            ->assertJsonPath('data.current_streak', 3)
            ->assertJsonPath('data.total_count', 3);
    }

    public function test_history_counts_missed_days_but_not_skipped_ones(): void
    {
        [$first, , $today] = $this->dailySeries();
        $skipped = Task::factory()->create([
            'user_id' => $this->user->id, 'parent_task_id' => $first->id,
            'recurrence_type' => 'daily', 'due_date' => '2026-11-16',
        ]);
        $skipped->delete();

        $this->actingAs($this->user, 'sanctum')
            ->getJson("/api/v1/tasks/{$today->id}/recurrence-history")
            ->assertJsonPath('data.total_count', 2)
            ->assertJsonPath('data.completed_count', 1)
            ->assertJsonPath('data.completion_rate', 50)
            ->assertJsonPath('data.current_streak', 0);
    }

    // ── Listas ────────────────────────────────────────────────────────────────

    public function test_deleting_a_list_keeps_its_tasks_without_list(): void
    {
        $list = TaskList::factory()->create(['user_id' => $this->user->id]);
        $task = Task::factory()->create(['user_id' => $this->user->id, 'task_list_id' => $list->id]);

        $this->actingAs($this->user, 'sanctum')->deleteJson("/api/v1/task-lists/{$list->id}")->assertNoContent();

        $this->assertNotSoftDeleted($task);
        $this->assertNull($task->fresh()->task_list_id);

        $this->actingAs($this->user, 'sanctum')
            ->putJson("/api/v1/tasks/{$task->id}", ['task_list_id' => $list->id])
            ->assertUnprocessable();
    }
}
