<?php

namespace App\Domains\Habits\Services;

use App\Domains\Finance\Services\UserClock;
use App\Domains\Habits\Enums\FrequencyType;
use App\Domains\Habits\Models\Habit;
use App\Domains\Habits\Models\HabitLog;
use DateTimeInterface;

/**
 * Streaks, rates and "due today" by the habit's schedule, in the user's timezone.
 *
 * Schedules (resolved from frequency_type / target_days / target_frequency):
 * - daily: every day;
 * - weekdays: only on target_days (0 = Sunday … 6 = Saturday). `custom` habits, and legacy `weekly`
 *   habits saved with target_days by the old form;
 * - weekly: target_frequency times in each Monday–Sunday week (weekly without target_days);
 * - monthly: target_frequency times in each calendar month.
 *
 * A streak counts consecutive periods met. The period that contains today counts once it is met
 * and never breaks the streak while it is still open. Rates are done/due in the window; an open
 * period that is not met yet only counts what was already done. Nothing before the start (start_date,
 * or the first log if it is earlier) is due.
 */
final class HabitStreakService
{
    public const SCHEDULE_DAILY = 'daily';

    public const SCHEDULE_WEEKDAYS = 'weekdays';

    public const SCHEDULE_WEEKLY = 'weekly';

    public const SCHEDULE_MONTHLY = 'monthly';

    /** Uses the progress attached by summarizeMany() (lists, today) when there is one. */
    public function getCurrentStreak(Habit $habit): int
    {
        return ($habit->scheduleProgress() ?? $this->summary($habit))['current_streak'];
    }

    public function getLongestStreak(Habit $habit): int
    {
        return ($habit->scheduleProgress() ?? $this->summary($habit))['longest_streak'];
    }

    public function getCompletionRate(Habit $habit, int $days = 30): float
    {
        $analysis = $this->analyze($habit, $this->datesFor($habit), $this->todayFor($habit));

        return $this->rate($analysis, $days);
    }

    /**
     * Everything the screens need about the habit's progress.
     *
     * @param  iterable<string|DateTimeInterface>|null  $dates  completed dates (all of them); null loads them
     * @param  string|null  $today  Y-m-d in the user's timezone; null resolves it from the habit's owner
     * @return array{schedule: string, streak_unit: string, current_streak: int, longest_streak: int,
     *               completion_rate_7d: float, completion_rate_30d: float, done_today: bool, due_today: bool,
     *               period_done: int, period_target: int, completed_this_week: int, completed_this_month: int,
     *               total_completed: int, today: string}
     */
    public function summary(Habit $habit, ?iterable $dates = null, ?string $today = null): array
    {
        $today ??= $this->todayFor($habit);
        $analysis = $this->analyze($habit, $dates ?? $this->datesFor($habit), $today);

        return [
            'schedule' => $analysis['schedule'],
            'streak_unit' => match ($analysis['schedule']) {
                self::SCHEDULE_WEEKLY => 'week',
                self::SCHEDULE_MONTHLY => 'month',
                default => 'day',
            },
            'current_streak' => $this->currentStreak($analysis),
            'longest_streak' => $this->longestStreak($analysis),
            'completion_rate_7d' => $this->rate($analysis, 7),
            'completion_rate_30d' => $this->rate($analysis, 30),
            'done_today' => $analysis['done_today'],
            'due_today' => $analysis['due_today'],
            'period_done' => $analysis['period_done'],
            'period_target' => $analysis['period_target'],
            'completed_this_week' => $analysis['completed_this_week'],
            'completed_this_month' => $analysis['completed_this_month'],
            'total_completed' => $analysis['total_completed'],
            'today' => $today,
        ];
    }

    /**
     * Computes the summary of several habits with one query and stores it on each model
     * (Habit::scheduleProgress()), so resources do not query per habit.
     *
     * @param  iterable<Habit>  $habits
     */
    public function summarizeMany(iterable $habits, ?string $today = null): void
    {
        $habits = collect($habits);
        if ($habits->isEmpty()) {
            return;
        }

        $datesByHabit = HabitLog::query()
            ->whereIn('habit_id', $habits->pluck('id'))
            ->orderBy('completed_date')
            ->get(['habit_id', 'completed_date'])
            ->groupBy('habit_id');

        $todayByUser = [];
        foreach ($habits as $habit) {
            $habitToday = $today ?? ($todayByUser[$habit->user_id] ??= UserClock::today($habit->user_id));
            $dates = $datesByHabit->get($habit->id, collect())->pluck('completed_date');
            $habit->setScheduleProgress($this->summary($habit, $dates, $habitToday));
        }
    }

