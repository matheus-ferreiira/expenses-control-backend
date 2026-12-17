<?php

namespace App\Domains\Tasks\Requests;

use App\Domains\Tasks\Enums\RecurrenceType;
use App\Domains\Tasks\Enums\TaskPriority;
use App\Domains\Tasks\Enums\TaskStatus;
use App\Domains\Tasks\Models\Task;
use App\Http\Requests\BaseFormRequest;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;

/**
 * Atualização parcial. `null` explícito limpa: description, due_date (com o horário),
 * due_time, task_list_id, estimated_minutes, recurrence_config.
 */
class UpdateTaskRequest extends BaseFormRequest
{
    public function rules(): array
    {
        return [
            'title' => ['sometimes', 'required', 'string', 'max:500'],
            'description' => ['nullable', 'string'],
            'priority' => ['nullable', new Enum(TaskPriority::class)],
            'status' => ['nullable', new Enum(TaskStatus::class)],
            'due_date' => ['nullable', 'date'],
            'due_time' => ['sometimes', 'nullable', 'date_format:H:i'],
            'recurrence_type' => ['nullable', new Enum(RecurrenceType::class)],
            'recurrence_config' => ['nullable', 'array'],
            'label_ids' => ['nullable', 'array'],
            'label_ids.*' => ['uuid', Rule::exists('task_labels', 'id')->where('user_id', $this->user()->id)],
            'tag_ids' => ['nullable', 'array'],
            'tag_ids.*' => ['uuid', Rule::exists('task_tags', 'id')->where('user_id', $this->user()->id)],
            'task_list_id' => ['sometimes', 'nullable', 'uuid', Rule::exists('task_lists', 'id')->where('user_id', $this->user()->id)->whereNull('deleted_at')],
            'estimated_minutes' => ['nullable', 'integer', 'min:1'],
        ];
    }

    /** Horário e repetição precisam de uma data (a que vem no corpo ou a que a tarefa já tem). */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            $task = $this->route('task');
            if (! $task instanceof Task || $validator->errors()->isNotEmpty()) {
                return;
            }

            $date = $this->has('due_date') ? $this->input('due_date') : $task->due_date?->toDateString();

            if ($this->filled('due_time') && empty($date)) {
                $validator->errors()->add('due_time', 'Escolha uma data para usar horário.');
            }

            if (! $this->has('recurrence_type') && ! $this->has('due_date')) {
                return; // nada que mexa na regra "repete precisa de data"
            }

            $type = $this->input('recurrence_type') ?? $task->recurrence_type?->value;
            if ($type !== null && $type !== RecurrenceType::None->value && empty($date)) {
                $validator->errors()->add('due_date', 'Tarefa que se repete precisa de uma data.');
            }
        });
    }
}
