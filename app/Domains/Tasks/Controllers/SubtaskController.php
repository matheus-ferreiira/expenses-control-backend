<?php

namespace App\Domains\Tasks\Controllers;

use App\Domains\Tasks\Models\Subtask;
use App\Domains\Tasks\Models\Task;
use App\Domains\Tasks\Resources\SubtaskResource;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SubtaskController extends Controller
{
    public function store(Request $request, Task $task): JsonResponse
    {
        $this->authorize('update', $task);

        $data = $request->validate([
            'title' => ['required', 'string', 'max:500'],
            'position' => ['nullable', 'integer'],
        ]);

        $subtask = $task->subtasks()->create([
            'title' => $data['title'],
            'position' => $data['position'] ?? $task->subtasks()->count() + 1,
        ]);

        // refresh: is_completed vem do padrão da tabela (sem ele, a resposta dizia null)
        return $this->created(new SubtaskResource($subtask->refresh()));
    }

    public function update(Request $request, Task $task, Subtask $subtask): JsonResponse
    {
        $this->authorize('update', $task);
        abort_unless($subtask->task_id === $task->id, 404);

        $data = $request->validate([
            'title' => ['sometimes', 'required', 'string', 'max:500'],
            'is_completed' => ['sometimes', 'boolean'],
        ]);

        if (isset($data['is_completed'])) {
            $data['completed_at'] = $data['is_completed'] ? now() : null;
        }

        $subtask->update($data);

        return $this->success(new SubtaskResource($subtask));
    }

    public function destroy(Request $request, Task $task, Subtask $subtask): JsonResponse
    {
        $this->authorize('update', $task);
        abort_unless($subtask->task_id === $task->id, 404);
        $subtask->delete();

        return $this->noContent();
    }
}
