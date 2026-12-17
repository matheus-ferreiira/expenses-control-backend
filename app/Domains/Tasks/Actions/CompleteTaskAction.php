<?php

namespace App\Domains\Tasks\Actions;

use App\Domains\Tasks\Enums\TaskStatus;
use App\Domains\Tasks\Models\Task;
use Illuminate\Support\Facades\DB;

/**
 * Único caminho para concluir uma tarefa (PATCH /complete, PUT com status=completed, assistente):
 * grava completed_at (relatórios e histórico da rotina dependem dele), conclui as subtarefas abertas
 * e gera a próxima ocorrência da rotina.
 */
final class CompleteTaskAction
{
    public function __construct(
        private readonly GenerateNextOccurrenceAction $generateNext,
    ) {}

    public function execute(Task $task): Task
    {
        DB::transaction(function () use ($task) {
            // Trava a linha: dois toques seguidos não geram duas próximas ocorrências.
            $current = Task::whereKey($task->getKey())->lockForUpdate()->first();
            $completedAt = $current?->status === TaskStatus::Completed && $current->completed_at !== null
                ? $current->completed_at // concluir de novo não muda a data da conclusão
                : now();

            $task->update([
                'status' => TaskStatus::Completed,
                'completed_at' => $completedAt,
            ]);

            $task->subtasks()
                ->where('is_completed', false)
                ->update(['is_completed' => true, 'completed_at' => now()]);

            $task->loadMissing(['labels', 'tags']);

            $this->generateNext->execute($task);
        });

        return $task->load(['labels', 'subtasks', 'tags', 'taskList']);
    }
}
