<?php

namespace App\Domains\Calendar\Requests;

use App\Http\Requests\BaseFormRequest;

class DeleteCalendarEventRequest extends BaseFormRequest
{
    public function rules(): array
    {
        return [
            // "series" (default) deletes the event and every repetition; "occurrence" removes only
            // the repetition that starts on occurrence_date (local Y-m-d).
            'scope' => ['sometimes', 'in:series,occurrence'],
            'occurrence_date' => ['required_if:scope,occurrence', 'nullable', 'date_format:Y-m-d'],
        ];
    }
}
