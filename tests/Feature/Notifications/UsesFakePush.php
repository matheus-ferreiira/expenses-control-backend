<?php

namespace Tests\Feature\Notifications;

use App\Domains\Notifications\Contracts\PushSender;
use App\Domains\Notifications\Models\PushSubscription;
use App\Models\User;
use Illuminate\Support\Str;

trait UsesFakePush
{
    protected FakePushSender $push;

    protected function setUpFakePush(): void
    {
        $this->push = new FakePushSender;
        $this->app->instance(PushSender::class, $this->push);
        config(['push.action_base_url' => 'https://api.vault.test']);
    }

    protected function brtUser(array $attributes = []): User
    {
        return User::factory()->create(['timezone' => 'America/Sao_Paulo', ...$attributes]);
    }

    protected function subscribe(User $user, ?string $endpoint = null): PushSubscription
    {
        return PushSubscription::create([
            'user_id' => $user->id,
            'endpoint' => $endpoint ?? 'https://fcm.googleapis.com/fcm/send/'.Str::random(40),
            'p256dh' => 'BPublicKey'.Str::random(40),
            'auth' => Str::random(22),
        ]);
    }
}
