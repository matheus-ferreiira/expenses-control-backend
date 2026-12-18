<?php

namespace App\Domains\Habits\Requests;

use App\Domains\Habits\Enums\FrequencyType;
use App\Domains\Habits\Models\Habit;
use Illuminate\Validation\Validator;

/**
 * Rules that depend on the schedule: specific weekdays need at least one day,
 * "N times per week" fits in a week and "N times per month" in a month. On an update, what was not
 * sent comes from the saved habit (see HabitService::scheduleAttributes).
 */
trait ValidatesHabitSchedule
{
    public function after(): array
    {
        return [function (Validator $validator) {
            $habit = $this->route('habit');
            $saved = $habit instanceof Habit ? $habit : null;
            $type = $this->input('frequency_type') ?? $saved?->frequency_type?->value;
            $sameType = $type === $saved?->frequency_type?->value;
            $times = (int) ($this->input('target_frequency') ?? ($sameType ? $saved?->target_frequency : null) ?? 1);
            $days = $this->has('target_days') ? $this->input('target_days') : $saved?->target_days;

            if ($type === FrequencyType::Custom->value && empty($days)) {
                $validator->errors()->add('target_days', 'Escolha pelo menos um dia da semana.');
            }
            if ($type === FrequencyType::Weekly->value && $times > 7) {
                $validator->errors()->add('target_frequency', 'Escolha até 7 vezes por semana.');
            }
            if ($type === FrequencyType::Monthly->value && $times > 31) {
                $validator->errors()->add('target_frequency', 'Escolha até 31 vezes por mês.');
            }
        }];
    }
}
