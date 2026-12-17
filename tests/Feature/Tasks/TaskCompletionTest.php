<?php

namespace Tests\Feature\Tasks;

use App\Domains\Tasks\Models\Subtask;
use App\Domains\Tasks\Models\Task;
use App\Domains\Tasks\Services\TaskService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Concluir e reabrir dão o mesmo resultado por qualquer caminho (PATCH /complete, PATCH /reopen,
 * PUT com status, assistente): completed_at certo, subtarefas concluídas e a rotina seguindo.
 * Relatórios e histórico da rotina filtram por completed_at.
 */
class TaskCompletionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-11-19 15:00:00'); // 12:00 em Brasília
    }

    private function dailyTask(User $user, array $overrides = []): Task
    {
        return Task::factory()->create([
            'user_id' => $user->id,
            'recurrence_type' => 'daily',
            'recurrence_config' => ['interval' => 1],
            'due_date' => '2026-11-19 08:00:00',
            'has_due_time' => true,
            ...$overrides,
        ]);
    }

    // ── PUT com status ────────────────────────────────────────────────────────

    public function test_put_status_completed_sets_completed_at_and_completes_subtasks(): void
    {
        $user = User::factory()->create();
        $task = Task::factory()->create(['user_id' => $user->id]);
        Subtask::factory()->count(2)->create(['task_id' => $task->id, 'is_completed' => false]);

        $this->actingAs($user, 'sanctum')
            ->putJson("/api/v1/tasks/{$task->id}", ['status' => 'completed'])
            ->assertOk()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.completed_subtasks_count', 2);

        $this->assertNotNull($task->fresh()->completed_at);
        $this->assertSame(0, Subtask::where('task_id', $task->id)->where('is_completed', false)->count());
        $this->assertSame(0, Subtask::where('task_id', $task->id)->whereNull('completed_at')->count());
    }

    public function test_put_status_completed_on_recurring_task_generates_next_occurrence(): void
    {
        $user = User::factory()->create();
        $task = $this->dailyTask($user);

        $this->actingAs($user, 'sanctum')
            ->putJson("/api/v1/tasks/{$task->id}", ['status' => 'completed'])
            ->assertOk();

        $next = Task::where('parent_task_id', $task->id)->first();
        $this->assertNotNull($next, 'concluir pelo PUT também precisa gerar a próxima ocorrência');
        $this->assertSame('2026-11-20 08:00', $next->due_date->format('Y-m-d H:i'));
        $this->assertSame('pending', $next->status->value);
    }

    public function test_put_status_pending_on_completed_task_clears_completed_at(): void
    {
        $user = User::factory()->create();
        $task = Task::factory()->completed()->create(['user_id' => $user->id]);

        $this->actingAs($user, 'sanctum')
            ->putJson("/api/v1/tasks/{$task->id}", ['status' => 'pending'])
            ->assertOk()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.completed_at', null);

        $this->assertNull($task->fresh()->completed_at);
    }

    public function test_put_without_status_keeps_completion(): void
    {
        $user = User::factory()->create();
        $task = Task::factory()->completed()->create(['user_id' => $user->id]);
        $completedAt = $task->completed_at->toDateTimeString();

        $this->actingAs($user, 'sanctum')
            ->putJson("/api/v1/tasks/{$task->id}", ['title' => 'Renomeada'])
            ->assertOk();

        $this->assertSame('completed', $task->fresh()->status->value);
        $this->assertSame($completedAt, $task->fresh()->completed_at->toDateTimeString());
    }

    // ── PATCH /complete ───────────────────────────────────────────────────────

    public function test_complete_only_touches_open_subtasks(): void
    {
        $user = User::factory()->create();
        $task = Task::factory()->create(['user_id' => $user->id]);
        $done = Subtask::factory()->create([
            'task_id' => $task->id,
            'is_completed' => true,
            'completed_at' => '2026-11-10 10:00:00',
        ]);
        $open = Subtask::factory()->create(['task_id' => $task->id, 'is_completed' => false]);

        $this->actingAs($user, 'sanctum')
            ->patchJson("/api/v1/tasks/{$task->id}/complete")
            ->assertOk();

        $this->assertSame('2026-11-10 10:00:00', $done->fresh()->completed_at->toDateTimeString());
        $this->assertTrue($open->fresh()->is_completed);
        $this->assertNotNull($open->fresh()->completed_at);
    }

    public function test_completing_twice_keeps_completed_at_and_does_not_duplicate_next(): void
    {
        $user = User::factory()->create();
        $task = $this->dailyTask($user);

        $this->actingAs($user, 'sanctum')->patchJson("/api/v1/tasks/{$task->id}/complete")->assertOk();
        $firstCompletedAt = $task->fresh()->completed_at->toDateTimeString();

        $this->travel(5)->minutes();
        $this->actingAs($user, 'sanctum')->patchJson("/api/v1/tasks/{$task->id}/complete")->assertOk();

        $this->assertSame($firstCompletedAt, $task->fresh()->completed_at->toDateTimeString());
        $this->assertSame(1, Task::where('parent_task_id', $task->id)->count());
    }

    public function test_user_cannot_complete_another_users_task(): void
    {
        $user = User::factory()->create();
        $task = Task::factory()->create();

        $this->actingAs($user, 'sanctum')
            ->patchJson("/api/v1/tasks/{$task->id}/complete")
            ->assertForbidden();

        $this->assertSame('pending', $task->fresh()->status->value);
        $this->assertNull($task->fresh()->completed_at);
    }

    // ── PATCH /reopen ─────────────────────────────────────────────────────────

    public function test_reopen_clears_completion_and_keeps_subtasks(): void
    {
        $user = User::factory()->create();
        $task = Task::factory()->create(['user_id' => $user->id]);
        $subtask = Subtask::factory()->create(['task_id' => $task->id, 'is_completed' => false]);

        $this->actingAs($user, 'sanctum')->patchJson("/api/v1/tasks/{$task->id}/complete")->assertOk();

        $this->actingAs($user, 'sanctum')
            ->patchJson("/api/v1/tasks/{$task->id}/reopen")
            ->assertOk()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.completed_at', null);

        $this->assertNull($task->fresh()->completed_at);
        $this->assertTrue($subtask->fresh()->is_completed, 'o que já foi feito continua feito');
    }

    public function test_undo_reopens_only_the_subtasks_the_completion_closed(): void
    {
        $user = User::factory()->create();
        $task = Task::factory()->create(['user_id' => $user->id]);
        $before = $task->subtasks()->create(['title' => 'Já estava feita', 'position' => 1, 'is_completed' => true]);
        $closed = $task->subtasks()->create(['title' => 'Fechada agora', 'position' => 2]);
        $foreign = Task::factory()->create()->subtasks()->create(['title' => 'De outra', 'position' => 1, 'is_completed' => true]);

        $this->actingAs($user, 'sanctum')->patchJson("/api/v1/tasks/{$task->id}/complete")->assertOk();
        $this->actingAs($user, 'sanctum')
            ->patchJson("/api/v1/tasks/{$task->id}/reopen", ['subtask_ids' => [$closed->id, $foreign->id]])
            ->assertOk()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.completed_subtasks_count', 1);

        $this->assertTrue($before->fresh()->is_completed);
        $this->assertFalse($closed->fresh()->is_completed);
        $this->assertNull($closed->fresh()->completed_at);
        $this->assertTrue($foreign->fresh()->is_completed);
    }

    public function test_reopen_and_complete_again_does_not_duplicate_next_occurrence(): void
    {
        $user = User::factory()->create();
        $task = $this->dailyTask($user);

        $this->actingAs($user, 'sanctum')->patchJson("/api/v1/tasks/{$task->id}/complete")->assertOk();
        $this->actingAs($user, 'sanctum')->patchJson("/api/v1/tasks/{$task->id}/reopen")->assertOk();
        $this->actingAs($user, 'sanctum')->patchJson("/api/v1/tasks/{$task->id}/complete")->assertOk();

        $this->assertSame(1, Task::where('parent_task_id', $task->id)->count());
        $this->assertNotNull($task->fresh()->completed_at);
    }

    public function test_user_cannot_reopen_another_users_task(): void
    {
        $user = User::factory()->create();
        $task = Task::factory()->completed()->create();

        $this->actingAs($user, 'sanctum')
            ->patchJson("/api/v1/tasks/{$task->id}/reopen")
            ->assertForbidden();

        $this->assertSame('completed', $task->fresh()->status->value);
        $this->assertNotNull($task->fresh()->completed_at);
    }

    // ── Contrato usado pelo assistente / tela Hoje ───────────────────────────

    public function test_task_service_complete_sets_completed_at(): void
    {
        $user = User::factory()->create();
        $task = Task::factory()->create(['user_id' => $user->id]);

        $result = app(TaskService::class)->complete($task);

        $this->assertSame('completed', $result->status->value);
        $this->assertNotNull($result->completed_at);
        $this->assertTrue($result->relationLoaded('subtasks'));
    }

    public function test_recurrence_history_counts_completions_made_through_put(): void
    {
        $user = User::factory()->create();
        $task = $this->dailyTask($user);

        $this->actingAs($user, 'sanctum')
            ->putJson("/api/v1/tasks/{$task->id}", ['status' => 'completed'])
            ->assertOk();

        $this->actingAs($user, 'sanctum')
            ->getJson("/api/v1/tasks/{$task->id}/recurrence-history")
            ->assertOk()
            ->assertJsonPath('data.completed_count', 1)
            ->assertJsonPath('data.total_count', 1) // a próxima, em aberto, ainda não conta
            ->assertJsonCount(1, 'data.recent_completions')
            ->assertJsonPath('data.recent_completions.0.completed_at', fn ($v) => $v !== null);
    }
}