    /** "Today" (Y-m-d) for the habit's owner. */
    public function todayFor(Habit $habit): string
    {
        return UserClock::today($habit->relationLoaded('user') ? $habit->user : $habit->user_id);
    }

    /**
     * Schedule kind, weekdays (for the weekdays kind) and times needed per period.
     *
     * @return array{0: string, 1: list<int>, 2: int}
     */
    public function schedule(Habit $habit): array
    {
        $weekdays = collect($habit->target_days ?? [])
            ->map(fn ($day) => (int) $day)
            ->filter(fn (int $day) => $day >= 0 && $day <= 6)
            ->unique()
            ->sort()
            ->values()
            ->all();
        $times = max(1, (int) ($habit->target_frequency ?? 1));

        return match ($habit->frequency_type ?? FrequencyType::Daily) {
            FrequencyType::Custom => $weekdays
                ? [self::SCHEDULE_WEEKDAYS, $weekdays, 1]
                : [self::SCHEDULE_DAILY, [], 1],
            FrequencyType::Weekly => $weekdays
                ? [self::SCHEDULE_WEEKDAYS, $weekdays, 1]
                : [self::SCHEDULE_WEEKLY, [], min($times, 7)],
            FrequencyType::Monthly => [self::SCHEDULE_MONTHLY, [], min($times, 31)],
            default => [self::SCHEDULE_DAILY, [], 1],
        };
    }

    /**
     * The whole history. A loaded `logs` relation is ignored on purpose: screens load only
     * the recent window, which would cut long streaks.
     *
     * @return list<string>
     */
    private function datesFor(Habit $habit): array
    {
        return $habit->logs()->reorder()->orderBy('completed_date')->pluck('completed_date')
            ->map(fn ($date) => $this->toDateString($date))
            ->all();
    }

    /**
     * Splits the habit's life (start → today) into due periods with what was needed and done.
     *
     * @param  iterable<string|DateTimeInterface>  $dates
     */
    private function analyze(Habit $habit, iterable $dates, string $today): array
    {
        [$schedule, $weekdays, $times] = $this->schedule($habit);
        $todayDay = $this->dayNumber($today);

        // Unique logged days up to today (a log "in the future" is ignored).
        $logged = [];
        foreach ($dates as $date) {
            $day = $this->dayNumber($this->toDateString($date));
            if ($day <= $todayDay) {
                $logged[$day] = true;
            }
        }
        ksort($logged);

        $start = $this->startDay($habit, $today);
        if ($logged !== [] && array_key_first($logged) < $start) {
            $start = array_key_first($logged);
        }

        $weekStart = $todayDay - $this->mondayOffset($todayDay);
        $monthStart = $this->dayNumber(substr($today, 0, 8).'01');
        $completedThisWeek = 0;
        $completedThisMonth = 0;
        foreach ($logged as $day => $_) {
            $completedThisWeek += $day >= $weekStart ? 1 : 0;
            $completedThisMonth += $day >= $monthStart ? 1 : 0;
        }

        $periods = $start > $todayDay ? [] : $this->periods($schedule, $weekdays, $times, $start, $todayDay, $logged);
        $open = $periods !== [] && end($periods)['end'] >= $todayDay ? end($periods) : null;
        $doneToday = isset($logged[$todayDay]);
        $started = $start <= $todayDay;

        $dueToday = $started && match ($schedule) {
            self::SCHEDULE_DAILY => true,
            self::SCHEDULE_WEEKDAYS => in_array($this->weekday($todayDay), $weekdays, true),
            default => $doneToday || ($open !== null && $open['done'] < $open['required']),
        };

        if (in_array($schedule, [self::SCHEDULE_WEEKLY, self::SCHEDULE_MONTHLY], true)) {
            $periodDone = $open['done'] ?? 0;
            $periodTarget = $open['required'] ?? 0;
        } else {
            $periodTarget = $open !== null ? 1 : 0;
            $periodDone = $open !== null && $doneToday ? 1 : 0;
        }

        return [
            'schedule' => $schedule,
            'periods' => $periods,
            'today' => $todayDay,
            'done_today' => $doneToday,
            'due_today' => $dueToday,
            'period_done' => $periodDone,
            'period_target' => $periodTarget,
            'completed_this_week' => $completedThisWeek,
            'completed_this_month' => $completedThisMonth,
            'total_completed' => count($logged),
        ];
    }

