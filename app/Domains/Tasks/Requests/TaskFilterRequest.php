<?php

namespace App\Domains\Tasks\Requests;

use App\Domains\Tasks\Enums\TaskPriority;
use App\Domains\Tasks\Enums\TaskStatus;
use App\Http\Requests\BaseFormRequest;
use Illuminate\Validation\Rules\Enum;

class TaskFilterRequest extends BaseFormRequest
{
    public function rules(): array
    {
        return [
            'status' => ['nullable', new Enum(TaskStatus::class)],
            // Só em aberto (pendente + em andamento)
            'open' => ['nullable', 'boolean'],
            'priority' => ['nullable', new Enum(TaskPriority::class)],
            'label_id' => ['nullable', 'uuid'],
            'list_id' => ['nullable', 'uuid'],
            'tag_id' => ['nullable', 'uuid'],
            'period' => ['nullable', 'in:today,upcoming,overdue,no_date'],
            'search' => ['nullable', 'string', 'max:255'],
            'due_date' => ['nullable', 'date'],
            'archived' => ['nullable', 'boolean'],
            'sort_by' => ['nullable', 'in:position,due_date,created_at,priority,title,completed_at'],
            'sort_direction' => ['nullable', 'in:asc,desc'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:500'],
        ];
    }
}
