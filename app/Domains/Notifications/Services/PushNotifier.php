<?php

namespace App\Domains\Notifications\Services;

use App\Domains\Notifications\Contracts\PushSender;
use App\Domains\Notifications\Models\PushSubscription;

/** Sends one message to every device of a user and keeps the subscription list clean. */
final class PushNotifier
{
    public function __construct(
        private readonly PushSender $sender,
    ) {}

    public function isConfigured(): bool
    {
        return $this->sender->isConfigured();
    }

    /**
     * @param  array<string, mixed>  $message
     * @return int How many devices accepted the message
     */
    public function sendToUser(string $userId, array $message, int $ttlSeconds): int
    {
        $delivered = 0;
        foreach (PushSubscription::forUser($userId)->get() as $subscription) {
            $result = $this->sender->send($subscription, $message, $ttlSeconds);

            if ($result === PushResult::Delivered) {
                $delivered++;
                $subscription->forceFill(['last_used_at' => now()])->save();
            } elseif ($result === PushResult::Expired) {
                // 404/410: the browser dropped this subscription; it will never work again
                $subscription->delete();
            }
        }

        return $delivered;
    }
}
