<?php

namespace App\Domains\Calendar\Services;

use App\Domains\Calendar\DTOs\CalendarOccurrence;
use App\Domains\Calendar\DTOs\RecurrenceRule;
use App\Domains\Calendar\Models\CalendarEvent;
use App\Domains\Finance\Services\UserClock;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Generator;
use Illuminate\Support\Collection;

/**
 * Expands the agenda into occurrences: single events once, recurring series once per repetition.
 *
 * Repetitions are computed in the user's timezone (a weekly Tuesday 19:00 in Brasília stays
 * Tuesday 19:00 there) and all-day events as plain dates. Dates in `metadata.excluded_dates`
 * (local Y-m-d of the occurrence start) are skipped. Reused by the "Hoje" screen and reminders.
 */
final class CalendarOccurrences
{
    /** Safety net: periods walked per event (54 years of a daily rule). */
    private const MAX_PERIODS = 20000;

    /**
     * Every occurrence of the user's events that overlaps [from, to], sorted by start.
     * Timed occurrences ending exactly at `from` are left out; all-day ones cover their whole local days.
     *
     * @return Collection<int, CalendarOccurrence>
     */
    public static function between(User $user, CarbonInterface $from, CarbonInterface $to): Collection
    {
        $from = CarbonImmutable::instance($from)->utc();
        $to = CarbonImmutable::instance($to)->utc();
        if ($to->lt($from)) {
            return collect();
        }
        $timezone = UserClock::timezone($user);

        // All-day rows may sit at UTC midnight of their date, hours away from the local window:
        // the query is padded and each occurrence is checked exactly afterwards.
        $events = CalendarEvent::forUser($user->id)
            ->where('start_date', '<=', $to->addDays(2)->format('Y-m-d H:i:s'))
            ->where(function ($query) use ($from) {
                $query->where('end_date', '>=', $from->subDays(2)->format('Y-m-d H:i:s'))
                    ->orWhere(fn ($q) => $q->whereNotNull('recurrence_rule')->where('recurrence_rule', '!=', ''));
            })
            ->orderBy('start_date')
            ->orderBy('id')
            ->get();

        return $events
            ->flatMap(fn (CalendarEvent $event) => self::forEvent($event, $from, $to, $timezone))
            ->sort(fn (CalendarOccurrence $a, CalendarOccurrence $b) => [$a->start->getTimestamp(), $a->id] <=> [$b->start->getTimestamp(), $b->id])
            ->values();
    }

    /**
     * Occurrences of one event that overlap [from, to].
     *
     * @return list<CalendarOccurrence>
     */
    public static function forEvent(CalendarEvent $event, CarbonInterface $from, CarbonInterface $to, ?string $timezone = null): array
    {
        $timezone ??= UserClock::timezone($event->user_id);
        $from = CarbonImmutable::instance($from)->utc();
        $to = CarbonImmutable::instance($to)->utc();
        $excluded = self::excludedDates($event);

        $occurrences = [];
        foreach (self::generate($event, $timezone, $from, $to) as $occurrence) {
            if ($occurrence->isRecurring && in_array($occurrence->occurrenceDate, $excluded, true)) {
                continue;
            }
            if ($occurrence->start->lte($to) && ($occurrence->end->gt($from) || $occurrence->start->gte($from))) {
                $occurrences[] = $occurrence;
            }
        }

        return $occurrences;
    }

    /** The visible occurrence starting on a local date (Y-m-d), or null (not a repetition day, or removed). */
    public static function occurrenceOn(CalendarEvent $event, string $date, ?string $timezone = null): ?CalendarOccurrence
    {
        $timezone ??= UserClock::timezone($event->user_id);
        $dayStart = CarbonImmutable::createFromFormat('!Y-m-d', $date, $timezone);

        foreach (self::forEvent($event, $dayStart, $dayStart->endOfDay(), $timezone) as $occurrence) {
            if ($occurrence->occurrenceDate === $date) {
                return $occurrence;
            }
        }

        return null;
    }

    public static function isRecurring(CalendarEvent $event): bool
    {
        return RecurrenceRule::tryParse($event->recurrence_rule) !== null;
    }

    /** @return list<string> local dates (Y-m-d) removed from the series */
    public static function excludedDates(CalendarEvent $event): array
    {
        $dates = $event->metadata['excluded_dates'] ?? [];

        return is_array($dates) ? array_values(array_filter($dates, 'is_string')) : [];
    }

    /** Local date (Y-m-d) the event (or the series' first occurrence) starts on. */
    public static function startDay(CalendarEvent $event, string $timezone): string
    {
        return $event->is_all_day
            ? self::allDayDate($event->start_date, $timezone)
            : CarbonImmutable::instance($event->start_date)->setTimezone($timezone)->toDateString();
    }

    /**
     * Date of an all-day boundary. Rows saved at UTC midnight keep their UTC date (that is how the
     * agenda stores a date); anything else (e.g. local midnight sent as an instant) is read in the
     * user's timezone.
     */
    public static function allDayDate(CarbonInterface $value, string $timezone): string
    {
        $utc = CarbonImmutable::instance($value)->utc();

        return $utc->format('H:i:s') === '00:00:00'
            ? $utc->toDateString()
            : $utc->setTimezone($timezone)->toDateString();
    }

