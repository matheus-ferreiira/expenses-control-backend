<?php

namespace App\Domains\Habits\Resources;

use App\Domains\Habits\Services\HabitStreakService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class HabitResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        // Lists attach the progress in one query (HabitStreakService::summarizeMany); single records compute it here.
        $progress = $this->resource->scheduleProgress() ?? app(HabitStreakService::class)->summary($this->resource);

        return [
            'id' => $this->id,
            'user_id' => $this->user_id,
            'name' => $this->name,
            'category' => $this->category,
            'description' => $this->description,
            'frequency' => $this->frequency_type?->value,
            'target_frequency' => (int) $this->target_frequency,
            'target_days' => $this->target_days ?? [],
            'schedule' => $progress['schedule'],
            'color' => $this->color,
            'icon' => $this->icon,
            'is_active' => $this->archived_at === null,
            'is_archived' => $this->archived_at !== null,
            'current_streak' => $progress['current_streak'],
            'longest_streak' => $progress['longest_streak'],
            'streak_unit' => $progress['streak_unit'],
            'completion_rate_7d' => $progress['completion_rate_7d'],
            'completion_rate_30d' => $progress['completion_rate_30d'],
            'done_today' => $progress['done_today'],
            'due_today' => $progress['due_today'],
            'period_done' => $progress['period_done'],
            'period_target' => $progress['period_target'],
            'logs' => HabitLogResource::collection($this->whenLoaded('logs')),
            'start_date' => $this->start_date?->toDateString(),
            'created_at' => $this->created_at->toISOString(),
            'updated_at' => $this->updated_at->toISOString(),
        ];
    }
}
