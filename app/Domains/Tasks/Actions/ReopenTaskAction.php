<?php

namespace App\Domains\Tasks\Actions;

use App\Domains\Tasks\Enums\TaskStatus;
use App\Domains\Tasks\Models\Task;

/**
 * Reabre uma tarefa concluída: limpa completed_at para ela sair dos relatórios de concluídas.
 * As subtarefas ficam como estão (o que já foi feito continua feito). A próxima ocorrência de
 * uma rotina, se já foi gerada, também fica: o roll diário a criaria de qualquer jeito.
 */
final class ReopenTaskAction
{
    public function execute(Task $task, TaskStatus $status = TaskStatus::Pending): Task
    {
        $task->update([
            'status' => $status === TaskStatus::Completed ? TaskStatus::Pending : $status,
            'completed_at' => null,
        ]);

        return $task->load(['labels', 'subtasks', 'tags', 'taskList']);
    }
}
