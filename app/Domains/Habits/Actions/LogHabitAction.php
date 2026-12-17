<?php

namespace App\Domains\Habits\Actions;

use App\Domains\Habits\DTOs\HabitLogDTO;
use App\Domains\Habits\Models\Habit;
use App\Domains\Habits\Models\HabitLog;
use Illuminate\Database\UniqueConstraintViolationException;

final class LogHabitAction
{
    /**
     * One log per habit and day. Unlogging soft-deletes the row and the unique index
     * (habit_id, completed_date) still sees it, so marking the day again restores it.
     */
    public function execute(Habit $habit, HabitLogDTO $dto): HabitLog
    {
        try {
            return $this->findOrRestore($habit, $dto)
                ?? $habit->logs()->create(['completed_date' => $dto->completedDate, 'notes' => $dto->notes]);
        } catch (UniqueConstraintViolationException) {
            // A concurrent request created the same day first.
            return $this->findOrRestore($habit, $dto);
        }
    }

    private function findOrRestore(Habit $habit, HabitLogDTO $dto): ?HabitLog
    {
        $log = HabitLog::withTrashed()
            ->where('habit_id', $habit->id)
            ->whereDate('completed_date', $dto->completedDate)
            ->first();

        if ($log === null) {
            return null;
        }

        if ($log->trashed()) {
            $log->restore();
        }

        if ($dto->notes !== null) {
            $log->update(['notes' => $dto->notes]);
        }

        return $log;
    }
}
