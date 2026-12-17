<?php

namespace App\Domains\Tasks\Services;

use App\Domains\Finance\Services\UserClock;
use App\Domains\Tasks\Actions\ArchiveTaskAction;
use App\Domains\Tasks\Actions\CompleteTaskAction;
use App\Domains\Tasks\Actions\CreateTaskAction;
use App\Domains\Tasks\Actions\CreateTaskListAction;
use App\Domains\Tasks\Actions\CreateTaskTagAction;
use App\Domains\Tasks\Actions\DeleteTaskAction;
use App\Domains\Tasks\Actions\ReopenTaskAction;
use App\Domains\Tasks\Actions\ReorderTasksAction;
use App\Domains\Tasks\Actions\RollRecurringTaskOccurrencesAction;
use App\Domains\Tasks\Actions\UpdateTaskAction;
use App\Domains\Tasks\Actions\UpdateTaskListAction;
use App\Domains\Tasks\Actions\UpdateTaskTagAction;
use App\Domains\Tasks\DTOs\TaskDTO;
use App\Domains\Tasks\DTOs\TaskListDTO;
use App\Domains\Tasks\DTOs\TaskTagDTO;
use App\Domains\Tasks\Enums\TaskStatus;
use App\Domains\Tasks\Models\Task;
use App\Domains\Tasks\Models\TaskLabel;
use App\Domains\Tasks\Models\TaskList;
use App\Domains\Tasks\Models\TaskTag;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

final class TaskService
{
    public function __construct(
        private readonly CreateTaskAction $createTask,
        private readonly UpdateTaskAction $updateTask,
        private readonly CompleteTaskAction $completeTask,
        private readonly ArchiveTaskAction $archiveTask,
        private readonly ReorderTasksAction $reorderTasks,
        private readonly CreateTaskListAction $createTaskList,
        private readonly UpdateTaskListAction $updateTaskList,
        private readonly CreateTaskTagAction $createTaskTag,
        private readonly UpdateTaskTagAction $updateTaskTag,
        private readonly RollRecurringTaskOccurrencesAction $rollRecurrences,
        private readonly ReopenTaskAction $reopenTask,
        private readonly DeleteTaskAction $deleteTask,
    ) {}

    public function list(User $user, array $filters = []): LengthAwarePaginator
    {
        $this->keepRecurrencesRolling($user);

        $showArchived = isset($filters['archived']) && $filters['archived'];

        $query = Task::forUser($user->id)
            ->with(['labels', 'subtasks', 'tags', 'taskList']);

        if ($showArchived) {
            $query->where('is_archived', true);
        } else {
            $query->notArchived();
        }

        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        // Em aberto = pendente ou em andamento (o que a tela precisa carregar inteiro)
        if (! empty($filters['open'])) {
            $query->pending();
        }

        if (! empty($filters['priority'])) {
            $query->where('priority', $filters['priority']);
        }

        if (! empty($filters['label_id'])) {
            $query->whereHas('labels', fn ($q) => $q->where('task_labels.id', $filters['label_id']));
        }

        if (! empty($filters['list_id'])) {
            $query->where('task_list_id', $filters['list_id']);
        }

        if (! empty($filters['tag_id'])) {
            $query->whereHas('tags', fn ($q) => $q->where('task_tags.id', $filters['tag_id']));
        }

        if (! empty($filters['period'])) {
            // Dia do usuário (Brasília), não o do servidor em UTC
            $today = UserClock::today($user);
            match ($filters['period']) {
                'today' => $query->whereDate('due_date', $today),
                'upcoming' => $query->whereDate('due_date', '>', $today),
                'overdue' => $query->overdue($today),
                'no_date' => $query->whereNull('due_date'),
                default => null,
            };
        }

        if (! empty($filters['search'])) {
            $query->where('title', 'like', "%{$filters['search']}%");
        }

        if (! empty($filters['due_date'])) {
            $query->whereDate('due_date', $filters['due_date']);
        }

        $allowedSorts = ['position', 'created_at', 'due_date', 'priority', 'title', 'status', 'completed_at'];
        $sortBy = in_array($filters['sort_by'] ?? null, $allowedSorts, true)
            ? $filters['sort_by']
            : 'position';
        $sortDir = strtolower($filters['sort_direction'] ?? 'asc') === 'desc' ? 'desc' : 'asc';
        // Desempate fixo: ocorrências da mesma rotina repetem a posição, e sem ele uma tarefa
        // podia aparecer em duas páginas e outra em nenhuma.
        $query->orderBy($sortBy, $sortDir)->orderBy('id');

        return $query->paginate($filters['per_page'] ?? 15);
    }

