<?php

namespace App\Console\Commands;

use App\Domains\Notifications\Models\PushSubscription;
use App\Domains\Notifications\Services\PushNotifier;
use App\Domains\Notifications\Services\ReminderService;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

class SendReminders extends Command
{
    protected $signature = 'reminders:send';

    protected $description = 'Envia os lembretes do celular (tarefas, agenda, fechar o dia, revisão da semana, resumo da manhã) no fuso de cada usuário';

    public function handle(PushNotifier $notifier, ReminderService $reminders): int
    {
        if (! $notifier->isConfigured()) {
            $this->warn('Web push sem chaves VAPID (VAPID_PUBLIC_KEY/VAPID_PRIVATE_KEY): nada enviado.');

            return self::SUCCESS;
        }

        $now = CarbonImmutable::now();
        $sent = 0;
        $users = User::query()->whereIn('id', PushSubscription::query()->select('user_id'))->lazyById(100);
        foreach ($users as $user) {
            try {
                $sent += $reminders->sendDue($user, $now);
            } catch (Throwable $e) {
                // One user failing does not stop the others
                Log::warning('reminders:send failed', ['user' => $user->id, 'message' => $e->getMessage()]);
            }
        }

        $this->info("Lembretes enviados: {$sent}");

        return self::SUCCESS;
    }
}
