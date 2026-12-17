<?php

namespace App\Domains\Habits\Requests;

use App\Http\Requests\BaseFormRequest;

class LogHabitRequest extends BaseFormRequest
{
    /** "Not in the future" and "not before start_date" depend on the user's timezone: HabitService::log(). */
    public function rules(): array
    {
        return [
            'completed_date' => ['required', 'date_format:Y-m-d'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
