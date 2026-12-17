<?php

namespace App\Domains\Habits\Requests;

use App\Http\Requests\BaseFormRequest;

class UnlogHabitRequest extends BaseFormRequest
{
    /** Date rules (not in the future, not before start_date) live in HabitService::unlog(). */
    public function rules(): array
    {
        return [
            'date' => ['required', 'date_format:Y-m-d'],
        ];
    }
}
