<?php

namespace App\Domains\Tasks\Models;

use App\Domains\Finance\Services\UserClock;
use App\Domains\Tasks\Enums\RecurrenceType;
use App\Domains\Tasks\Enums\TaskPriority;
use App\Domains\Tasks\Enums\TaskStatus;
use App\Models\User;
use Database\Factories\TaskFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Task extends Model
{
    use HasFactory, HasUuids, SoftDeletes;

    protected $fillable = [
        'user_id',
        'parent_task_id',
        'task_list_id',
        'title',
        'description',
        'priority',
        'status',
        'due_date',
        'has_due_time',
        'completed_at',
        'recurrence_type',
        'recurrence_config',
        'next_occurrence_date',
        'position',
        'is_archived',
        'estimated_minutes',
    ];

    protected $casts = [
        'priority' => TaskPriority::class,
        'status' => TaskStatus::class,
        'recurrence_type' => RecurrenceType::class,
        'recurrence_config' => 'array',
        'due_date' => 'datetime',
        'has_due_time' => 'boolean',
        'completed_at' => 'datetime',
        'next_occurrence_date' => 'datetime',
        'is_archived' => 'boolean',
        'position' => 'integer',
        'estimated_minutes' => 'integer',
    ];

    protected static function newFactory(): TaskFactory
    {
        return TaskFactory::new();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(Task::class, 'parent_task_id');
    }

    public function occurrences(): HasMany
    {
        return $this->hasMany(Task::class, 'parent_task_id');
    }

    public function taskList(): BelongsTo
    {
        return $this->belongsTo(TaskList::class, 'task_list_id');
    }

    public function subtasks(): HasMany
    {
        return $this->hasMany(Subtask::class)->orderBy('position');
    }

    public function labels(): BelongsToMany
    {
        return $this->belongsToMany(TaskLabel::class, 'task_label_task', 'task_id', 'task_label_id');
    }

    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(TaskTag::class, 'task_tag_task', 'task_id', 'tag_id');
    }

    public function scopeForUser(Builder $query, string $userId): Builder
    {
        return $query->where('user_id', $userId);
    }

    /** Todas as ocorrências da mesma rotina (a primeira e as geradas a partir dela). */
    public function scopeInSeriesOf(Builder $query, Task $task): Builder
    {
        $rootId = $task->parent_task_id ?? $task->id;

        return $query->where('user_id', $task->user_id)
            ->where(fn (Builder $q) => $q->where('id', $rootId)->orWhere('parent_task_id', $rootId));
    }

    public function scopePending(Builder $query): Builder
    {
        return $query->whereIn('status', [TaskStatus::Pending->value, TaskStatus::InProgress->value]);
    }

    public function scopeNotArchived(Builder $query): Builder
    {
        return $query->where('is_archived', false);
    }

    /**
     * @param  string|null  $today  Y-m-d no fuso do usuário (UserClock::today). Sem ele, usa o fuso
     *                              padrão do app (Brasília), nunca o UTC do servidor.
     */
    public function scopeDueToday(Builder $query, ?string $today = null): Builder
    {
        return $query->whereDate('due_date', $today ?? UserClock::today(null));
    }

    /**
     * Atrasada = o DIA passou e a tarefa segue aberta (pendente ou em andamento). Tarefa de hoje
     * (com ou sem horário) ainda é "de hoje": só vira atrasada amanhã. Consistente com a UI.
     *
     * @param  string|null  $today  Y-m-d no fuso do usuário (UserClock::today).
     */
    public function scopeOverdue(Builder $query, ?string $today = null): Builder
    {
        return $query->whereIn('status', [TaskStatus::Pending->value, TaskStatus::InProgress->value])
            ->whereDate('due_date', '<', $today ?? UserClock::today(null));
    }
}
