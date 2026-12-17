<?php

namespace App\Domains\Tasks\Actions;

use App\Domains\Tasks\DTOs\TaskDTO;
use App\Domains\Tasks\Enums\RecurrenceType;
use App\Domains\Tasks\Enums\TaskStatus;
use App\Domains\Tasks\Models\Task;
use Carbon\Carbon;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Atualização parcial: só muda o que veio no corpo. `null` explícito limpa o campo
 * (descrição, data, horário, lista, estimativa, regra de repetição).
 * Mudar o status para concluída passa pelo CompleteTaskAction e sair de concluída pelo
 * ReopenTaskAction, para completed_at, subtarefas e rotina ficarem certos em qualquer caminho.
 */
final class UpdateTaskAction
{
    public function __construct(
        private readonly CompleteTaskAction $completeTask,
        private readonly ReopenTaskAction $reopenTask,
    ) {}

    public function execute(Task $task, TaskDTO $dto): Task
    {
        $has = fn (string $key): bool => in_array($key, $dto->provided, true);

        DB::transaction(function () use ($task, $dto, $has) {
            $recurrenceType = $dto->recurrenceType ?? $task->recurrence_type;
            $recurrenceConfig = $has('recurrence_config') ? $dto->recurrenceConfig : $task->recurrence_config;

            $task->update([
                'title' => $dto->title ?? $task->title,
                'priority' => $dto->priority ?? $task->priority,
                'recurrence_type' => $recurrenceType,
                // Parar de repetir apaga a regra antiga (dias da semana, intervalo).
                'recurrence_config' => $recurrenceType === RecurrenceType::None ? null : $recurrenceConfig,
                'description' => $has('description') ? $dto->description : $task->description,
                'task_list_id' => $has('task_list_id') ? $dto->taskListId : $task->task_list_id,
                'estimated_minutes' => $has('estimated_minutes') ? $dto->estimatedMinutes : $task->estimated_minutes,
                ...$this->dueAttributes($task, $dto, $has),
            ]);

            if ($has('recurrence_type') || $has('recurrence_config')) {
                $this->applyRuleToSeries($task);
            }

            if ($dto->labelIds !== null) {
                $task->labels()->sync($dto->labelIds);
            }

            if ($dto->tagIds !== null) {
                $task->tags()->sync($dto->tagIds);
            }

            $this->applyStatus($task, $dto->status);
        });

        return $task->load(['labels', 'subtasks', 'tags', 'taskList']);
    }

    /**
     * Data e horário moram na mesma coluna. Mudar só a data mantém o horário; mudar só o horário
     * mantém a data; data null limpa os dois.
     */
    private function dueAttributes(Task $task, TaskDTO $dto, Closure $has): array
    {
        $dateGiven = $has('due_date');
        $timeGiven = $has('due_time');

        if (! $dateGiven && ! $timeGiven) {
            return [];
        }

        $date = $dateGiven
            ? ($dto->dueDate !== null ? Carbon::parse($dto->dueDate)->toDateString() : null)
            : $task->due_date?->toDateString();

        if ($date === null) {
            return ['due_date' => null, 'has_due_time' => false];
        }

        $time = $timeGiven
            ? $dto->dueTime
            : ($task->has_due_time ? $task->due_date?->format('H:i') : null);

        return [
            'due_date' => Carbon::parse($date.($time !== null ? ' '.$time : '')),
            'has_due_time' => $time !== null,
        ];
    }

    /**
     * A regra é da rotina, não de um dia: muda em todas as ocorrências. Sem isso, parar de repetir numa
     * atrasada não parava nada, porque a de hoje continuava gerando as próximas.
     */
    private function applyRuleToSeries(Task $task): void
    {
        Task::withTrashed()
            ->inSeriesOf($task)
            ->whereKeyNot($task->getKey())
            ->update([
                'recurrence_type' => $task->recurrence_type?->value ?? RecurrenceType::None->value,
                'recurrence_config' => $task->recurrence_config !== null ? json_encode($task->recurrence_config) : null,
            ]);
    }

    private function applyStatus(Task $task, ?TaskStatus $status): void
    {
        if ($status === null) {
            return;
        }

        $wasCompleted = $task->status === TaskStatus::Completed;

        if ($status === TaskStatus::Completed) {
            if (! $wasCompleted || $task->completed_at === null) {
                $this->completeTask->execute($task);
            }

            return;
        }

        if ($wasCompleted || $task->completed_at !== null) {
            $this->reopenTask->execute($task, $status);

            return;
        }

        $task->update(['status' => $status]);
    }
}
