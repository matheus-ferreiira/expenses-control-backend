<?php

namespace App\Domains\Calendar\DTOs;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * The RRULE subset the agenda understands (RFC 5545): FREQ=DAILY|WEEKLY|MONTHLY|YEARLY, INTERVAL,
 * COUNT or UNTIL, and BYDAY (plain weekdays, weekly only). Anything else is refused on input, so a
 * stored rule always expands the way it was meant.
 */
final readonly class RecurrenceRule
{
    public const FREQUENCIES = ['DAILY', 'WEEKLY', 'MONTHLY', 'YEARLY'];

    /** RFC weekday codes → ISO-8601 day numbers (Monday = 1). */
    public const WEEKDAYS = ['MO' => 1, 'TU' => 2, 'WE' => 3, 'TH' => 4, 'FR' => 5, 'SA' => 6, 'SU' => 7];

    public const MAX_COUNT = 1000;

    public const MAX_INTERVAL = 366;

    /**
     * @param  list<int>  $byDay  ISO weekday numbers, ascending
     */
    public function __construct(
        public string $freq,
        public int $interval = 1,
        public ?int $count = null,
        public ?string $until = null,
        public array $byDay = [],
    ) {}

    /** @throws InvalidArgumentException with a message the user can read */
    public static function parse(string $rule): self
    {
        $rule = trim($rule);
        if (stripos($rule, 'RRULE:') === 0) {
            $rule = substr($rule, 6);
        }
        if ($rule === '') {
            throw new InvalidArgumentException('Informe como o evento se repete.');
        }

        $parts = [];
        foreach (explode(';', rtrim($rule, ';')) as $part) {
            [$key, $value] = array_pad(explode('=', $part, 2), 2, null);
            $key = strtoupper(trim((string) $key));
            $value = strtoupper(trim((string) $value));
            if ($key === '' || $value === '' || array_key_exists($key, $parts)) {
                throw new InvalidArgumentException('A repetição do evento não é válida.');
            }
            $parts[$key] = $value;
        }

        $unknown = array_diff(array_keys($parts), ['FREQ', 'INTERVAL', 'COUNT', 'UNTIL', 'BYDAY']);
        if ($unknown !== []) {
            throw new InvalidArgumentException('Essa forma de repetição não é aceita.');
        }

        $freq = $parts['FREQ'] ?? null;
        if (! in_array($freq, self::FREQUENCIES, true)) {
            throw new InvalidArgumentException('Escolha repetir por dia, semana, mês ou ano.');
        }

        $interval = 1;
        if (isset($parts['INTERVAL'])) {
            $interval = self::positiveInt($parts['INTERVAL'], self::MAX_INTERVAL, 'O intervalo da repetição não é válido.');
        }

        $count = null;
        if (isset($parts['COUNT'])) {
            $count = self::positiveInt($parts['COUNT'], self::MAX_COUNT, 'O evento pode se repetir até '.self::MAX_COUNT.' vezes.');
        }

        $until = $parts['UNTIL'] ?? null;
        if ($until !== null) {
            if ($count !== null) {
                throw new InvalidArgumentException('Use número de vezes ou data final, não os dois.');
            }
            if (! preg_match('/^(\d{4})(\d{2})(\d{2})(T\d{6}Z?)?$/', $until, $m) || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                throw new InvalidArgumentException('A data final da repetição não é válida.');
            }
        }

        $byDay = [];
        if (isset($parts['BYDAY'])) {
            if ($freq !== 'WEEKLY') {
                throw new InvalidArgumentException('Dias da semana só valem para repetição semanal.');
            }
            foreach (explode(',', $parts['BYDAY']) as $code) {
                $day = self::WEEKDAYS[trim($code)] ?? null;
                if ($day === null || in_array($day, $byDay, true)) {
                    throw new InvalidArgumentException('Os dias da semana da repetição não são válidos.');
                }
                $byDay[] = $day;
            }
            sort($byDay);
        }

        return new self($freq, $interval, $count, $until, $byDay);
    }

    public static function tryParse(?string $rule): ?self
    {
        if ($rule === null || trim($rule) === '') {
            return null;
        }
        try {
            return self::parse($rule);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /** Canonical form (FREQ first) so clients can read it back; unknown strings pass through. */
    public static function normalize(?string $rule): ?string
    {
        if ($rule === null || trim($rule) === '') {
            return null;
        }

        return self::tryParse($rule)?->toString() ?? trim($rule);
    }

    public function toString(): string
    {
        $parts = ['FREQ='.$this->freq];
        if ($this->interval !== 1) {
            $parts[] = 'INTERVAL='.$this->interval;
        }
        if ($this->count !== null) {
            $parts[] = 'COUNT='.$this->count;
        }
        if ($this->until !== null) {
            $parts[] = 'UNTIL='.$this->until;
        }
        if ($this->byDay !== []) {
            $codes = array_flip(self::WEEKDAYS);
            $parts[] = 'BYDAY='.implode(',', array_map(fn (int $day) => $codes[$day], $this->byDay));
        }

        return implode(';', $parts);
    }

    /**
     * Last moment an occurrence may start. A plain date means "through that day" in the user's
     * timezone; a UTC time (Z) is exact; a floating time is read in the user's timezone.
     */
    public function untilInstant(string $timezone): ?CarbonImmutable
    {
        if ($this->until === null) {
            return null;
        }
        $date = substr($this->until, 0, 8);
        if (strlen($this->until) === 8) {
            return CarbonImmutable::createFromFormat('!Ymd', $date, $timezone)->endOfDay();
        }
        $time = substr($this->until, 9, 6);

        return str_ends_with($this->until, 'Z')
            ? CarbonImmutable::createFromFormat('!YmdHis', $date.$time, 'UTC')
            : CarbonImmutable::createFromFormat('!YmdHis', $date.$time, $timezone);
    }

    private static function positiveInt(string $value, int $max, string $message): int
    {
        if (! ctype_digit($value) || (int) $value < 1 || (int) $value > $max) {
            throw new InvalidArgumentException($message);
        }

        return (int) $value;
    }
}
