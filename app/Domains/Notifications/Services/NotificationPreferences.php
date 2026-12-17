<?php

namespace App\Domains\Notifications\Services;

use App\Models\User;

/**
 * What the user wants to be reminded of. Stored in `users.settings.notifications` (same JSON as the
 * module toggles); missing keys fall back to the defaults below.
 */
final class NotificationPreferences
{
    public const SETTINGS_KEY = 'notifications';

    public const DEFAULTS = [
        'tasks' => true,
        'events' => true,
        'events_minutes_before' => 15,
        'evening_review' => true,
        'evening_review_time' => '21:00',
        'weekly_review' => true,
        // 0 = domingo … 6 = sábado (Carbon::dayOfWeek)
        'weekly_review_day' => 0,
        'weekly_review_time' => '18:00',
        'morning_summary' => false,
        'morning_summary_time' => '07:30',
    ];

    /** Validation for a partial update (PUT notifications/preferences). */
    public static function rules(): array
    {
        return [
            'tasks' => ['sometimes', 'boolean'],
            'events' => ['sometimes', 'boolean'],
            'events_minutes_before' => ['sometimes', 'integer', 'between:1,240'],
            'evening_review' => ['sometimes', 'boolean'],
            'evening_review_time' => ['sometimes', 'date_format:H:i'],
            'weekly_review' => ['sometimes', 'boolean'],
            'weekly_review_day' => ['sometimes', 'integer', 'between:0,6'],
            'weekly_review_time' => ['sometimes', 'date_format:H:i'],
            'morning_summary' => ['sometimes', 'boolean'],
            'morning_summary_time' => ['sometimes', 'date_format:H:i'],
        ];
    }

    /** @return array<string, bool|int|string> */
    public function for(User $user): array
    {
        $stored = $user->settings[self::SETTINGS_KEY] ?? [];

        return $this->normalize(array_merge(self::DEFAULTS, is_array($stored) ? array_intersect_key($stored, self::DEFAULTS) : []));
    }

    /**
     * @param  array<string, mixed>  $changes  already validated
     * @return array<string, bool|int|string>
     */
    public function update(User $user, array $changes): array
    {
        $preferences = $this->normalize(array_merge($this->for($user), array_intersect_key($changes, self::DEFAULTS)));

        $settings = $user->settings ?? [];
        $settings[self::SETTINGS_KEY] = $preferences;
        $user->forceFill(['settings' => $settings])->save();

        return $preferences;
    }

    /** @return array<string, bool|int|string> */
    private function normalize(array $preferences): array
    {
        foreach (self::DEFAULTS as $key => $default) {
            $preferences[$key] = match (true) {
                is_bool($default) => (bool) $preferences[$key],
                is_int($default) => (int) $preferences[$key],
                default => (string) $preferences[$key],
            };
        }

        return $preferences;
    }
}
