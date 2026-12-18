<?php

namespace App\Domains\Habits\DTOs;

use App\Domains\Habits\Enums\FrequencyType;

final readonly class HabitDTO
{
    /** @param list<string> $provided keys sent in the request: a missing one is not the same as null */
    public function __construct(
        public ?string $name = null,
        public ?string $category = null,
        public ?string $description = null,
        public ?FrequencyType $frequencyType = null,
        public ?int $targetFrequency = null,
        public ?array $targetDays = null,
        public ?string $color = null,
        public ?string $icon = null,
        public ?string $startDate = null,
        public array $provided = [],
    ) {}

    public static function fromArray(array $data): self
    {
        return new self(
            name: $data['name'] ?? null,
            category: $data['category'] ?? null,
            description: $data['description'] ?? null,
            frequencyType: isset($data['frequency_type']) ? FrequencyType::from($data['frequency_type']) : null,
            targetFrequency: isset($data['target_frequency']) ? (int) $data['target_frequency'] : null,
            targetDays: $data['target_days'] ?? null,
            color: $data['color'] ?? null,
            icon: $data['icon'] ?? null,
            startDate: $data['start_date'] ?? null,
            provided: array_keys($data),
        );
    }
}