    /**
     * @param  array<int, true>  $logged
     * @return list<array{start: int, end: int, required: int, done: int}>
     */
    private function periods(string $schedule, array $weekdays, int $times, int $start, int $today, array $logged): array
    {
        $periods = [];

        if ($schedule === self::SCHEDULE_DAILY || $schedule === self::SCHEDULE_WEEKDAYS) {
            for ($day = $start; $day <= $today; $day++) {
                if ($schedule === self::SCHEDULE_WEEKDAYS && ! in_array($this->weekday($day), $weekdays, true)) {
                    continue;
                }
                $periods[] = ['start' => $day, 'end' => $day, 'required' => 1, 'done' => isset($logged[$day]) ? 1 : 0];
            }

            return $periods;
        }

        $periodStart = $schedule === self::SCHEDULE_WEEKLY
            ? $start - $this->mondayOffset($start)
            : $this->dayNumber(gmdate('Y-m-01', $start * 86400));

        while ($periodStart <= $today) {
            $periodEnd = $schedule === self::SCHEDULE_WEEKLY
                ? $periodStart + 6
                : $this->dayNumber(gmdate('Y-m-t', $periodStart * 86400));
            // The first period may start before the habit: only the days from the start can be used.
            $available = $periodEnd - max($periodStart, $start) + 1;
            $done = 0;
            foreach ($logged as $day => $_) {
                if ($day > $periodEnd) {
                    break;
                }
                $done += $day >= $periodStart ? 1 : 0;
            }
            $periods[] = ['start' => $periodStart, 'end' => $periodEnd, 'required' => min($times, $available), 'done' => $done];
            $periodStart = $periodEnd + 1;
        }

        return $periods;
    }

    private function currentStreak(array $analysis): int
    {
        $periods = $analysis['periods'];
        $streak = 0;

        for ($i = count($periods) - 1; $i >= 0; $i--) {
            $period = $periods[$i];
            $met = $period['done'] >= $period['required'];
            if (! $met && $period['end'] >= $analysis['today']) {
                continue; // still open: not done yet does not break the streak
            }
            if (! $met) {
                break;
            }
            $streak++;
        }

        return $streak;
    }

    private function longestStreak(array $analysis): int
    {
        $longest = 0;
        $run = 0;

        foreach ($analysis['periods'] as $period) {
            if ($period['done'] >= $period['required']) {
                $longest = max($longest, ++$run);
            } elseif ($period['end'] < $analysis['today']) {
                $run = 0;
            }
        }

        return $longest;
    }

    private function rate(array $analysis, int $days): float
    {
        $windowStart = $analysis['today'] - max(1, $days) + 1;
        $due = 0;
        $done = 0;

        foreach ($analysis['periods'] as $period) {
            if ($period['end'] < $windowStart) {
                continue;
            }
            $periodDone = min($period['done'], $period['required']);
            $isOpen = $period['end'] >= $analysis['today'];
            $due += $isOpen && $periodDone < $period['required'] ? $periodDone : $period['required'];
            $done += $periodDone;
        }

        return $due > 0 ? round($done / $due * 100, 1) : 0.0;
    }

    private function startDay(Habit $habit, string $today): int
    {
        if ($habit->start_date !== null) {
            return $this->dayNumber($habit->start_date->toDateString());
        }
        if ($habit->created_at !== null) {
            $timezone = UserClock::timezone($habit->relationLoaded('user') ? $habit->user : $habit->user_id);

            return $this->dayNumber($habit->created_at->copy()->setTimezone($timezone)->toDateString());
        }

        return $this->dayNumber($today);
    }

    /** Days since 1970-01-01 for a Y-m-d date (no timezone involved). */
    private function dayNumber(string $date): int
    {
        [$year, $month, $day] = array_map('intval', explode('-', substr($date, 0, 10)));

        return intdiv(gmmktime(0, 0, 0, $month, $day, $year), 86400);
    }

    /** 0 = Sunday … 6 = Saturday (1970-01-01 was a Thursday). */
    private function weekday(int $day): int
    {
        return ($day + 4) % 7;
    }

    /** Days since the Monday of the day's week. */
    private function mondayOffset(int $day): int
    {
        return ($this->weekday($day) + 6) % 7;
    }

    private function toDateString(string|DateTimeInterface $date): string
    {
        return $date instanceof DateTimeInterface ? $date->format('Y-m-d') : substr($date, 0, 10);
    }
}