    /** @return Generator<CalendarOccurrence> in start order, stopping after `$to` */
    private static function generate(CalendarEvent $event, string $timezone, CarbonImmutable $from, CarbonImmutable $to): Generator
    {
        $rule = RecurrenceRule::tryParse($event->recurrence_rule);
        $firstDay = self::floating(self::startDay($event, $timezone));

        if ($event->is_all_day) {
            $endDay = max(self::startDay($event, $timezone), self::allDayDate($event->end_date, $timezone));
            $spanDays = (int) round($firstDay->diffInDays(self::floating($endDay)));
            $time = '00:00:00';
            $seconds = 0;
        } else {
            $spanDays = 0;
            $time = CarbonImmutable::instance($event->start_date)->setTimezone($timezone)->format('H:i:s');
            $seconds = max(0, $event->end_date->getTimestamp() - $event->start_date->getTimestamp());
        }

        $build = fn (CarbonImmutable $day) => self::build($event, $rule !== null, $day, $time, $seconds, $spanDays, $timezone);

        if ($rule === null) {
            yield $build($firstDay);

            return;
        }

        // Without COUNT, periods far before the window can be skipped instead of walked.
        $notBefore = null;
        if ($rule->count === null) {
            $earliest = $from->subSeconds($seconds)->setTimezone($timezone)->subDays($spanDays + 1);
            $notBefore = self::floating($earliest->toDateString());
        }

        $until = $rule->untilInstant($timezone);
        $emitted = 0;
        foreach (self::dates($rule, $firstDay, $notBefore) as $day) {
            $occurrence = $build($day);
            if ($occurrence->start->gt($to)) {
                return;
            }
            // DTSTART always counts as the first occurrence (RFC 5545).
            if ($until !== null && $emitted > 0 && $occurrence->start->gt($until)) {
                return;
            }
            $emitted++;
            yield $occurrence;
            if ($rule->count !== null && $emitted >= $rule->count) {
                return;
            }
        }
    }

    /**
     * Local dates (floating, at UTC midnight) the rule produces: the first day, then the rule's
     * days after it, ascending.
     *
     * @return Generator<CarbonImmutable>
     */
    private static function dates(RecurrenceRule $rule, CarbonImmutable $first, ?CarbonImmutable $notBefore): Generator
    {
        yield $first;

        $period = $notBefore !== null ? self::periodsToSkip($rule, $first, $notBefore) : 0;
        for ($walked = 0; $walked < self::MAX_PERIODS; $walked++, $period++) {
            foreach (self::datesInPeriod($rule, $first, $period * $rule->interval) as $day) {
                if ($day->gt($first)) {
                    yield $day;
                }
            }
        }
    }

    /** @return list<CarbonImmutable> */
    private static function datesInPeriod(RecurrenceRule $rule, CarbonImmutable $first, int $offset): array
    {
        switch ($rule->freq) {
            case 'DAILY':
                return [$first->addDays($offset)];
            case 'WEEKLY':
                $monday = $first->startOfWeek(CarbonInterface::MONDAY)->addWeeks($offset);

                return array_map(fn (int $weekday) => $monday->addDays($weekday - 1), $rule->byDay ?: [$first->dayOfWeekIso]);
            case 'MONTHLY':
                $months = $first->month - 1 + $offset;
                $year = $first->year + intdiv($months, 12);
                $month = $months % 12 + 1;

                // A month without that day (31st, 30th, 29th) is skipped, as in RFC 5545.
                return checkdate($month, $first->day, $year)
                    ? [CarbonImmutable::create($year, $month, $first->day, 0, 0, 0, 'UTC')]
                    : [];
            default: // YEARLY
                $year = $first->year + $offset;

                return checkdate($first->month, $first->day, $year)
                    ? [CarbonImmutable::create($year, $first->month, $first->day, 0, 0, 0, 'UTC')]
                    : [];
        }
    }

    private static function periodsToSkip(RecurrenceRule $rule, CarbonImmutable $first, CarbonImmutable $notBefore): int
    {
        if ($notBefore->lte($first)) {
            return 0;
        }
        $units = match ($rule->freq) {
            'DAILY' => (int) $first->diffInDays($notBefore),
            'WEEKLY' => intdiv((int) $first->startOfWeek(CarbonInterface::MONDAY)->diffInDays($notBefore), 7),
            'MONTHLY' => ($notBefore->year - $first->year) * 12 + $notBefore->month - $first->month,
            default => $notBefore->year - $first->year,
        };

        return max(0, intdiv($units, $rule->interval) - 1);
    }

    private static function build(CalendarEvent $event, bool $recurring, CarbonImmutable $day, string $time, int $seconds, int $spanDays, string $timezone): CalendarOccurrence
    {
        $date = $day->toDateString();
        if ($event->is_all_day) {
            $endDay = $day->addDays($spanDays)->toDateString();
            $start = CarbonImmutable::parse($date.' 00:00:00', $timezone)->utc();
            $end = CarbonImmutable::parse($endDay.' 23:59:59', $timezone)->utc();
        } else {
            $start = CarbonImmutable::parse($date.' '.$time, $timezone)->utc();
            $end = $start->addSeconds($seconds);
            $endDay = $seconds > 0 ? $end->subSecond()->setTimezone($timezone)->toDateString() : $date;
        }

        return new CalendarOccurrence(
            id: $recurring ? $event->id.':'.$date : $event->id,
            eventId: $event->id,
            seriesId: $recurring ? $event->id : null,
            isRecurring: $recurring,
            occurrenceDate: $date,
            start: $start,
            end: $end,
            startDay: $date,
            endDay: $endDay,
            isAllDay: (bool) $event->is_all_day,
            title: $event->title,
            event: $event,
        );
    }

    /** A calendar date with no timezone meaning, kept at UTC midnight for day arithmetic. */
    private static function floating(string $date): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', $date, 'UTC');
    }
}
