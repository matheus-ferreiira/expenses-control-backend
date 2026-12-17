<?php

namespace App\Domains\Notifications\Requests;

use App\Domains\Notifications\Services\NotificationPreferences;
use App\Http\Requests\BaseFormRequest;

class UpdateNotificationPreferencesRequest extends BaseFormRequest
{
    public function rules(): array
    {
        return NotificationPreferences::rules();
    }
}
