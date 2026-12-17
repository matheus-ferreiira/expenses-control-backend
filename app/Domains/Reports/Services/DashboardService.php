<?php

namespace App\Domains\Reports\Services;

use App\Domains\BankSync\Models\BankConnection;
use App\Domains\BankSync\Models\BankConnectionTransaction;
use App\Domains\Calendar\DTOs\CalendarOccurrence;
use App\Domains\Calendar\Services\CalendarOccurrences;
use App\Domains\Finance\Enums\TransactionType;
use App\Domains\Finance\Models\Transaction;
use App\Domains\Finance\Services\BankAccountService;
use App\Domains\Finance\Services\FinanceReportService;
use App\Domains\Finance\Services\FinancialEffects;
use App\Domains\Finance\Services\UserClock;
use App\Domains\Habits\Models\Habit;
use App\Domains\Habits\Services\HabitService;
use App\Domains\Tasks\Enums\RecurrenceType;
use App\Domains\Tasks\Enums\TaskStatus;
use App\Domains\Tasks\Models\Task;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Hoje: everything the home screen shows, ready to render and computed in the user's timezone
 * (the server runs in UTC, so "today" and event times always go through UserClock).
 * Money is in cents; the finance numbers come from the Finance services, never recomputed here.
 */
final class DashboardService
{
    /** Bills due up to this many days ahead (overdue ones always count: they are still owed). */
    public const BILLS_DAYS = 7;

    /** Overdue tasks listed in full; the count covers all of them. */
    private const OVERDUE_LIMIT = 20;

    public function __construct(
        private readonly BankAccountService $accounts,
        private readonly FinanceReportService $reports,
        private readonly HabitService $habits,
    ) {}

    public function getDashboard(User $user): array
    {
        $timezone = UserClock::timezone($user);
        $today = UserClock::today($user);
        $now = CarbonImmutable::now($timezone);
        $dayStart = CarbonImmutable::parse($today, $timezone)->startOfDay();
        $dayEnd = $dayStart->addDay();

        $tasks = $this->tasks($user, $today);
        $agenda = $this->agenda($user, $dayStart, $dayEnd, $now, $tasks['timed']);

        return [
            'date' => [
                'today' => $today,
                'tomorrow' => $dayEnd->toDateString(),
                'weekday' => $dayStart->isoWeekday(),
                'weekday_name' => $dayStart->locale('pt_BR')->dayName,
                'now' => $now->format('H:i'),
                'timezone' => $timezone,
            ],
            'tasks' => $tasks['payload'],
            'agenda' => $agenda,
            'bills' => $this->bills($user, $today),
            'finance' => $this->finance($user, $dayStart),
            'bank_review' => $this->bankReview($user),
            'habits' => $this->moduleEnabled($user, 'habits', false) ? $this->habitsToday($user) : null,
        ];
    }

    /**
     * Overdue = still open and due before today. Today = due today (done ones included, so a ticked
     * task stays visible as done), split by whether it has a time. Nothing while Tarefas is hidden.
     *
     * @return array{payload: array, timed: Collection<int, Task>}
     */
    private function tasks(User $user, string $today): array
    {
        $base = Task::forUser($user->id)->notArchived()->whereNotNull('due_date')
            ->when(! $this->moduleEnabled($user, 'tasks', true), fn ($query) => $query->whereRaw('1 = 0'));

        $overdue = (clone $base)->pending()->whereDate('due_date', '<', $today);
        $overdueCount = (clone $overdue)->count();
        $overdueItems = $overdue->orderByDesc('due_date')->orderBy('position')->limit(self::OVERDUE_LIMIT)->get();

        $todayTasks = (clone $base)->whereDate('due_date', $today)
            ->where('status', '!=', TaskStatus::Cancelled->value)
            ->orderBy('due_date')->orderBy('position')
            ->get();
        [$timed, $untimed] = $todayTasks->partition(fn (Task $task) => (bool) $task->has_due_time);
        // Open tasks first, the most urgent on top; done ones go to the end
        $untimed = $untimed->sortBy(fn (Task $task) => [
            $this->isDone($task) ? 1 : 0,
            -($task->priority?->numericValue() ?? 0),
            $task->position ?? 0,
        ])->values();
        $done = $todayTasks->filter(fn (Task $task) => $this->isDone($task))->count();

        return [
            'payload' => [
                'overdue' => $overdueItems->map(fn (Task $task) => $this->taskItem($task))->values()->all(),
                'today_with_time' => $timed->values()->map(fn (Task $task) => $this->taskItem($task))->all(),
                'today_without_time' => $untimed->map(fn (Task $task) => $this->taskItem($task))->all(),
                'counts' => [
                    'overdue' => $overdueCount,
                    'today' => $todayTasks->count(),
                    'today_done' => $done,
                    'today_open' => $todayTasks->count() - $done,
                ],
            ],
            'timed' => $timed->values(),
        ];
    }

