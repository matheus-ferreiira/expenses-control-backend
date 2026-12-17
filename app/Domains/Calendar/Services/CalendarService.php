<?php

namespace App\Domains\Calendar\Services;

use App\Domains\Calendar\Actions\CreateEventAction;
use App\Domains\Calendar\DTOs\CalendarEventDTO;
use App\Domains\Calendar\DTOs\CalendarOccurrence;
use App\Domains\Calendar\DTOs\RecurrenceRule;
use App\Domains\Calendar\Models\CalendarEvent;
use App\Domains\Finance\Services\UserClock;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class CalendarService
{
    public function __construct(
        private readonly CreateEventAction $createEvent,
    ) {}

    /** @return Collection<int, CalendarOccurrence> */
    public function occurrencesInRange(User $user, CarbonInterface $from, CarbonInterface $to): Collection
    {
        return CalendarOccurrences::between($user, $from, $to);
    }

    /** @return Collection<int, CalendarOccurrence> occurrences from now until `$days` ahead */
    public function upcomingOccurrences(User $user, int $days = 7): Collection
    {
        $now = CarbonImmutable::now();

        return CalendarOccurrences::between($user, $now, $now->addDays($days));
    }

    public function create(User $user, CalendarEventDTO $dto): CalendarEvent
    {
        $timezone = UserClock::timezone($user);

        return $this->createEvent->execute($user, $this->alignToRule($this->normalizeDates($dto, $timezone), $timezone));
    }

    public function update(CalendarEvent $event, CalendarEventDTO $dto): CalendarEvent
    {
        $timezone = UserClock::timezone($event->user_id);
        $dto = $this->alignToRule($this->normalizeDates($dto, $timezone), $timezone);
        $attributes = $this->attributes($dto);
        // Days removed from a series mean nothing once it stops repeating (or comes back with a new rule).
        if ($dto->recurrenceRule === null && isset($event->metadata['excluded_dates'])) {
            $attributes['metadata'] = collect($event->metadata)->except('excluded_dates')->all() ?: null;
        }
        $event->update($attributes);

        return $event;
    }

    /**
     * "Toda a série" edited from one occurrence: the date/time change made on that occurrence moves
     * the whole series by the same amount, so earlier repetitions are kept. When the repetition is
     * turned off, the event simply takes the dates sent (the day the user was looking at).
     */
    public function updateSeries(CalendarEvent $event, CalendarEventDTO $dto, ?string $occurrenceDate = null): CalendarEvent
    {
        if ($occurrenceDate === null || $dto->recurrenceRule === null || ! CalendarOccurrences::isRecurring($event)) {
            return $this->update($event, $dto);
        }

        $timezone = UserClock::timezone($event->user_id);
        $occurrence = $this->visibleOccurrence($event, $occurrenceDate, $timezone);
        $dto = $this->normalizeDates($dto, $timezone);
        $newStart = CarbonImmutable::parse($dto->startDate, 'UTC');
        $newEnd = CarbonImmutable::parse($dto->endDate, 'UTC');
        $newDay = $dto->isAllDay ? $newStart->toDateString() : $newStart->setTimezone($timezone)->toDateString();
        $shift = $this->daysBetween($occurrence->occurrenceDate, $newDay);
        $seriesDay = CarbonImmutable::parse(CalendarOccurrences::startDay($event, $timezone), 'UTC')->addDays($shift);

        if ($dto->isAllDay) {
            $span = max(0, $this->daysBetween($newDay, $newEnd->toDateString()));
            $dto = $dto->withDates($seriesDay->format('Y-m-d 00:00:00'), $seriesDay->addDays($span)->format('Y-m-d 00:00:00'));
        } else {
            $start = CarbonImmutable::parse($seriesDay->toDateString().' '.$newStart->setTimezone($timezone)->format('H:i:s'), $timezone)->utc();
            $end = $start->addSeconds(max(0, $newEnd->getTimestamp() - $newStart->getTimestamp()));
            $dto = $dto->withDates($start->format('Y-m-d H:i:s'), $end->format('Y-m-d H:i:s'));
        }

        $attributes = $this->attributes($this->alignToRule($dto, $timezone));
        $excluded = CalendarOccurrences::excludedDates($event);
        if ($shift !== 0 && $excluded !== []) {
            $attributes['metadata'] = array_merge($event->metadata ?? [], [
                'excluded_dates' => array_map(fn (string $d) => CarbonImmutable::parse($d, 'UTC')->addDays($shift)->toDateString(), $excluded),
            ]);
        }
        $event->update($attributes);

        return $event;
    }

    /**
     * "Só este": the occurrence becomes a single event with the changes applied, and the series
     * stops showing that date.
     *
     * @param  array<string, mixed>  $changes  validated fields (title, start_date, ...)
     */
    public function detachOccurrence(CalendarEvent $series, string $occurrenceDate, array $changes): CalendarEvent
    {
        $timezone = UserClock::timezone($series->user_id);
        $occurrence = $this->visibleOccurrence($series, $occurrenceDate, $timezone);

        $dto = CalendarEventDTO::fromArray(array_merge([
            'title' => $series->title,
            'description' => $series->description,
            'location' => $series->location,
            'start_date' => $occurrence->isAllDay ? $occurrence->startDay : $occurrence->start->toIso8601String(),
            'end_date' => $occurrence->isAllDay ? $occurrence->endDay : $occurrence->end->toIso8601String(),
            'is_all_day' => $occurrence->isAllDay,
            'color' => $series->color,
            'source' => $series->source?->value,
        ], $changes, ['recurrence_rule' => null]));
        $dto = $this->normalizeDates($dto, $timezone);

        return DB::transaction(function () use ($series, $occurrenceDate, $dto) {
            $this->exclude($series, $occurrenceDate);

            return CalendarEvent::create([
                'user_id' => $series->user_id,
                ...$this->attributes($dto),
                'source' => $dto->source,
                'metadata' => ['detached_from' => ['series_id' => $series->id, 'occurrence_date' => $occurrenceDate]],
            ]);
        });
    }

    /** "Só este" on delete: the series skips that date. */
    public function deleteOccurrence(CalendarEvent $series, string $occurrenceDate): void
    {
        $this->visibleOccurrence($series, $occurrenceDate, UserClock::timezone($series->user_id));
        DB::transaction(fn () => $this->exclude($series, $occurrenceDate));
    }

    /** Deletes the event; for a series, also the occurrences that were edited apart from it. */
    public function delete(CalendarEvent $event): void
    {
        DB::transaction(function () use ($event) {
            CalendarEvent::forUser($event->user_id)
                ->where('metadata->detached_from->series_id', $event->id)
                ->delete();
            $event->delete();
        });
    }

    private function visibleOccurrence(CalendarEvent $event, string $date, string $timezone): CalendarOccurrence
    {
        if (! CalendarOccurrences::isRecurring($event)) {
            throw ValidationException::withMessages(['scope' => 'Este evento não se repete.']);
        }

        return CalendarOccurrences::occurrenceOn($event, $date, $timezone)
            ?? throw ValidationException::withMessages(['occurrence_date' => 'Esse dia não faz parte da repetição.']);
    }

    private function exclude(CalendarEvent $series, string $date): void
    {
        $locked = CalendarEvent::whereKey($series->id)->lockForUpdate()->firstOrFail();
        $dates = CalendarOccurrences::excludedDates($locked);
        $dates[] = $date;
        $dates = array_values(array_unique($dates));
        sort($dates);
        $locked->update(['metadata' => array_merge($locked->metadata ?? [], ['excluded_dates' => $dates])]);
        $series->setRawAttributes($locked->getAttributes(), true);
    }

    /**
     * Stores instants in UTC and all-day events as plain dates (UTC midnight of each local date),
     * whatever offset or format the client sent.
     */
    private function normalizeDates(CalendarEventDTO $dto, string $timezone): CalendarEventDTO
    {
        $start = CarbonImmutable::parse($dto->startDate, 'UTC');
        $end = CarbonImmutable::parse($dto->endDate, 'UTC');

        if ($dto->isAllDay) {
            $startDay = CalendarOccurrences::allDayDate($start, $timezone);
            $endDay = max($startDay, CalendarOccurrences::allDayDate($end, $timezone));

            return $dto->withDates($startDay.' 00:00:00', $endDay.' 00:00:00');
        }

        return $dto->withDates($start->utc()->format('Y-m-d H:i:s'), $end->utc()->format('Y-m-d H:i:s'));
    }

    /**
     * A weekly series on chosen weekdays starts on the first of them: "toda segunda e quarta" created
     * on a Tuesday starts on Wednesday, instead of showing that one extra Tuesday.
     * Expects dates already normalized (UTC instants, or plain dates for all-day events).
     */
    private function alignToRule(CalendarEventDTO $dto, string $timezone): CalendarEventDTO
    {
        $byDay = RecurrenceRule::tryParse($dto->recurrenceRule)?->byDay ?? [];
        if ($byDay === []) {
            return $dto;
        }
        $zone = $dto->isAllDay ? 'UTC' : $timezone;
        $start = CarbonImmutable::parse($dto->startDate, 'UTC')->setTimezone($zone);
        $end = CarbonImmutable::parse($dto->endDate, 'UTC')->setTimezone($zone);
        $days = 0;
        while (! in_array($start->addDays($days)->dayOfWeekIso, $byDay, true)) {
            $days++;
        }

        return $days === 0 ? $dto : $dto->withDates(
            $start->addDays($days)->utc()->format('Y-m-d H:i:s'),
            $end->addDays($days)->utc()->format('Y-m-d H:i:s'),
        );
    }

    private function attributes(CalendarEventDTO $dto): array
    {
        return [
            'title' => $dto->title,
            'description' => $dto->description,
            'location' => $dto->location,
            'start_date' => $dto->startDate,
            'end_date' => $dto->endDate,
            'is_all_day' => $dto->isAllDay,
            'color' => $dto->color,
            'recurrence_rule' => $dto->recurrenceRule,
        ];
    }

    private function daysBetween(string $from, string $to): int
    {
        return (int) round(CarbonImmutable::parse($from, 'UTC')->diffInDays(CarbonImmutable::parse($to, 'UTC')));
    }
}