    /**
     * Garante as ocorrências recorrentes de hoje no primeiro acesso do dia
     * (fallback do scheduler — Cache::add é atômico, roda 1x por usuário/dia).
     */
    private function keepRecurrencesRolling(User $user): void
    {
        $key = "tasks:recurrences-rolled:{$user->id}:".UserClock::today($user);

        if (Cache::add($key, true, now()->addDay())) {
            $this->rollRecurrences->executeForUser($user->id);
        }
    }

    public function create(User $user, TaskDTO $dto): Task
    {
        return $this->createTask->execute($user, $dto);
    }

    public function update(Task $task, TaskDTO $dto): Task
    {
        return $this->updateTask->execute($task, $dto);
    }

    public function complete(Task $task): Task
    {
        return $this->completeTask->execute($task);
    }

    /** @param  string[]  $subtaskIds  subtarefas que reabrem junto ("Desfazer") */
    public function reopen(Task $task, array $subtaskIds = []): Task
    {
        return $this->reopenTask->execute($task, subtaskIds: $subtaskIds);
    }

    public function archive(Task $task, bool $archive = true): Task
    {
        return $this->archiveTask->execute($task, $archive);
    }

    /** `$series`: acaba com a rotina inteira, não só com esta ocorrência. */
    public function delete(Task $task, bool $series = false): void
    {
        $this->deleteTask->execute($task, $series);
    }

    /**
     * Como a rotina vem sendo feita. Conta as concluídas e os dias que passaram sem fazer; a de hoje em
     * aberto e a próxima ainda não contam (senão a sequência ficava sempre em zero) e as excluídas são
     * dias pulados de propósito.
     */
    public function recurrenceHistory(Task $task): array
    {
        $today = UserClock::today($task->user_id);

        $occurrences = Task::inSeriesOf($task)
            ->whereNotNull('due_date')
            ->orderBy('due_date')
            ->get()
            ->filter(fn (Task $t) => $t->status === TaskStatus::Completed || $t->due_date->toDateString() < $today);

        $completed = $occurrences->where('status', TaskStatus::Completed);
        $total = $occurrences->count();

        return [
            'total_count' => $total,
            'completed_count' => $completed->count(),
            'completion_rate' => $total > 0 ? (int) round(($completed->count() / $total) * 100) : 0,
            'current_streak' => $occurrences->reverse()
                ->takeWhile(fn (Task $t) => $t->status === TaskStatus::Completed)
                ->count(),
            'recent_completions' => $completed->sortByDesc('completed_at')->take(10)->map(fn (Task $t) => [
                'id' => $t->id,
                'completed_at' => $t->completed_at?->toISOString(),
                'due_date' => $t->due_date?->toDateString(),
            ])->values(),
        ];
    }

    public function reorder(User $user, array $orderedIds): void
    {
        $this->reorderTasks->execute($user, $orderedIds);
    }

    public function listLabels(User $user): Collection
    {
        return TaskLabel::forUser($user->id)->get();
    }

    public function createLabel(User $user, array $data): TaskLabel
    {
        return TaskLabel::create([...$data, 'user_id' => $user->id]);
    }

    public function updateLabel(TaskLabel $label, array $data): TaskLabel
    {
        $label->update($data);

        return $label;
    }

    public function deleteLabel(TaskLabel $label): void
    {
        $label->delete();
    }

    public function listAllLists(User $user): Collection
    {
        return TaskList::forUser($user->id)->withCount('tasks')->orderBy('position')->get();
    }

    public function createList(User $user, TaskListDTO $dto): TaskList
    {
        return $this->createTaskList->execute($user, $dto);
    }

    public function updateList(TaskList $list, TaskListDTO $dto): TaskList
    {
        return $this->updateTaskList->execute($list, $dto);
    }

    /** As tarefas continuam, sem lista (a lista some por soft delete, então a FK não limpa sozinha). */
    public function deleteList(TaskList $list): void
    {
        DB::transaction(function () use ($list) {
            Task::withTrashed()->where('task_list_id', $list->id)->update(['task_list_id' => null]);
            $list->delete();
        });
    }

    public function listAllTags(User $user): Collection
    {
        return TaskTag::forUser($user->id)->orderBy('name')->get();
    }

    public function createTag(User $user, TaskTagDTO $dto): TaskTag
    {
        return $this->createTaskTag->execute($user, $dto);
    }

    public function updateTag(TaskTag $tag, TaskTagDTO $dto): TaskTag
    {
        return $this->updateTaskTag->execute($tag, $dto);
    }

    public function deleteTag(TaskTag $tag): void
    {
        $tag->delete();
    }
}
