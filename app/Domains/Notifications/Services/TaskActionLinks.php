<?php

namespace App\Domains\Notifications\Services;

use App\Domains\Tasks\Models\Task;
use Illuminate\Support\Facades\URL;

/**
 * Signed links behind the notification buttons ("Concluir", "Adiar 1h"). The service worker has no
 * session token, so the link itself carries the authorization: task, owner and expiry, signed with
 * APP_KEY. The signature covers path + query only (`signed:relative`), so a proxy rewriting the
 * scheme or host does not break it.
 */
final class TaskActionLinks
{
    public const COMPLETE_ROUTE = 'push.tasks.complete';

    public const SNOOZE_ROUTE = 'push.tasks.snooze';

    /** @return array{complete: string, snooze: string} */
    public function for(Task $task): array
    {
        return [
            'complete' => $this->signed(self::COMPLETE_ROUTE, $task),
            'snooze' => $this->signed(self::SNOOZE_ROUTE, $task),
        ];
    }

    public function signed(string $route, Task $task, ?int $ttlHours = null): string
    {
        $path = URL::temporarySignedRoute(
            $route,
            now()->addHours($ttlHours ?? (int) config('push.action_link_ttl_hours', 24)),
            ['taskId' => $task->id, 'user' => $task->user_id],
            absolute: false,
        );

        return rtrim((string) config('push.action_base_url'), '/').$path;
    }
}
