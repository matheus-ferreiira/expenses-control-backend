<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, HasUuids, Notifiable, SoftDeletes;

    protected $fillable = [
        'name',
        'email',
        'password',
        'avatar',
        'google_id',
        'locale',
        'timezone',
        'settings',
        'email_verified_at',
        'current_streak',
        'last_transaction_date',
    ];

    protected $hidden = ['password', 'remember_token'];

    protected $casts = [
        'email_verified_at' => 'datetime',
        'password' => 'hashed',
        'settings' => 'array',
        'deleted_at' => 'datetime',
        'current_streak' => 'integer',
        'last_transaction_date' => 'date',
    ];

    /** Modules the user can hide in Settings, with their default (the same as the frontend's constants/modules.ts). */
    public const MODULE_DEFAULTS = [
        'calendar' => true,
        'tasks' => true,
        'purchases' => true,
        'prices' => false,
        'habits' => false,
        'notes' => false,
        'bookmarks' => false,
    ];

    /**
     * The choice saved in settings.modules wins; without one, the default applies. A hidden module stays out
     * of Hoje and of the reminders.
     */
    public function moduleEnabled(string $module): bool
    {
        $choice = $this->settings['modules'][$module] ?? null;

        return is_bool($choice) ? $choice : (self::MODULE_DEFAULTS[$module] ?? true);
    }
}
