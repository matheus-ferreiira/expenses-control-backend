<?php

namespace App\Domains\Habits\Requests;

use App\Domains\Habits\Enums\FrequencyType;
use Illuminate\Validation\Validator;

/**
 * Rules that depend on the schedule: specific weekdays need at least one day,
 * "N times per week" fits in a week and "N times per month" in a month.
 */
trait ValidatesHabitSchedule
{
    public function after(): array
    {
        return [function (Validator $validator) {
            $type = $this->input('frequency_type');
            $times = (int) $this->input('target_frequency', 1);

            if ($type === FrequencyType::Custom->value && empty($this->input('target_days'))) {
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
