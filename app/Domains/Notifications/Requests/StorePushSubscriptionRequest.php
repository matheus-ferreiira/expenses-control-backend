<?php

namespace App\Domains\Notifications\Requests;

use App\Http\Requests\BaseFormRequest;
use Closure;
use Illuminate\Support\Str;

/** Body = `PushSubscription.toJSON()` from the browser: { endpoint, keys: { p256dh, auth } }. */
class StorePushSubscriptionRequest extends BaseFormRequest
{
    public function rules(): array
    {
        return [
            'endpoint' => ['required', 'string', 'max:500', 'url:https', $this->knownPushService(...)],
            'keys' => ['required', 'array'],
            'keys.p256dh' => ['required', 'string', 'max:255', 'regex:/^[A-Za-z0-9_\-=+\/]+$/'],
            'keys.auth' => ['required', 'string', 'max:255', 'regex:/^[A-Za-z0-9_\-=+\/]+$/'],
        ];
    }

    /** The server POSTs to this address, so it must belong to a real push service (no SSRF). */
    private function knownPushService(string $attribute, mixed $value, Closure $fail): void
    {
        $host = strtolower((string) parse_url((string) $value, PHP_URL_HOST));
        foreach (config('push.allowed_endpoint_hosts', []) as $allowed) {
            if (str_starts_with($allowed, '.') ? Str::endsWith($host, $allowed) : $host === $allowed) {
                return;
            }
        }

        $fail('Serviço de notificação desconhecido.');
    }
}