    private function taskItem(Task $task): array
    {
        return [
            'id' => $task->id,
            'title' => $task->title,
            'priority' => $task->priority?->value,
            'status' => $task->status?->value,
            'is_done' => $this->isDone($task),
            // due_date keeps the user's wall-clock time, as the Tasks module writes it
            'due_date' => $task->due_date->toDateString(),
            'due_time' => $task->has_due_time ? $task->due_date->format('H:i') : null,
            'is_recurring' => $task->recurrence_type !== null && $task->recurrence_type !== RecurrenceType::None,
        ];
    }

    private function isDone(Task $task): bool
    {
        return $task->status === TaskStatus::Completed;
    }

    /**
     * Today's timeline: calendar events of the day (all-day ones first) and tasks with a time,
     * by time. "next" is what is happening now or comes next.
     *
     * @param  Collection<int, Task>  $timedTasks
     */
    private function agenda(User $user, CarbonImmutable $dayStart, CarbonImmutable $dayEnd, CarbonImmutable $now, Collection $timedTasks): array
    {
        $timezone = $dayStart->getTimezone();
        $today = $dayStart->toDateString();
        $occurrences = $this->moduleEnabled($user, 'calendar', true)
            ? $this->occurrencesBetween($user, $dayStart, $dayEnd)
            : collect();

        $items = [];
        foreach ($occurrences as $occurrence) {
            $start = $occurrence->start->setTimezone($timezone);
            $end = $occurrence->end->setTimezone($timezone);
            $allDay = $occurrence->isAllDay;
            $startedBefore = ! $allDay && $occurrence->startDay < $today;
            $items[] = [
                'type' => 'event',
                // A repetition of a series is "{series id}:{date}"; event_id is the row to open
                'id' => $occurrence->id,
                'event_id' => $occurrence->eventId,
                'title' => $occurrence->title,
                'time' => $allDay || $startedBefore ? null : $start->format('H:i'),
                'end_time' => ! $allDay && $occurrence->endDay === $today && $end->gt($start) ? $end->format('H:i') : null,
                'all_day' => $allDay,
                'started_before' => $startedBefore,
                'is_done' => false,
                'color' => $occurrence->event->color,
                'location' => $occurrence->event->location,
                'priority' => null,
                'starts_at' => $start->toIso8601String(),
                'ends_at' => $end->toIso8601String(),
            ];
        }
        foreach ($timedTasks as $task) {
            $at = CarbonImmutable::parse($task->due_date->format('Y-m-d H:i:s'), $timezone);
            $items[] = [
                'type' => 'task',
                'id' => $task->id,
                'event_id' => null,
                'title' => $task->title,
                'time' => $at->format('H:i'),
                'end_time' => null,
                'all_day' => false,
                'started_before' => false,
                'is_done' => $this->isDone($task),
                'color' => null,
                'location' => null,
                'priority' => $task->priority?->value,
                'starts_at' => $at->toIso8601String(),
                'ends_at' => $at->toIso8601String(),
            ];
        }

        // All-day and already-running events first, then by time; events before tasks at the same time
        usort($items, fn (array $a, array $b) => [$a['time'] !== null, $a['time'] ?? '', $a['type'] === 'task'] <=> [$b['time'] !== null, $b['time'] ?? '', $b['type'] === 'task']);

        return [
            'items' => $items,
            'next' => $this->next($items, $now),
            'events_count' => $occurrences->count(),
        ];
    }

    /** The event happening now, or the first event or open task still ahead today. */
    private function next(array $items, CarbonImmutable $now): ?array
    {
        foreach ($items as $item) {
            if ($item['all_day'] || $item['is_done']) {
                continue;
            }
            $start = CarbonImmutable::parse($item['starts_at']);
            $end = CarbonImmutable::parse($item['ends_at']);
            if ($item['type'] === 'event' && $start->lte($now) && $end->gt($now)) {
                return $item + ['in_progress' => true];
            }
            if ($start->gte($now->startOfMinute())) {
                return $item + ['in_progress' => false];
            }
        }

        return null;
    }

    /**
     * Calendar occurrences that touch the user's day [$from, $to): single events once, each repetition
     * of a recurring series once, all-day events by their local date (Calendar's expansion).
     *
     * @return Collection<int, CalendarOccurrence>
     */
    private function occurrencesBetween(User $user, CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        return CalendarOccurrences::between($user, $from, $to->subMicrosecond());
    }

