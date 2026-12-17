<?php

namespace App\Domains\Tasks\Requests;

use App\Domains\Tasks\Enums\RecurrenceType;
use App\Domains\Tasks\Enums\TaskPriority;
use App\Domains\Tasks\Enums\TaskStatus;
use App\Http\Requests\BaseFormRequest;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;

class StoreTaskRequest extends BaseFormRequest
{
    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:500'],
            'description' => ['nullable', 'string'],
            'priority' => ['nullable', new Enum(TaskPriority::class)],
            'status' => ['nullable', new Enum(TaskStatus::class)],
            'due_date' => ['nullable', 'date'],
            'due_time' => ['nullable', 'date_format:H:i'],
            'recurrence_type' => ['nullable', new Enum(RecurrenceType::class)],
            'recurrence_config' => ['nullable', 'array'],
            'position' => ['nullable', 'integer', 'min:1'],
            'label_ids' => ['nullable', 'array'],
            'label_ids.*' => ['uuid', Rule::exists('task_labels', 'id')->where('user_id', $this->user()->id)],
            'tag_ids' => ['nullable', 'array'],
            'tag_ids.*' => ['uuid', Rule::exists('task_tags', 'id')->where('user_id', $this->user()->id)],
            'task_list_id' => ['nullable', 'uuid', Rule::exists('task_lists', 'id')->where('user_id', $this->user()->id)->whereNull('deleted_at')],
            'estimated_minutes' => ['nullable', 'integer', 'min:1'],
        ];
    }

    /** Horário e repetição precisam de uma data: sem ela o horário era ignorado e a rotina não rodava. */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            if ($validator->errors()->isNotEmpty() || $this->filled('due_date')) {
                return;
            }

            if ($this->filled('due_time')) {
                $validator->errors()->add('due_time', 'Escolha uma data para usar horário.');
            }

            $type = $this->input('recurrence_type');
            if ($type !== null && $type !== RecurrenceType::None->value) {
                $validator->errors()->add('due_date', 'Tarefa que se repete precisa de uma data.');
            }
        });
    }
}
