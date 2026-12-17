<?php

namespace App\Domains\Notifications\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Log of reminders already sent. (user_id, kind, reference, scheduled_for) is unique: a reminder
 * is claimed with an insert before it goes out, so a second run never sends it again.
 */
class ReminderDelivery extends Model
{
    use HasUuids;

    public const KIND_TASK = 'task';

    public const KIND_EVENT = 'event';

    public const KIND_EVENING = 'evening_review';

    public const KIND_WEEKLY = 'weekly_review';

    public const KIND_MORNING = 'morning_summary';

    protected $fillable = ['user_id', 'kind', 'reference', 'scheduled_for', 'sent_at'];

    protected $casts = [
        'scheduled_for' => 'datetime',
        'sent_at' => 'datetime',
    ];
}
