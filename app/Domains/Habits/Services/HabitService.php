<?php

namespace App\Domains\Habits\Services;

use App\Domains\Finance\Services\UserClock;
use App\Domains\Habits\Actions\CreateHabitAction;
use App\Domains\Habits\Actions\LogHabitAction;
use App\Domains\Habits\DTOs\HabitDTO;
use App\Domains\Habits\DTOs\HabitLogDTO;
use App\Domains\Habits\Models\Habit;
use App\Domains\Habits\Models\HabitLog;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;

final class HabitService
{
    /** Logs sent with each habit for the screens (7-day row and 12-week heatmap). */
    public const DISPLAY_LOG_DAYS = 90;

    public function __construct(
        private readonly CreateHabitAction $createHabit,
        private readonly LogHabitAction $logHabit,
        private readonly HabitStatsService $statsService,
        private readonly HabitStreakService $streakService,
    ) {}

    public function list(User $user, array $filters = []): LengthAwarePaginator
    {
        $archived = filter_var($filters['archived'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $query = Habit::forUser($user->id);
        $archived ? $query->archived() : $query->active();

        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $query->where('name', 'like', '%'.addcslashes($search, '%_\\').'%');
        }

        $today = UserClock::today($user);
        $perPage = min(max((int) ($filters['per_page'] ?? 20), 1), 100);
        $habits = $query
            ->with(['logs' => $this->recentLogs($today)])
            ->orderBy('created_at')
            ->paginate($perPage);

        $this->streakService->summarizeMany($habits->getCollection(), $today);

        return $habits;
    }

    /** Active habits due today (by their schedule, in the user's timezone), each with done_today. */
    public function getTodayHabits(User $user): Collection
    {
        $today = UserClock::today($user);
        $habits = Habit::forUser($user->id)
            ->active()
            ->with(['logs' => $this->recentLogs($today)])
            ->orderBy('created_at')
            ->get();

        $this->streakService->summarizeMany($habits, $today);

        return $habits->filter(fn (Habit $habit) => $habit->scheduleProgress()['due_today'])->values();
    }

    /** Loads what the screens show for one habit: recent logs and progress by schedule. */
    public function forDisplay(Habit $habit): Habit
    {
        $today = $this->streakService->todayFor($habit);
        $habit->load(['logs' => $this->recentLogs($today)]);
        $this->streakService->summarizeMany([$habit], $today);

        return $habit;
    }

    public function create(User $user, HabitDTO $dto): Habit
    {
        return $this->createHabit->execute($user, $dto);
    }

    public function update(Habit $habit, HabitDTO $dto): Habit
    {
        $habit->update([
            'name' => $dto->name,
            'category' => $dto->category,
            'description' => $dto->description,
            'frequency_type' => $dto->frequencyType,
            'target_frequency' => $dto->targetFrequency,
            'target_days' => $dto->targetDays ?: null,
            'color' => $dto->color,
            'icon' => $dto->icon,
        ]);

        return $habit;
    }

    public function archive(Habit $habit, bool $archive = true): Habit
    {
        $habit->update(['archived_at' => $archive ? now() : null]);

        return $habit;
    }

    public function delete(Habit $habit): void
    {
        $habit->delete();
    }

    /**
     * Marks a day as done (today or a past day). Refuses days in the future (user's timezone)
     * and days before the habit's start_date with a ValidationException on `completed_date`.
     */
    public function log(Habit $habit, HabitLogDTO $dto): HabitLog
    {
        $date = $this->assertLoggableDate($habit, $dto->completedDate, 'completed_date');

        return $this->logHabit->execute($habit, new HabitLogDTO($date, $dto->notes));
    }

    /** Unmarks a day. Same date rules as log(), errors on `date`. */
    public function unlog(Habit $habit, string $date): bool
    {
        $date = $this->assertLoggableDate($habit, $date, 'date');

        return (bool) $habit->logs()->whereDate('completed_date', $date)->delete();
    }

    public function getStats(Habit $habit): array
    {
        return $this->statsService->getStats($habit);
    }

    public function getHeatmap(Habit $habit, int $days = 365): array
    {
        return $this->statsService->getHeatmap($habit, $days);
    }

    private function recentLogs(string $today): \Closure
    {
        $from = CarbonImmutable::parse($today)->subDays(self::DISPLAY_LOG_DAYS - 1)->toDateString();

        return fn ($query) => $query->where('completed_date', '>=', $from)->orderByDesc('completed_date');
    }

    /** @return string the date as Y-m-d */
    private function assertLoggableDate(Habit $habit, string $date, string $field): string
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || ! checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4))) {
            throw ValidationException::withMessages([$field => 'Data inválida.']);
        }

        if ($date > $this->streakService->todayFor($habit)) {
            throw ValidationException::withMessages([$field => 'Esse dia ainda não chegou.']);
        }

        if ($habit->start_date !== null && $date < $habit->start_date->toDateString()) {
            throw ValidationException::withMessages([$field => 'Esse dia é antes do início do hábito.']);
        }

        return $date;
    }
}
