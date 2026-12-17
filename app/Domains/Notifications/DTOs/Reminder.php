<?php

namespace App\Domains\Notifications\DTOs;

use Carbon\CarbonImmutable;

/**
 * One reminder ready to go out. (kind, reference, scheduledFor) identifies it in reminder_deliveries.
 */
final readonly class Reminder
{
    /**
     * @param  array<string, mixed>  $message  Payload read by the service worker (title, body, url, tag, actions)
     */
    public function __construct(
        public string $kind,
        public string $reference,
        public CarbonImmutable $scheduledFor,
        public array $message,
        public int $ttlSeconds,
    ) {}
}
