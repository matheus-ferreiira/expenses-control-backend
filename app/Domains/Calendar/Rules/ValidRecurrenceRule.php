<?php

namespace App\Domains\Calendar\Rules;

use App\Domains\Calendar\DTOs\RecurrenceRule;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use InvalidArgumentException;

/** Accepts only the RRULE subset the agenda can expand (see RecurrenceRule). */
final class ValidRecurrenceRule implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null || $value === '') {
            return;
        }
        if (! is_string($value)) {
            $fail('A repetição do evento não é válida.');

            return;
        }
        try {
            RecurrenceRule::parse($value);
        } catch (InvalidArgumentException $e) {
            $fail($e->getMessage());
        }
    }
}
