<?php

namespace App\Domains\Notifications\Controllers;

use App\Domains\Notifications\Contracts\PushSender;
use App\Domains\Notifications\Models\PushSubscription;
use App\Domains\Notifications\Requests\UpdateNotificationPreferencesRequest;
use App\Domains\Notifications\Services\NotificationPreferences;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class NotificationPreferencesController extends Controller
{
    public function __construct(
        private readonly NotificationPreferences $preferences,
        private readonly PushSender $sender,
    ) {}

    public function show(Request $request): JsonResponse
    {
        $user = $request->user();

        return $this->success($this->payload($user, $this->preferences->for($user)));
    }

    public function update(UpdateNotificationPreferencesRequest $request): JsonResponse
    {
        $user = $request->user();
        $preferences = $this->preferences->update($user, $request->validated());

        return $this->success($this->payload($user, $preferences), 'Preferências salvas');
    }

    private function payload(User $user, array $preferences): array
    {
        return [
            'preferences' => $preferences,
            'devices' => PushSubscription::forUser($user->id)->count(),
            'configured' => $this->sender->isConfigured(),
        ];
    }
}
