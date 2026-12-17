<?php

namespace Tests\Feature\Notifications;

use App\Domains\Notifications\Services\TaskActionLinks;
use App\Domains\Tasks\Enums\RecurrenceType;
use App\Domains\Tasks\Enums\TaskStatus;
use App\Domains\Tasks\Models\Task;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class TaskReminderActionTest extends TestCase
{
    use RefreshDatabase, UsesFakePush;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFakePush();
        $this->travelTo(Carbon::parse('2026-11-19 17:00:00', 'UTC')); // 14:00 in Brasília
    }

    private function links(): TaskActionLinks
    {
        return app(TaskActionLinks::class);
    }

    private function pendingTask(?string $userId = null): Task
    {
        return Task::factory()->create([
            'user_id' => $userId ?? $this->brtUser()->id,
            'due_date' => '2026-11-19 14:00:00',
            'has_due_time' => true,
        ]);
    }

    public function test_valid_link_completes_the_task_without_a_session(): void
    {
        $task = $this->pendingTask();
        $url = $this->links()->for($task)['complete'];

        $this->postJson($url)->assertOk()->assertJsonPath('data.status', 'completed');

        $task->refresh();
        $this->assertSame(TaskStatus::Completed, $task->status);
        $this->assertNotNull($task->completed_at);

        // Clicking again is harmless
        $this->postJson($url)->assertOk()->assertJsonPath('message', 'Tarefa já estava concluída');
    }

    public function test_completing_a_recurring_task_goes_through_the_tasks_domain(): void
    {
        $task = Task::factory()->create([
            'user_id' => $this->brtUser()->id,
            'due_date' => '2026-11-19 14:00:00',
            'has_due_time' => true,
            'recurrence_type' => RecurrenceType::Daily,
            'recurrence_config' => ['interval' => 1],
        ]);

        $this->postJson($this->links()->for($task)['complete'])->assertOk();

        // CompleteTaskAction creates the next occurrence, as the app does
        $this->assertSame(1, Task::where('parent_task_id', $task->id)->count());
    }

    public function test_valid_link_snoozes_one_hour_from_now_in_user_time(): void
    {
        $task = $this->pendingTask();

        $this->postJson($this->links()->for($task)['snooze'])
            ->assertOk()
            ->assertJsonPath('data.due_date', '2026-11-19')
            ->assertJsonPath('data.due_time', '15:00');

        $task->refresh();
        $this->assertSame('2026-11-19 15:00:00', $task->due_date->format('Y-m-d H:i:s'));
        $this->assertTrue($task->has_due_time);
        $this->assertSame(TaskStatus::Pending, $task->status);
    }

    public function test_tampered_link_is_refused(): void
    {
        $task = $this->pendingTask();
        $other = $this->pendingTask();
        $url = $this->links()->for($task)['complete'];

        // Another task id with the same signature
        $this->postJson(str_replace($task->id, $other->id, $url))->assertForbidden();
        // Another user in the query
        $this->postJson(preg_replace('/user=[^&]+/', 'user='.$other->user_id, $url))->assertForbidden();
        // Signature changed
        $this->postJson(preg_replace('/signature=([0-9a-f])/', 'signature=0$1', $url))->assertForbidden();
        // No signature at all
        $this->postJson("/api/v1/push/actions/tasks/{$task->id}/complete?user={$task->user_id}")->assertForbidden();

        $this->assertSame(TaskStatus::Pending, $task->fresh()->status);
        $this->assertSame(TaskStatus::Pending, $other->fresh()->status);
    }

    public function test_expired_link_is_refused(): void
    {
        $task = $this->pendingTask();
        $links = $this->links()->for($task);

        $this->travel(25)->hours();

        $this->postJson($links['complete'])->assertForbidden();
        $this->postJson($links['snooze'])->assertForbidden();
        $task->refresh();
        $this->assertSame(TaskStatus::Pending, $task->status);
        $this->assertSame('2026-11-19 14:00:00', $task->due_date->format('Y-m-d H:i:s'));
    }

    public function test_link_signed_for_another_user_cannot_touch_the_task(): void
    {
        $owner = $this->brtUser();
        $intruder = $this->brtUser();
        $task = $this->pendingTask($owner->id);

        // Validly signed, but naming a user that does not own the task
        foreach (['push.tasks.complete', 'push.tasks.snooze'] as $route) {
            $path = URL::temporarySignedRoute($route, now()->addHour(), ['taskId' => $task->id, 'user' => $intruder->id], absolute: false);
            $this->postJson($path)->assertForbidden();
        }

        $task->refresh();
        $this->assertSame(TaskStatus::Pending, $task->status);
        $this->assertSame('2026-11-19 14:00:00', $task->due_date->format('Y-m-d H:i:s'));
    }

    public function test_deleted_task_returns_not_found(): void
    {
        $task = $this->pendingTask();
        $url = $this->links()->for($task)['complete'];
        $task->delete();

        $this->postJson($url)->assertNotFound();
    }
}
