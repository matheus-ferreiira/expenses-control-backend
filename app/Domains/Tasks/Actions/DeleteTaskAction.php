<?php

namespace App\Domains\Tasks\Actions;

use App\Domains\Tasks\Enums\RecurrenceType;
use App\Domains\Tasks\Enums\TaskStatus;
use App\Domains\Tasks\Models\Task;
use Illuminate\Support\Facades\DB;

/**
 * Excluir uma ocorrência de rotina é pular aquele dia: a próxima nasce normalmente.
 * Para acabar com a rotina, `$series = true` desliga a repetição e tira tudo o que está em aberto;
 * o que já foi concluído fica no histórico.
 */
final class DeleteTaskAction
{
    public function execute(Task $task, bool $series = false): void
    {
        if (! $series) {
            $task->delete();

            return;
        }

        DB::transaction(function () use ($task) {
            // Desliga na série inteira, inclusive nas excluídas: o roll diário parte da última ocorrência,
            // e uma que ainda "repete" traria a rotina de volta no dia seguinte.
            Task::withTrashed()->inSeriesOf($task)->update([
                'recurrence_type' => RecurrenceType::None->value,
                'recurrence_config' => null,
            ]);

            Task::inSeriesOf($task)
                ->where('status', '!=', TaskStatus::Completed->value)
                ->delete();
        });
    }
}
