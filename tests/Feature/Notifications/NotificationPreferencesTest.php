<?php

namespace Tests\Feature\Notifications;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class NotificationPreferencesTest extends TestCase
{
    use RefreshDatabase, UsesFakePush;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFakePush();
    }

    public function test_defaults_are_returned_when_nothing_was_saved(): void
    {
        $this->getJson('/api/v1/notifications/preferences')->assertUnauthorized();

        $user = $this->brtUser();
        $this->subscribe($user);

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/notifications/preferences')
            ->assertOk()
            ->assertJsonPath('data.devices', 1)
            ->assertJsonPath('data.configured', true)
            ->assertExactJson([
                'success' => true,
                'message' => '',
                'data' => [
                    'devices' => 1,
                    'configured' => true,
                    'preferences' => [
                        'tasks' => true,
                        'events' => true,
                        'events_minutes_before' => 15,
                        'evening_review' => true,
                        'evening_review_time' => '21:00',
                        'weekly_review' => true,
                        'weekly_review_day' => 0,
                        'weekly_review_time' => '18:00',
                        'morning_summary' => false,
                        'morning_summary_time' => '07:30',
                    ],
                ],
            ]);
    }

    public function test_partial_update_is_saved_in_user_settings_without_touching_other_keys(): void
    {
        $user = $this->brtUser(['settings' => ['modules' => ['prices' => false]]]);

        $this->actingAs($user, 'sanctum')
            ->putJson('/api/v1/notifications/preferences', [
                'morning_summary' => true,
                'morning_summary_time' => '06:45',
                'events_minutes_before' => 30,
            ])
            ->assertOk()
            ->assertJsonPath('data.preferences.morning_summary', true)
            ->assertJsonPath('data.preferences.morning_summary_time', '06:45')
            ->assertJsonPath('data.preferences.events_minutes_before', 30)
            ->assertJsonPath('data.preferences.evening_review_time', '21:00');

        $settings = $user->fresh()->settings;
        $this->assertSame(['prices' => false], $settings['modules']);
        $this->assertTrue($settings['notifications']['morning_summary']);
        $this->assertSame('06:45', $settings['notifications']['morning_summary_time']);

        // The module toggles (PATCH auth/settings) keep the notification preferences
        $this->actingAs($user, 'sanctum')
            ->patchJson('/api/v1/auth/settings', ['settings' => ['modules' => ['prices' => true]]])
            ->assertOk();
        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/notifications/preferences')
            ->assertJsonPath('data.preferences.morning_summary_time', '06:45');
    }

    public function test_invalid_values_are_rejected(): void
    {
        $user = $this->brtUser();
        $this->actingAs($user, 'sanctum');

        foreach ([
            ['evening_review_time' => '25:00'],
            ['evening_review_time' => '21:00:00'],
            ['weekly_review_time' => '7h'],
            ['morning_summary_time' => ''],
            ['weekly_review_day' => 7],
            ['events_minutes_before' => 0],
            ['events_minutes_before' => 500],
            ['tasks' => 'talvez'],
        ] as $body) {
            $this->putJson('/api/v1/notifications/preferences', $body)
                ->assertUnprocessable()
                ->assertJsonValidationErrors(array_keys($body));
        }

        $this->assertNull($user->fresh()->settings);
    }

    public function test_preferences_are_per_user(): void
    {
        $user = $this->brtUser();
        $other = $this->brtUser();

        $this->actingAs($user, 'sanctum')
            ->putJson('/api/v1/notifications/preferences', ['tasks' => false])
            ->assertOk();

        $this->actingAs($other, 'sanctum')
            ->getJson('/api/v1/notifications/preferences')
            ->assertJsonPath('data.preferences.tasks', true)
            ->assertJsonPath('data.devices', 0);
    }
}
