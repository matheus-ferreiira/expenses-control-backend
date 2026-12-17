<?php

namespace App\Domains\Calendar\Resources;

use App\Domains\Calendar\DTOs\CalendarOccurrence;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One occurrence in a listing. Same fields as CalendarEventResource, but `id` is unique per
 * occurrence; edit/delete go to `event_id` (with scope + occurrence_date for a repetition).
 *
 * @property CalendarOccurrence $resource
 */
class CalendarOccurrenceResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $occurrence = $this->resource;
        $event = $occurrence->event;

        return [
            'id' => $occurrence->id,
            'event_id' => $occurrence->eventId,
            'series_id' => $occurrence->seriesId,
            'is_recurring' => $occurrence->isRecurring,
            'occurrence_date' => $occurrence->occurrenceDate,
            'user_id' => $event->user_id,
            'title' => $event->title,
            'description' => $event->description,
            'location' => $event->location,
            'start_date' => $occurrence->start->toISOString(),
            'end_date' => $occurrence->end->toISOString(),
            'start_day' => $occurrence->startDay,
            'end_day' => $occurrence->endDay,
            'is_all_day' => $occurrence->isAllDay,
            'color' => $event->color,
            'source' => $event->source?->value,
            'external_id' => $event->external_id,
            'recurrence_rule' => $event->recurrence_rule,
            'created_at' => $event->created_at?->toISOString(),
            'updated_at' => $event->updated_at?->toISOString(),
        ];
    }
}
