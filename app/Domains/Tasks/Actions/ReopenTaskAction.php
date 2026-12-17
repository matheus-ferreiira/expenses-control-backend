<?php

namespace App\Domains\Tasks\Actions;

use App\Domains\Tasks\Enums\TaskStatus;
use App\Domains\Tasks\Models\Task;
use Illuminate\Support\Facades\DB;

/**
 * Reabre uma tarefa concluída: limpa completed_at para ela sair dos relatórios de concluídas.
 * As subtarefas ficam como estão (o que já foi feito continua feito), menos as de `$subtaskIds`:
 * o "Desfazer" manda as que a conclusão tinha acabado de fechar. A próxima ocorrência de
 * uma rotina, se já foi gerada, também fica: o roll diário a criaria de qualquer jeito.
 */
final class ReopenTaskAction
{
    /** @param  string[]  $subtaskIds */
    public function execute(Task $task, TaskStatus $status = TaskStatus::Pending, array $subtaskIds = []): Task
    {
        DB::transaction(function () use ($task, $status, $subtaskIds) {
            $task->update([
                'status' => $status === TaskStatus::Completed ? TaskStatus::Pending : $status,
                'completed_at' => null,
            ]);

            if ($subtaskIds !== []) {
                $task->subtasks()->whereKey($subtaskIds)->update(['is_completed' => false, 'completed_at' => null]);
            }
        });

        return $task->load(['labels', 'subtasks', 'tags', 'taskList']);
    }
}
