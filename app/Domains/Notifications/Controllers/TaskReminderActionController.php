<?php

namespace App\Domains\Notifications\Controllers;

use App\Domains\Finance\Services\UserClock;
use App\Domains\Tasks\DTOs\TaskDTO;
use App\Domains\Tasks\Enums\TaskStatus;
use App\Domains\Tasks\Models\Task;
use App\Domains\Tasks\Services\TaskService;
use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Buttons of a task notification. Called by the service worker without a session token: the
 * `signed:relative` middleware checks signature and expiry; here we check the task belongs to the
 * signed user. Changes go through the Tasks domain service, like the app does.
 */
class TaskReminderActionController extends Controller
{
    public function __construct(
        private readonly TaskService $tasks,
    ) {}

    public function complete(Request $request, string $taskId): JsonResponse
    {
        $task = $this->signedTask($request, $taskId);
        if ($task instanceof JsonResponse) {
            return $task;
        }

        if ($task->status === TaskStatus::Completed) {
            return $this->success(['id' => $task->id, 'status' => $task->status->value], 'Tarefa já estava concluída');
        }

        $task = $this->tasks->complete($task);

        return $this->success(['id' => $task->id, 'status' => $task->status->value], 'Tarefa concluída');
    }

    /** Moves the due time to one hour from now (user's time); the reminder fires again then. */
    public function snooze(Request $request, string $taskId): JsonResponse
    {
        $task = $this->signedTask($request, $taskId);
        if ($task instanceof JsonResponse) {
            return $task;
        }

        if (! in_array($task->status, [TaskStatus::Pending, TaskStatus::InProgress], true)) {
            return $this->success(['id' => $task->id, 'status' => $task->status?->value], 'Tarefa já fechada');
        }

        $until = CarbonImmutable::now(UserClock::timezone($task->user_id))->addHour()->startOfMinute();
        $task = $this->tasks->update($task, TaskDTO::fromArray([
            'due_date' => $until->toDateString(),
            'due_time' => $until->format('H:i'),
        ]));

        return $this->success([
            'id' => $task->id,
            'due_date' => $until->toDateString(),
            'due_time' => $until->format('H:i'),
        ], 'Adiada para '.$until->format('H:i'));
    }

    private function signedTask(Request $request, string $taskId): Task|JsonResponse
    {
        $task = Task::query()->find($taskId);
        if ($task === null) {
            return $this->notFound('Tarefa não encontrada.');
        }

        if ($task->user_id !== (string) $request->query('user')) {
            return $this->forbidden('Acesso negado.');
        }

        return $task;
    }
}
