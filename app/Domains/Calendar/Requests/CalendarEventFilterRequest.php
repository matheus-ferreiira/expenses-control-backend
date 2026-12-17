<?php

namespace App\Domains\Calendar\Requests;

use App\Domains\Finance\Services\UserClock;
use App\Http\Requests\BaseFormRequest;
use Carbon\CarbonImmutable;
use Illuminate\Validation\Validator;

class CalendarEventFilterRequest extends BaseFormRequest
{
    /** Longest window one listing may expand (a daily event gives one item per day). */
    public const MAX_DAYS = 400;

    public function rules(): array
    {
        return [
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after_or_equal:start_date'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            [$from, $to] = $this->boundaries((string) $this->input('start_date'), (string) $this->input('end_date'));
            if ($from->diffInDays($to) > self::MAX_DAYS) {
                $validator->errors()->add('end_date', 'Escolha um período de até um ano.');
            }
        }];
    }

    /**
     * The window as UTC instants. A plain date (2026-11-01) means that whole day in the user's
     * timezone; a date with time keeps its own offset (Z = UTC).
     *
     * @return array{CarbonImmutable, CarbonImmutable}
     */
    public function range(): array
    {
        return $this->boundaries($this->validated('start_date'), $this->validated('end_date'));
    }

    /** @return array{CarbonImmutable, CarbonImmutable} */
    private function boundaries(string $start, string $end): array
    {
        $timezone = UserClock::timezone($this->user());
        $read = function (string $value, bool $endOfDay) use ($timezone): CarbonImmutable {
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
                $day = CarbonImmutable::createFromFormat('!Y-m-d', $value, $timezone);

                return ($endOfDay ? $day->endOfDay() : $day)->utc();
            }

            return CarbonImmutable::parse($value, 'UTC')->utc();
        };

        return [$read($start, false), $read($end, true)];
    }
}
