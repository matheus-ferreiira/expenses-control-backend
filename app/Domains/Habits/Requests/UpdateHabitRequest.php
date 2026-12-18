<?php

namespace App\Domains\Habits\Requests;

use App\Domains\Habits\Enums\FrequencyType;
use App\Http\Requests\BaseFormRequest;
use Illuminate\Validation\Rules\Enum;

class UpdateHabitRequest extends BaseFormRequest
{
    use ValidatesHabitSchedule;

    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'category' => ['sometimes', 'nullable', 'string', 'max:50'],
            'description' => ['nullable', 'string'],
            'frequency_type' => ['nullable', new Enum(FrequencyType::class)],
            'target_frequency' => ['nullable', 'integer', 'min:1', 'max:365'],
            'target_days' => ['sometimes', 'nullable', 'array', 'max:7'],
            'target_days.*' => ['integer', 'between:0,6', 'distinct'],
            'color' => ['nullable', 'string', 'max:20'],
            'icon' => ['nullable', 'string', 'max:50'],
            'start_date' => ['sometimes', 'required', 'date_format:Y-m-d'],
        ];
    }
}
