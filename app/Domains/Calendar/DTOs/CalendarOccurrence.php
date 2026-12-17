<?php

namespace App\Domains\Calendar\DTOs;

use App\Domains\Calendar\Models\CalendarEvent;
use Carbon\CarbonImmutable;

/**
 * One time an event happens. A single event has one occurrence; a recurring series has one per
 * repetition. `start`/`end` are UTC instants; `startDay`/`endDay` are the user's local dates
 * (Y-m-d) the occurrence covers, so screens never bucket by day in UTC.
 * All-day occurrences start at local 00:00 of `startDay` and end at local 23:59:59 of `endDay`.
 */
final readonly class CalendarOccurrence
{
    public function __construct(
        /** Stable key: the event id, or "{series id}:{occurrence date}" for a repetition. */
        public string $id,
        /** Row to edit or delete (the series itself for a repetition). */
        public string $eventId,
        /** Same as eventId when the event repeats, null otherwise. */
        public ?string $seriesId,
        public bool $isRecurring,
        /** Local date (Y-m-d) the occurrence starts on; names a repetition inside its series. */
        public string $occurrenceDate,
        public CarbonImmutable $start,
        public CarbonImmutable $end,
        public string $startDay,
        public string $endDay,
        public bool $isAllDay,
        public string $title,
        public CalendarEvent $event,
    ) {}
}
