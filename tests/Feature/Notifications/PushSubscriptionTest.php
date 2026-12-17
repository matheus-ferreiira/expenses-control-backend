<?php

namespace Tests\Feature\Notifications;

use App\Domains\Notifications\Models\PushSubscription;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PushSubscriptionTest extends TestCase
{
    use RefreshDatabase, UsesFakePush;

    private const ENDPOINT = 'https://fcm.googleapis.com/fcm/send/abc123:APA91bExample';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFakePush();
    }

    private function body(string $endpoint = self::ENDPOINT): array
    {
        return ['endpoint' => $endpoint, 'expirationTime' => null, 'keys' => ['p256dh' => 'BNcRdreALRFXTkOOUHK1EtK2wtaz5Ry4YfYCA_0QTpQtUbVlUls0VJXg7A8u-Ts1XbjhazAkj7I99e8QcYP7DkM', 'auth' => 'tBHItJI5svbpez7KI4CCXg']];
    }

    public function test_public_key_requires_login_and_returns_the_key(): void
    {
        $this->getJson('/api/v1/push/public-key')->assertUnauthorized();

        $this->actingAs($this->brtUser(), 'sanctum')
            ->getJson('/api/v1/push/public-key')
            ->assertOk()
            ->assertJsonPath('data.public_key', 'BFakePublicKeyForTests')
            ->assertJsonPath('data.configured', true);
    }

    public function test_subscribing_saves_the_browser_once(): void
    {
        $user = $this->brtUser();

        $this->actingAs($user, 'sanctum')
            ->withHeader('User-Agent', 'Mozilla/5.0 (Linux; Android 14) Chrome/131')
            ->postJson('/api/v1/push/subscriptions', $this->body())
            ->assertCreated()
            ->assertJsonPath('data.devices', 1);

        // Subscribing again from the same browser updates the keys instead of duplicating
        $body = $this->body();
        $body['keys']['auth'] = 'newAuthSecret123456789';
        $this->actingAs($user, 'sanctum')->postJson('/api/v1/push/subscriptions', $body)
            ->assertOk()
            ->assertJsonPath('data.devices', 1);

        $this->assertDatabaseCount('push_subscriptions', 1);
        $subscription = PushSubscription::first();
        $this->assertSame($user->id, $subscription->user_id);
        $this->assertSame('newAuthSecret123456789', $subscription->auth);
        $this->assertStringContainsString('Android', $subscription->user_agent);
    }

    public function test_subscription_is_validated(): void
    {
        $user = $this->brtUser();
        $this->actingAs($user, 'sanctum');

        $this->postJson('/api/v1/push/subscriptions', [])->assertUnprocessable()
            ->assertJsonValidationErrors(['endpoint', 'keys']);
        $this->postJson('/api/v1/push/subscriptions', $this->body('http://fcm.googleapis.com/fcm/send/x'))
            ->assertUnprocessable()->assertJsonValidationErrors(['endpoint']);
        // Not a push service: the server would POST there (SSRF)
        $this->postJson('/api/v1/push/subscriptions', $this->body('https://169.254.169.254/latest/meta-data'))
            ->assertUnprocessable()->assertJsonValidationErrors(['endpoint']);
        $this->postJson('/api/v1/push/subscriptions', $this->body('https://fcm.googleapis.com.evil.com/x'))
            ->assertUnprocessable()->assertJsonValidationErrors(['endpoint']);
        $this->postJson('/api/v1/push/subscriptions', ['endpoint' => self::ENDPOINT, 'keys' => ['p256dh' => 'x y']])
            ->assertUnprocessable()->assertJsonValidationErrors(['keys.p256dh', 'keys.auth']);

        // Other push services are accepted
        $this->postJson('/api/v1/push/subscriptions', $this->body('https://updates.push.services.mozilla.com/wpush/v2/abc'))
            ->assertCreated();
        $this->postJson('/api/v1/push/subscriptions', $this->body('https://web.push.apple.com/QAbc'))
            ->assertCreated();

        $this->assertDatabaseCount('push_subscriptions', 2);
    }

    public function test_user_can_only_remove_own_subscription(): void
    {
        $owner = $this->brtUser();
        $other = $this->brtUser();
        $this->subscribe($owner, self::ENDPOINT);

        $this->actingAs($other, 'sanctum')
            ->deleteJson('/api/v1/push/subscriptions', ['endpoint' => self::ENDPOINT])
            ->assertNotFound();
        $this->assertDatabaseHas('push_subscriptions', ['endpoint' => self::ENDPOINT, 'user_id' => $owner->id]);

        $this->actingAs($owner, 'sanctum')
            ->deleteJson('/api/v1/push/subscriptions', ['endpoint' => self::ENDPOINT])
            ->assertNoContent();
        $this->assertDatabaseCount('push_subscriptions', 0);

        $this->actingAs($owner, 'sanctum')
            ->deleteJson('/api/v1/push/subscriptions', [])
            ->assertUnprocessable();
    }

    public function test_browser_moves_to_the_account_logged_in_now(): void
    {
        $first = $this->brtUser();
        $second = $this->brtUser();
        $this->subscribe($first, self::ENDPOINT);

        $this->actingAs($second, 'sanctum')
            ->postJson('/api/v1/push/subscriptions', $this->body())
            ->assertOk();

        // The device now only notifies the account that is using it
        $this->assertDatabaseCount('push_subscriptions', 1);
        $this->assertDatabaseHas('push_subscriptions', ['endpoint' => self::ENDPOINT, 'user_id' => $second->id]);
    }

    public function test_test_notification_goes_only_to_own_devices(): void
    {
        $user = $this->brtUser();
        $other = $this->brtUser();

        $this->actingAs($user, 'sanctum')->postJson('/api/v1/push/test')->assertUnprocessable();

        $this->subscribe($user);
        $this->subscribe($other);

        $this->actingAs($user, 'sanctum')->postJson('/api/v1/push/test')
            ->assertOk()
            ->assertJsonPath('data.sent', 1);

        $this->assertCount(1, $this->push->sent);
        $this->assertSame($user->id, $this->push->sent[0]['user_id']);
        $this->assertSame('Teste do VaultOS', $this->push->sent[0]['message']['title']);
        $this->assertNotNull(PushSubscription::forUser($user->id)->first()->last_used_at);
    }

    public function test_test_notification_without_vapid_keys_says_so(): void
    {
        $user = $this->brtUser();
        $this->subscribe($user);
        $this->push->configured = false;

        $this->actingAs($user, 'sanctum')->postJson('/api/v1/push/test')->assertStatus(503);
        $this->assertSame([], $this->push->sent);
    }
}
