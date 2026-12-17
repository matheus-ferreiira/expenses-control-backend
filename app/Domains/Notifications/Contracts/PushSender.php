<?php

namespace App\Domains\Notifications\Contracts;

use App\Domains\Notifications\Models\PushSubscription;
use App\Domains\Notifications\Services\PushResult;
use App\Domains\Notifications\Services\WebPushSender;
use Illuminate\Container\Attributes\Bind;

/**
 * Delivers one encrypted message to one subscription. Tests bind a fake, so they never hit the network.
 */
#[Bind(WebPushSender::class)]
interface PushSender
{
    /** True when the VAPID keys are set and messages can go out. */
    public function isConfigured(): bool;

    public function publicKey(): ?string;

    /**
     * @param  array<string, mixed>  $message  JSON payload read by the service worker
     */
    public function send(PushSubscription $subscription, array $message, int $ttlSeconds): PushResult;
}
