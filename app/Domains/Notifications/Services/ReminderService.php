<?php

namespace App\Domains\Notifications\Services;

use App\Domains\BankSync\Models\BankConnectionTransaction;
use App\Domains\Calendar\DTOs\CalendarOccurrence;
use App\Domains\Calendar\Services\CalendarOccurrences;
use App\Domains\Finance\Enums\TransactionStatus;
use App\Domains\Finance\Enums\TransactionType;
use App\Domains\Finance\Models\Transaction;
use App\Domains\Finance\Services\UserClock;
use App\Domains\Notifications\DTOs\Reminder;
use App\Domains\Notifications\Models\ReminderDelivery;
use App\Domains\Tasks\Enums\TaskStatus;
use App\Domains\Tasks\Models\Task;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Decides which reminders are due for a user right now (in the user's timezone) and sends each one
 * once. Runs every 5 minutes (`reminders:send`); anything up to `push.catch_up_minutes` late still
 * goes out, and `reminder_deliveries` guarantees nothing goes out twice. A module hidden in Settings
 * (tasks, calendar) sends nothing and is left out of the rituals.
 *
 * `url` is the app screen a tap opens: the task, the event, or Hoje with the ritual's assistant shortcut.
 */
final class ReminderService
{
    private const TASK_TTL = 3600;

    private const RITUAL_TTL = 3 * 3600;

    /** Upper bound per run, so a backlog never floods the phone */
    private const MAX_TASKS_PER_RUN = 10;

    public function __construct(
        private readonly PushNotifier $notifier,
        private readonly NotificationPreferences $preferences,
        private readonly TaskActionLinks $links,
    ) {}

    /** @return int Reminders delivered to at least one device */
    public function sendDue(User $user, CarbonInterface $now): int
    {
        $sent = 0;
        foreach ($this->dueReminders($user, $now) as $reminder) {
            if (! $this->claim($user, $reminder)) {
                continue;
            }
            if ($this->notifier->sendToUser($user->id, $reminder->message, $reminder->ttlSeconds) > 0) {
                ReminderDelivery::query()->where($this->key($user, $reminder))->update(['sent_at' => now()]);
                $sent++;
            } else {
                // No device took it (all failing or gone): free the slot so the next run retries
                // while the reminder is still inside the catch-up window.
                ReminderDelivery::query()->where($this->key($user, $reminder))->delete();
            }
        }

        return $sent;
    }

    /** @return list<Reminder> */
    public function dueReminders(User $user, CarbonInterface $now): array
    {
        $prefs = $this->preferences->for($user);
        $now = CarbonImmutable::instance($now)->utc();
        $local = $now->setTimezone(UserClock::timezone($user));
        $catchUp = (int) config('push.catch_up_minutes', 30);

        $reminders = [];
        if ($prefs['tasks'] && $user->moduleEnabled('tasks')) {
            array_push($reminders, ...$this->taskReminders($user, $local, $catchUp));
        }
        if ($prefs['events'] && $user->moduleEnabled('calendar')) {
            array_push($reminders, ...$this->eventReminders($user, $now, (int) $prefs['events_minutes_before']));
        }
        if ($prefs['morning_summary'] && ($at = $this->lastDaily($local, $prefs['morning_summary_time'], $catchUp))) {
            $reminders[] = $this->morningSummary($user, $at);
        }
        if ($prefs['evening_review'] && ($at = $this->lastDaily($local, $prefs['evening_review_time'], $catchUp))) {
            $reminders[] = $this->eveningReview($user, $at);
        }
        if ($prefs['weekly_review'] && ($at = $this->lastWeekly($local, (int) $prefs['weekly_review_day'], $prefs['weekly_review_time'], $catchUp))) {
            $reminders[] = $this->weeklyReview($user, $at);
        }

        return $reminders;
    }

    // Tarefas

    /**
     * Tasks with a due date AND time that just arrived. `due_date` holds the user's wall-clock time
     * (no timezone), so the window is compared in local time.
     *
     * @return list<Reminder>
     */
    private function taskReminders(User $user, CarbonImmutable $local, int $catchUp): array
    {
        $tasks = Task::forUser($user->id)
            ->pending()
            ->notArchived()
            ->where('has_due_time', true)
            ->where('due_date', '>', $local->subMinutes($catchUp)->format('Y-m-d H:i:s'))
            ->where('due_date', '<=', $local->format('Y-m-d H:i:s'))
            ->orderBy('due_date')
            ->limit(self::MAX_TASKS_PER_RUN)
            ->get();

        return $tasks->map(function (Task $task) use ($local) {
            $due = CarbonImmutable::parse($task->due_date->format('Y-m-d H:i:s'), $local->timezone);
            $links = $this->links->for($task);

            return new Reminder(
                kind: ReminderDelivery::KIND_TASK,
                reference: $task->id,
                scheduledFor: $due->utc(),
                message: [
                    'title' => $task->title,
                    'body' => 'Tarefa para as '.$due->format('H:i'),
                    'tag' => 'task-'.$task->id,
                    'url' => '/tasks?task='.$task->id,
                    'actions' => [
                        ['action' => 'complete', 'title' => 'Concluir', 'url' => $links['complete']],
                        ['action' => 'snooze', 'title' => 'Adiar 1h', 'url' => $links['snooze']],
                    ],
                ],
                ttlSeconds: self::TASK_TTL,
            );
        })->values()->all();
    }

    // Agenda

    /** @return list<Reminder> */
    private function eventReminders(User $user, CarbonImmutable $now, int $minutesBefore): array
    {
        $timezone = UserClock::timezone($user);

        return $this->eventsStartingBetween($user, $now, $now->addMinutes($minutesBefore))
            ->reject(fn (CalendarOccurrence $occurrence) => $occurrence->isAllDay)
            ->map(function (CalendarOccurrence $occurrence) use ($now, $timezone) {
                $start = $occurrence->start;
                $minutes = max(1, (int) ceil(($start->getTimestamp() - $now->getTimestamp()) / 60));
                $location = trim((string) $occurrence->event->location);

                return new Reminder(
                    kind: ReminderDelivery::KIND_EVENT,
                    reference: $occurrence->eventId,
                    scheduledFor: $start->utc(),
                    message: [
                        'title' => $occurrence->title,
                        'body' => 'Às '.$start->setTimezone($timezone)->format('H:i')." (em {$minutes} min)"
                            .($location !== '' ? ' · '.$location : ''),
                        'tag' => 'event-'.$occurrence->id,
                        'url' => '/calendar?event='.rawurlencode($occurrence->id),
                    ],
                    ttlSeconds: max(60, $start->getTimestamp() - $now->getTimestamp()),
                );
            })->values()->all();
    }

    /**
     * Occurrences (recurring series expanded by the Calendar domain) whose start falls in (from, to].
     *
     * @return Collection<int, CalendarOccurrence>
     */
    private function eventsStartingBetween(User $user, CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        return CalendarOccurrences::between($user, $from, $to)
            ->filter(fn (CalendarOccurrence $occurrence) => $occurrence->start->gt($from) && $occurrence->start->lte($to))
            ->values();
    }

    // Rituais

    private function morningSummary(User $user, CarbonImmutable $at): Reminder
    {
        $dayStart = $at->startOfDay();
        $tasks = $user->moduleEnabled('tasks')
            ? Task::forUser($user->id)->pending()->notArchived()->whereDate('due_date', $at->toDateString())->count()
            : 0;
        $occurrences = $user->moduleEnabled('calendar')
            ? CalendarOccurrences::between($user, $dayStart, $at->endOfDay())
            : collect();
        $firstTimed = $occurrences->first(fn (CalendarOccurrence $o) => ! $o->isAllDay && $o->start->gte($dayStart));

        $parts = [];
        if ($tasks > 0) {
            $parts[] = $this->plural($tasks, 'tarefa', 'tarefas');
        }
        if ($occurrences->isNotEmpty()) {
            $parts[] = $this->plural($occurrences->count(), 'evento', 'eventos')
                .($firstTimed ? ' (o primeiro às '.$firstTimed->start->setTimezone($at->timezone)->format('H:i').')' : '');
        }

        return $this->ritual(
            ReminderDelivery::KIND_MORNING,
            $at,
            'Bom dia',
            $parts ? 'Hoje: '.implode(' e ', $parts).'.' : 'Nada marcado para hoje.',
            '/dashboard',
        );
    }

    private function eveningReview(User $user, CarbonImmutable $at): Reminder
    {
        $today = $at->toDateString();
        $tasksOn = $user->moduleEnabled('tasks');

        $done = $tasksOn ? Task::forUser($user->id)
            ->where('status', TaskStatus::Completed->value)
            ->whereBetween('completed_at', [
                $at->startOfDay()->utc()->format('Y-m-d H:i:s'),
                $at->endOfDay()->utc()->format('Y-m-d H:i:s'),
            ])
            ->count() : 0;
        $open = $tasksOn
            ? Task::forUser($user->id)->pending()->notArchived()->whereDate('due_date', '<=', $today)->count()
            : 0;
        $toReview = BankConnectionTransaction::query()
            ->where('user_id', $user->id)
            ->where('review_status', BankConnectionTransaction::NEW)
            ->count();
        $bills = Transaction::forUser($user->id)
            ->where('type', TransactionType::Expense->value)
            ->where('status', TransactionStatus::Pending->value)
            ->whereNull('card_id')
            ->whereDate('transaction_date', $at->addDay()->toDateString())
            ->toBase()
            ->selectRaw('COUNT(*) as total, COALESCE(SUM(amount), 0) as amount')
            ->first();

        $lines = [];
        $tasks = [];
        if ($done > 0) {
            $tasks[] = $this->plural($done, 'tarefa feita', 'tarefas feitas');
        }
        if ($open > 0) {
            $tasks[] = $done > 0
                ? $this->plural($open, 'aberta', 'abertas')
                : $this->plural($open, 'tarefa aberta', 'tarefas abertas');
        }
        if ($tasks) {
            $lines[] = implode(', ', $tasks).'.';
        }
        if ($toReview > 0) {
            $lines[] = $this->plural($toReview, 'item do banco', 'itens do banco').' em A lançar.';
        }
        if ((int) ($bills->total ?? 0) > 0) {
            $lines[] = $this->plural((int) $bills->total, 'conta vence', 'contas vencem')
                .' amanhã (R$ '.number_format((float) $bills->amount, 2, ',', '.').').';
        }

        return $this->ritual(
            ReminderDelivery::KIND_EVENING,
            $at,
            'Fechar o dia',
            $lines ? implode(' ', $lines) : 'Tudo em dia. Bom descanso!',
            '/dashboard?ritual=evening',
        );
    }

    private function weeklyReview(User $user, CarbonImmutable $at): Reminder
    {
        $tasksOn = $user->moduleEnabled('tasks');
        $done = $tasksOn ? Task::forUser($user->id)
            ->where('status', TaskStatus::Completed->value)
            ->where('completed_at', '>=', $at->subDays(7)->utc()->format('Y-m-d H:i:s'))
            ->count() : 0;
        $next = $tasksOn ? Task::forUser($user->id)->pending()->notArchived()
            ->whereDate('due_date', '>', $at->toDateString())
            ->whereDate('due_date', '<=', $at->addDays(7)->toDateString())
            ->count() : 0;

        $lines = [];
        if ($done > 0) {
            $lines[] = $this->plural($done, 'tarefa feita', 'tarefas feitas').' na semana.';
        }
        if ($next > 0) {
            $lines[] = $this->plural($next, 'tarefa', 'tarefas').' para os próximos 7 dias.';
        }
        $lines[] = 'Bora planejar a próxima?';

        return $this->ritual(ReminderDelivery::KIND_WEEKLY, $at, 'Revisão da semana', implode(' ', $lines), '/dashboard?ritual=weekly');
    }

    private function ritual(string $kind, CarbonImmutable $at, string $title, string $body, string $url): Reminder
    {
        return new Reminder(
            kind: $kind,
            reference: $at->toDateString(),
            scheduledFor: $at->utc(),
            message: ['title' => $title, 'body' => $body, 'tag' => $kind, 'url' => $url],
            ttlSeconds: self::RITUAL_TTL,
        );
    }

    /** Today's (or yesterday's) moment at "H:i" in local time, when it passed less than `catchUp` minutes ago. */
    private function lastDaily(CarbonImmutable $local, string $time, int $catchUp): ?CarbonImmutable
    {
        $at = $local->setTimeFromTimeString($time)->startOfMinute();
        if ($at->gt($local)) {
            $at = $at->subDay();
        }

        return $at->diffInMinutes($local) < $catchUp ? $at : null;
    }

    /** This week's (or last week's) moment on `dayOfWeek` at "H:i", when it passed less than `catchUp` minutes ago. */
    private function lastWeekly(CarbonImmutable $local, int $dayOfWeek, string $time, int $catchUp): ?CarbonImmutable
    {
        $at = $local->subDays(($local->dayOfWeek - $dayOfWeek + 7) % 7)->setTimeFromTimeString($time)->startOfMinute();
        if ($at->gt($local)) {
            $at = $at->subWeek();
        }

        return $at->diffInMinutes($local) < $catchUp ? $at : null;
    }

    // Entrega única

    /** Atomic claim: only the run that inserts the row sends the reminder. */
    private function claim(User $user, Reminder $reminder): bool
    {
        return DB::table('reminder_deliveries')->insertOrIgnore([
            'id' => (string) Str::uuid(),
            ...$this->key($user, $reminder),
            'created_at' => now(),
            'updated_at' => now(),
        ]) === 1;
    }

    /** @return array{user_id: string, kind: string, reference: string, scheduled_for: string} */
    private function key(User $user, Reminder $reminder): array
    {
        return [
            'user_id' => $user->id,
            'kind' => $reminder->kind,
            'reference' => $reminder->reference,
            'scheduled_for' => $reminder->scheduledFor->utc()->format('Y-m-d H:i:s'),
        ];
    }

    private function plural(int $count, string $one, string $many): string
    {
        return $count.' '.($count === 1 ? $one : $many);
    }
}
