<?php

namespace App\Domains\Notifications\Services;

use App\Domains\Notifications\Contracts\PushSender;
use App\Domains\Notifications\Models\PushSubscription;
use Illuminate\Support\Facades\Log;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;
use Throwable;

/** Web Push (VAPID + aes128gcm) through minishlink/web-push. */
final class WebPushSender implements PushSender
{
    private ?WebPush $client = null;

    public function isConfigured(): bool
    {
        return filled(config('push.vapid.public_key')) && filled(config('push.vapid.private_key'));
    }

    public function publicKey(): ?string
    {
        return config('push.vapid.public_key') ?: null;
    }

    public function send(PushSubscription $subscription, array $message, int $ttlSeconds): PushResult
    {
        try {
            $report = $this->client()->sendOneNotification(
                Subscription::create([
                    'endpoint' => $subscription->endpoint,
                    'publicKey' => $subscription->p256dh,
                    'authToken' => $subscription->auth,
                    'contentEncoding' => 'aes128gcm',
                ]),
                json_encode($message, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                // Urgency high: Android delivers it even with the phone idle (Doze)
                ['TTL' => $ttlSeconds, 'urgency' => 'high'],
            );
        } catch (Throwable $e) {
            Log::warning('push: send failed', ['subscription' => $subscription->id, 'message' => $e->getMessage()]);

            return PushResult::Failed;
        }

        if ($report->isSuccess()) {
            return PushResult::Delivered;
        }

        if ($report->isSubscriptionExpired()) {
            return PushResult::Expired;
        }

        Log::warning('push: rejected', [
            'subscription' => $subscription->id,
            'status' => $report->getResponse()?->getStatusCode(),
            'reason' => $report->getReason(),
        ]);

        return PushResult::Failed;
    }

    private function client(): WebPush
    {
        return $this->client ??= new WebPush([
            'VAPID' => [
                'subject' => config('push.vapid.subject'),
                'publicKey' => config('push.vapid.public_key'),
                'privateKey' => config('push.vapid.private_key'),
            ],
        ], [], 15);
    }
}