    /**
     * What to pay up to BILLS_DAYS ahead: expense forecasts on accounts and card statements, overdue
     * ones included. Card charges are left out: they are paid through the statement.
     */
    private function bills(User $user, string $today): array
    {
        $until = CarbonImmutable::parse($today)->addDays(self::BILLS_DAYS)->toDateString();
        $items = [];

        $forecasts = Transaction::forUser($user->id)->pending()
            ->where('type', TransactionType::Expense->value)
            ->whereNull('card_id')
            ->whereNotNull('account_id')
            ->where('transaction_date', '<=', $until)
            // Same exclusion as the balances: a conflicting record is not owed money
            ->whereRaw("COALESCE(reconciliation_status, '') <> 'conflict'")
            ->with('account:id,name')
            ->orderBy('transaction_date')
            ->get();
        foreach ($forecasts as $transaction) {
            $items[] = $this->billItem(
                kind: 'forecast',
                id: $transaction->id,
                title: $transaction->description,
                dueOn: $transaction->transaction_date->toDateString(),
                cents: FinancialEffects::cents((string) $transaction->amount),
                today: $today,
                extra: ['account_name' => $transaction->account?->name, 'card_id' => null, 'cycle' => null],
            );
        }

        foreach ($this->accounts->cardStatementsDue($user, $until)['items'] as $statement) {
            $items[] = $this->billItem(
                kind: 'card_statement',
                id: $statement['card_id'].':'.$statement['cycle'],
                title: 'Fatura '.$statement['card_name'],
                dueOn: $statement['due_on'],
                cents: $statement['remaining_cents'],
                today: $today,
                extra: ['account_name' => null, 'card_id' => $statement['card_id'], 'cycle' => $statement['cycle']],
            );
        }

        usort($items, fn (array $a, array $b) => [$a['due_on'], $a['kind']] <=> [$b['due_on'], $b['kind']]);

        return [
            'until' => $until,
            'items' => $items,
            'count' => count($items),
            'total_cents' => array_sum(array_column($items, 'amount_cents')),
            'overdue_count' => count(array_filter($items, fn (array $item) => $item['overdue'])),
        ];
    }

    private function billItem(string $kind, string $id, string $title, string $dueOn, int $cents, string $today, array $extra): array
    {
        return [
            'kind' => $kind,
            'id' => $id,
            'title' => $title,
            'due_on' => $dueOn,
            'days_until' => (int) CarbonImmutable::parse($today)->diffInDays(CarbonImmutable::parse($dueOn), false),
            'overdue' => $dueOn < $today,
            'amount_cents' => $cents,
            ...$extra,
        ];
    }

    /** "Nas contas" (reserves apart, as on the Visão Geral) and the month so far. */
    private function finance(User $user, CarbonImmutable $today): array
    {
        $balance = $this->accounts->getConsolidatedBalance($user);
        $month = $this->reports->getMonthlySummary($user, $today->year, $today->month);
        $income = $this->cents($month['income']);
        $expenses = $this->cents($month['expenses']);

        return [
            'available_cents' => $this->cents($balance['total']),
            'reserve_cents' => $this->cents($balance['reserve']),
            'month' => [
                'year' => $today->year,
                'month' => $today->month,
                'income_cents' => $income,
                'expenses_cents' => $expenses,
                // "Sobra até hoje" on the Visão Geral: what came in minus what went out
                'leftover_cents' => $income - $expenses,
                'reserved_cents' => $this->cents($month['reserved']),
            ],
        ];
    }

    private function cents(float|int|string|null $amount): int
    {
        return (int) round((float) $amount * 100);
    }

    /** Bank transactions waiting in "A lançar" and when the bank last refreshed its data. */
    private function bankReview(User $user): array
    {
        $lastUpdate = BankConnection::forUser($user->id)->max('provider_updated_at');

        return [
            'to_review_count' => BankConnectionTransaction::where('user_id', $user->id)
                ->where('review_status', BankConnectionTransaction::NEW)
                ->count(),
            'connections_count' => BankConnection::forUser($user->id)->count(),
            'last_updated_at' => $lastUpdate ? CarbonImmutable::parse($lastUpdate, 'UTC')->toIso8601String() : null,
        ];
    }

    /**
     * Modules are switched in settings.modules; without a choice the default applies (the same ones as
     * the frontend's constants/modules.ts). A hidden module does not show up on Hoje either.
     */
    private function moduleEnabled(User $user, string $module, bool $default): bool
    {
        $choice = $user->settings['modules'][$module] ?? null;

        return is_bool($choice) ? $choice : $default;
    }

    private function habitsToday(User $user): array
    {
        $items = $this->habits->getTodayHabits($user)->map(function (Habit $habit) {
            $progress = $habit->scheduleProgress();

            return [
                'id' => $habit->id,
                'name' => $habit->name,
                'color' => $habit->color,
                'icon' => $habit->icon,
                'done_today' => $progress['done_today'],
                'current_streak' => $progress['current_streak'],
                // day, week or month: what the streak counts, by the habit's schedule
                'streak_unit' => $progress['streak_unit'],
            ];
        })->values();

        return [
            'items' => $items->all(),
            'total' => $items->count(),
            'done' => $items->where('done_today', true)->count(),
        ];
    }
}
