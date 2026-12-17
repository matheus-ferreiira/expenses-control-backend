<?php

namespace Tests\Feature\Tasks;

use App\Domains\Tasks\Models\Task;
use App\Domains\Tasks\Models\TaskList;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Tudo que se escolhe ao criar também se edita depois, e `null` limpa o campo
 * (antes o detalhe mandava undefined e o valor antigo ficava).
 */
class TaskUpdateFieldsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-11-19 15:00:00');
    }

    private function updateTask(User $user, Task $task, array $data)
    {
        return $this->actingAs($user, 'sanctum')->putJson("/api/v1/tasks/{$task->id}", $data);
    }

    // ── Limpar com null ───────────────────────────────────────────────────────

    public function test_null_description_clears_it(): void
    {
        $user = User::factory()->create();
        $task = Task::factory()->create(['user_id' => $user->id, 'description' => 'Antiga']);

        $this->updateTask($user, $task, ['description' => null])
            ->assertOk()
            ->assertJsonPath('data.description', null);

        $this->assertNull($task->fresh()->description);
    }

    public function test_null_due_date_clears_date_and_time(): void
    {
        $user = User::factory()->create();
        $task = Task::factory()->create([
            'user_id' => $user->id,
            'due_date' => '2026-11-25 09:30:00',
            'has_due_time' => true,
        ]);

        $this->updateTask($user, $task, ['due_date' => null])
            ->assertOk()
            ->assertJsonPath('data.due_date', null)
            ->assertJsonPath('data.due_time', null);

        $this->assertNull($task->fresh()->due_date);
        $this->assertFalse($task->fresh()->has_due_time);
    }

    public function test_absent_fields_are_kept(): void
    {
        $user = User::factory()->create();
        $list = TaskList::factory()->create(['user_id' => $user->id]);
        $task = Task::factory()->create([
            'user_id' => $user->id,
            'description' => 'Fica',
            'due_date' => '2026-11-25 09:30:00',
            'has_due_time' => true,
            'task_list_id' => $list->id,
            'estimated_minutes' => 30,
        ]);

        $this->updateTask($user, $task, ['title' => 'Só o título'])->assertOk();

        $fresh = $task->fresh();
        $this->assertSame('Fica', $fresh->description);
        $this->assertSame('2026-11-25 09:30', $fresh->due_date->format('Y-m-d H:i'));
        $this->assertTrue($fresh->has_due_time);
        $this->assertSame($list->id, $fresh->task_list_id);
        $this->assertSame(30, $fresh->estimated_minutes);
    }

    // ── Data e horário ────────────────────────────────────────────────────────

    public function test_changing_only_the_date_keeps_the_time(): void
    {
        $user = User::factory()->create();
        $task = Task::factory()->create([
            'user_id' => $user->id,
            'due_date' => '2026-11-25 09:30:00',
            'has_due_time' => true,
        ]);

        $this->updateTask($user, $task, ['due_date' => '2026-11-27'])
            ->assertOk()
            ->assertJsonPath('data.due_date', '2026-11-27')
            ->assertJsonPath('data.due_time', '09:30');
    }

    public function test_changing_only_the_time_keeps_the_date(): void
    {
        $user = User::factory()->create();
        $task = Task::factory()->create(['user_id' => $user->id, 'due_date' => '2026-11-25 00:00:00']);

        $this->updateTask($user, $task, ['due_time' => '18:45'])
            ->assertOk()
            ->assertJsonPath('data.due_date', '2026-11-25')
            ->assertJsonPath('data.due_time', '18:45');

        $this->assertTrue($task->fresh()->has_due_time);
    }

    public function test_null_time_removes_time_and_keeps_date(): void
    {
        $user = User::factory()->create();
        $task = Task::factory()->create([
            'user_id' => $user->id,
            'due_date' => '2026-11-25 09:30:00',
            'has_due_time' => true,
        ]);

        $this->updateTask($user, $task, ['due_time' => null])
            ->assertOk()
            ->assertJsonPath('data.due_date', '2026-11-25')
            ->assertJsonPath('data.due_time', null);

        $this->assertFalse($task->fresh()->has_due_time);
    }

    public function test_time_without_any_date_is_rejected(): void
    {
        $user = User::factory()->create();
        $task = Task::factory()->create(['user_id' => $user->id, 'due_date' => null]);

        $this->updateTask($user, $task, ['due_time' => '10:00'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('due_time');

        $this->assertNull($task->fresh()->due_date);
    }

    public function test_creating_with_time_but_no_date_is_rejected(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/tasks', ['title' => 'Sem dia', 'due_time' => '10:00'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('due_time');

        $this->assertDatabaseCount('tasks', 0);
    }

    // ── Repetição ─────────────────────────────────────────────────────────────

    public function test_recurrence_can_be_changed_after_creation(): void
    {
        $user = User::factory()->create();
        $task = Task::factory()->create(['user_id' => $user->id, 'due_date' => '2026-11-19 00:00:00']);

        $this->updateTask($user, $task, [
            'recurrence_type' => 'weekly',
            'recurrence_config' => ['days_of_week' => [1, 3]],
        ])
            ->assertOk()
            ->assertJsonPath('data.recurrence_type', 'weekly')
            ->assertJsonPath('data.recurrence_config.days_of_week', [1, 3]);
    }

    public function test_stopping_recurrence_clears_its_rule(): void
    {
        $user = User::factory()->create();
        $task = Task::factory()->create([
            'user_id' => $user->id,
            'due_date' => '2026-11-19 00:00:00',
            'recurrence_type' => 'custom',
            'recurrence_config' => ['interval' => 3, 'interval_unit' => 'days'],
        ]);

        $this->updateTask($user, $task, ['recurrence_type' => 'none'])
            ->assertOk()
            ->assertJsonPath('data.recurrence_type', 'none')
            ->assertJsonPath('data.recurrence_config', null);
    }

    public function test_recurring_task_cannot_lose_its_date(): void
    {
        $user = User::factory()->create();
        $task = Task::factory()->create([
            'user_id' => $user->id,
            'due_date' => '2026-11-19 00:00:00',
            'recurrence_type' => 'daily',
        ]);

        $this->updateTask($user, $task, ['due_date' => null])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('due_date');

        $this->assertNotNull($task->fresh()->due_date);
    }

    public function test_recurrence_without_date_is_rejected(): void
    {
        $user = User::factory()->create();
        $task = Task::factory()->create(['user_id' => $user->id, 'due_date' => null]);

        $this->updateTask($user, $task, ['recurrence_type' => 'daily'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('due_date');

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/tasks', ['title' => 'Rotina', 'recurrence_type' => 'daily'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('due_date');
    }

    public function test_stopping_recurrence_and_clearing_date_together_is_allowed(): void
    {
        $user = User::factory()->create();
        $task = Task::factory()->create([
            'user_id' => $user->id,
            'due_date' => '2026-11-19 00:00:00',
            'recurrence_type' => 'daily',
        ]);

        $this->updateTask($user, $task, ['recurrence_type' => 'none', 'due_date' => null])->assertOk();

        $this->assertNull($task->fresh()->due_date);
    }

    // ── Lista e estimativa ────────────────────────────────────────────────────

    public function test_list_can_be_changed_and_cleared(): void
    {
        $user = User::factory()->create();
        $list = TaskList::factory()->create(['user_id' => $user->id, 'name' => 'Casa']);
        $task = Task::factory()->create(['user_id' => $user->id]);

        $this->updateTask($user, $task, ['task_list_id' => $list->id])
            ->assertOk()
            ->assertJsonPath('data.task_list_id', $list->id)
            ->assertJsonPath('data.task_list.name', 'Casa');

        $this->updateTask($user, $task, ['task_list_id' => null])
            ->assertOk()
            ->assertJsonPath('data.task_list_id', null);

        $this->assertNull($task->fresh()->task_list_id);
    }

    public function test_cannot_move_task_to_another_users_list(): void
    {
        $user = User::factory()->create();
        $foreignList = TaskList::factory()->create();
        $task = Task::factory()->create(['user_id' => $user->id]);

        $this->updateTask($user, $task, ['task_list_id' => $foreignList->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('task_list_id');

        $this->assertNull($task->fresh()->task_list_id);
    }

    public function test_estimated_minutes_can_be_set_and_cleared(): void
    {
        $user = User::factory()->create();
        $task = Task::factory()->create(['user_id' => $user->id]);

        $this->updateTask($user, $task, ['estimated_minutes' => 45])
            ->assertOk()
            ->assertJsonPath('data.estimated_minutes', 45);

        $this->updateTask($user, $task, ['estimated_minutes' => null])
            ->assertOk()
            ->assertJsonPath('data.estimated_minutes', null);

        $this->updateTask($user, $task, ['estimated_minutes' => 0])->assertUnprocessable();
    }

    public function test_new_subtask_comes_back_as_not_done(): void
    {
        $user = User::factory()->create();
        $task = Task::factory()->create(['user_id' => $user->id]);

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/tasks/{$task->id}/subtasks", ['title' => 'Conferir'])
            ->assertCreated()
            ->assertJsonPath('data.is_completed', false);
    }

    public function test_user_cannot_edit_another_users_task(): void
    {
        $user = User::factory()->create();
        $task = Task::factory()->create(['description' => 'Original']);

        $this->updateTask($user, $task, ['description' => null])->assertForbidden();

        $this->assertSame('Original', $task->fresh()->description);
    }
}
