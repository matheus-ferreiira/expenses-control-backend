<?php

namespace Tests\Feature\Notifications;

use App\Domains\Notifications\Contracts\PushSender;
use App\Domains\Notifications\Models\PushSubscription;
use App\Domains\Notifications\Services\PushResult;

/** Records messages instead of calling a push service. */
final class FakePushSender implements PushSender
{
    /** @var list<array{endpoint: string, user_id: string, message: array, ttl: int}> */
    public array $sent = [];

    /** @var array<string, PushResult> endpoint => forced result */
    public array $results = [];

    public bool $configured = true;

    public function isConfigured(): bool
    {
        return $this->configured;
    }

    public function publicKey(): ?string
    {
        return $this->configured ? 'BFakePublicKeyForTests' : null;
    }

    public function send(PushSubscription $subscription, array $message, int $ttlSeconds): PushResult
    {
        $this->sent[] = [
            'endpoint' => $subscription->endpoint,
            'user_id' => $subscription->user_id,
            'message' => $message,
            'ttl' => $ttlSeconds,
        ];

        return $this->results[$subscription->endpoint] ?? PushResult::Delivered;
    }

    /** @return list<string> */
    public function titles(): array
    {
        return array_map(fn (array $sent) => $sent['message']['title'], $this->sent);
    }

    public function reset(): void
    {
        $this->sent = [];
    }
}
