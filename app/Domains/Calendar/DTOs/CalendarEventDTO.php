<?php

namespace App\Domains\Calendar\DTOs;

use App\Domains\Calendar\Enums\EventSource;

final readonly class CalendarEventDTO
{
    public function __construct(
        public string $title,
        public string $startDate,
        public string $endDate,
        public ?string $description = null,
        public ?string $location = null,
        public bool $isAllDay = false,
        public ?string $color = null,
        public EventSource $source = EventSource::Manual,
        public ?string $externalId = null,
        public ?string $recurrenceRule = null,
    ) {}

    public static function fromArray(array $data): self
    {
        return new self(
            title: $data['title'],
            startDate: (string) $data['start_date'],
            endDate: (string) $data['end_date'],
            description: $data['description'] ?? null,
            location: $data['location'] ?? null,
            isAllDay: (bool) ($data['is_all_day'] ?? false),
            color: $data['color'] ?? null,
            source: EventSource::from($data['source'] ?? EventSource::Manual->value),
            externalId: $data['external_id'] ?? null,
            recurrenceRule: RecurrenceRule::normalize($data['recurrence_rule'] ?? null),
        );
    }

    public function withDates(string $startDate, string $endDate): self
    {
        return new self(
            title: $this->title,
            startDate: $startDate,
            endDate: $endDate,
            description: $this->description,
            location: $this->location,
            isAllDay: $this->isAllDay,
            color: $this->color,
            source: $this->source,
            externalId: $this->externalId,
            recurrenceRule: $this->recurrenceRule,
        );
    }
}
