<?php

namespace App\Domains\Notifications\Controllers;

use App\Domains\Notifications\Contracts\PushSender;
use App\Domains\Notifications\Models\PushSubscription;
use App\Domains\Notifications\Requests\StorePushSubscriptionRequest;
use App\Domains\Notifications\Services\PushNotifier;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class PushSubscriptionController extends Controller
{
    public function __construct(
        private readonly PushSender $sender,
        private readonly PushNotifier $notifier,
    ) {}

    /** VAPID public key the browser needs to subscribe. */
    public function publicKey(): JsonResponse
    {
        return $this->success([
            'public_key' => $this->sender->publicKey(),
            'configured' => $this->sender->isConfigured(),
        ]);
    }

    /**
     * Saves this browser's subscription. The endpoint identifies the browser: if another account used
     * it before on the same device, it moves to the account that is logged in now.
     */
    public function store(StorePushSubscriptionRequest $request): JsonResponse
    {
        $data = $request->validated();
        $userId = $request->user()->id;

        $subscription = PushSubscription::updateOrCreate(
            ['endpoint' => $data['endpoint']],
            [
                'user_id' => $userId,
                'p256dh' => $data['keys']['p256dh'],
                'auth' => $data['keys']['auth'],
                'user_agent' => Str::limit((string) $request->userAgent(), 250, '') ?: null,
            ],
        );

        $payload = [
            'id' => $subscription->id,
            'devices' => PushSubscription::forUser($userId)->count(),
        ];

        return $subscription->wasRecentlyCreated
            ? $this->created($payload, 'Notificações ligadas neste aparelho')
            : $this->success($payload, 'Notificações ligadas neste aparelho');
    }

    /** Turns notifications off for one browser (own subscriptions only). */
    public function destroy(Request $request): JsonResponse
    {
        $validated = $request->validate(['endpoint' => ['required', 'string', 'max:500']]);

        $deleted = PushSubscription::forUser($request->user()->id)
            ->where('endpoint', $validated['endpoint'])
            ->delete();

        return $deleted > 0 ? $this->noContent() : $this->notFound('Aparelho não encontrado.');
    }

    /** Sends a test notification to every device of the user. */
    public function test(Request $request): JsonResponse
    {
        if (! $this->notifier->isConfigured()) {
            return $this->error('As notificações ainda não foram configuradas no servidor.', 503);
        }

        $userId = $request->user()->id;
        $devices = PushSubscription::forUser($userId)->count();
        if ($devices === 0) {
            return $this->error('Nenhum aparelho com notificações ligadas.', 422);
        }

        $sent = $this->notifier->sendToUser($userId, [
            'title' => 'Teste do VaultOS',
            'body' => 'Pronto! Seus lembretes vão chegar assim.',
            'tag' => 'test',
            'url' => '/settings',
        ], 600);

        return $this->success(
            ['sent' => $sent, 'devices' => PushSubscription::forUser($userId)->count()],
            $sent > 0 ? 'Notificação enviada' : 'Não chegou em nenhum aparelho',
        );
    }
}
