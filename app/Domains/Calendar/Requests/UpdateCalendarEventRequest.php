<?php

namespace App\Domains\Calendar\Requests;

use App\Domains\Calendar\Rules\ValidRecurrenceRule;
use App\Http\Requests\BaseFormRequest;

class UpdateCalendarEventRequest extends BaseFormRequest
{
    public function rules(): array
    {
        return [
            'title' => ['sometimes', 'required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'location' => ['nullable', 'string', 'max:255'],
            'start_date' => ['sometimes', 'required', 'date'],
            'end_date' => ['sometimes', 'required', 'date', 'after_or_equal:start_date'],
            'is_all_day' => ['nullable', 'boolean'],
            'color' => ['nullable', 'string', 'max:20'],
            'recurrence_rule' => ['nullable', 'string', 'max:500', new ValidRecurrenceRule],
            // Repeating events: "series" (default) changes every repetition; "occurrence" changes only
            // the repetition that starts on occurrence_date (local Y-m-d), which becomes its own event.
            'scope' => ['sometimes', 'in:series,occurrence'],
            'occurrence_date' => ['required_if:scope,occurrence', 'nullable', 'date_format:Y-m-d'],
        ];
    }

    /** Event fields only, without scope/occurrence_date. */
    public function fields(): array
    {
        return collect($this->validated())->except(['scope', 'occurrence_date'])->all();
    }
}
