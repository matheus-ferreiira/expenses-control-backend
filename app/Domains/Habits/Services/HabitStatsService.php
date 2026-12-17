<?php

namespace App\Domains\Habits\Services;

use App\Domains\Finance\Services\UserClock;
use App\Domains\Habits\Models\Habit;
use Carbon\CarbonImmutable;

final class HabitStatsService
{
    public function __construct(
        private readonly HabitStreakService $streakService,
    ) {}

    /**
     * Stats by the habit's schedule, in the owner's timezone. Uses the loaded logs when the
     * relation is loaded (callers load the whole history they care about), otherwise queries.
     */
    public function getStats(Habit $habit): array
    {
        $dates = $habit->relationLoaded('logs') ? $habit->logs->pluck('completed_date') : null;
        $summary = $this->streakService->summary($habit, $dates);

        return [
            'current_streak' => $summary['current_streak'],
            'longest_streak' => $summary['longest_streak'],
            'streak_unit' => $summary['streak_unit'],
            'schedule' => $summary['schedule'],
            'completion_rate_30d' => $summary['completion_rate_30d'],
            'completion_rate_7d' => $summary['completion_rate_7d'],
            'completed_today' => $summary['done_today'],
            'due_today' => $summary['due_today'],
            'period_done' => $summary['period_done'],
            'period_target' => $summary['period_target'],
            'completed_this_week' => $summary['completed_this_week'],
            'completed_this_month' => $summary['completed_this_month'],
            'total_completed' => $summary['total_completed'],
        ];
    }

    /** One entry per day (oldest first) ending today in the owner's timezone. */
    public function getHeatmap(Habit $habit, int $days = 365): array
    {
        $days = max(1, $days);
        $today = CarbonImmutable::parse(UserClock::today($habit->user_id));
        $startDate = $today->subDays($days - 1);

        $logCounts = $habit->logs()
            ->whereBetween('completed_date', [$startDate->toDateString(), $today->toDateString()])
            ->get(['completed_date'])
            ->pluck('completed_date')
            ->map(fn ($date) => $date->toDateString())
            ->countBy()
            ->toArray();

        $result = [];
        for ($i = 0; $i < $days; $i++) {
            $date = $startDate->addDays($i)->toDateString();
            $result[] = ['date' => $date, 'count' => $logCounts[$date] ?? 0];
        }

        return $result;
    }
}
