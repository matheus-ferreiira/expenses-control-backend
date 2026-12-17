<?php

namespace App\Domains\Assistant\Services;

use App\Domains\Assistant\Models\Conversation;
use App\Domains\Assistant\Models\Message;
use App\Domains\Calendar\DTOs\CalendarOccurrence;
use App\Domains\Calendar\Services\CalendarOccurrences;
use App\Domains\Finance\Services\UserClock;
use App\Domains\Habits\Models\Habit;
use App\Domains\Tasks\Enums\TaskStatus;
use App\Domains\Tasks\Models\Task;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class AssistantService
{
    public function __construct(
        private readonly OpenAiPlanner $planner,
        private readonly AssistantActions $actions,
        private readonly AssistantFinanceContext $finance,
    ) {}

    public function context(User $user, string $date): array
    {
        $timezone = UserClock::timezone($user);
        $today = CarbonImmutable::parse(UserClock::today($user), $timezone);
        $start = CarbonImmutable::parse($date, $timezone)->startOfDay();
        $end = $start->addDays(13)->endOfDay();
        $tasks = Task::forUser($user->id)->notArchived()->pending()
            ->where(fn ($q) => $q->whereNull('due_date')->orWhere('due_date', '<=', $end->format('Y-m-d H:i:s')))
            ->orderByRaw('due_date IS NULL')->orderBy('due_date')->orderBy('id')->limit(101)->get();
        // Done since yesterday, for "Fechar o dia" and to reopen by mistake. The Tasks screen may complete a
        // task without completed_at, so the last update stands in for it.
        $doneAt = 'COALESCE(completed_at, updated_at)';
        $done = Task::forUser($user->id)->notArchived()->where('status', TaskStatus::Completed->value)
            ->whereRaw("$doneAt >= ?", [$today->subDay()->utc()->format('Y-m-d H:i:s')])
            ->orderByRaw("$doneAt DESC")->orderBy('id')->limit(31)->get();
        $logsFrom = $today->subDays(6)->toDateString();
        $habits = Habit::forUser($user->id)->active()
            ->with(['logs' => fn ($q) => $q->where('completed_date', '>=', $logsFrom)->orderBy('completed_date')])
            ->orderBy('name')->orderBy('id')->limit(101)->get();
        // One item per repetition, as the Agenda shows them.
        $events = CalendarOccurrences::between($user, $start, $end);
        $fields = fn ($model, $entity) => array_map(
            fn ($value) => is_string($value) ? Str::limit($value, 350) : $value,
            $this->actions->snapshot($model, $entity, $timezone),
        );
        $pack = fn ($items, $entity, ?callable $extra = null) => $items->take(100)->map(fn ($model) => [
            'id' => $model->id,
            ...$fields($model, $entity),
            ...($extra ? $extra($model) : []),
        ])->all();

        return [
            'now' => now($timezone)->toIso8601String(), 'timezone' => $timezone,
            'today' => $today->toDateString(),
            'selected_date' => $date, 'window_end' => $end->toDateString(),
            'limits' => 'Até 100 itens por módulo. Tarefas pendentes sem data e até o fim da janela (inclui atrasadas); '
                .'até 30 tarefas concluídas desde ontem; hábitos ativos com as marcações dos últimos 7 dias; '
                .'eventos dos próximos 14 dias a partir da data selecionada; finanças: resumo somente leitura a partir de hoje.',
            'truncated' => [
                'tasks' => $tasks->count() > 100, 'completed_tasks' => $done->count() > 30,
                'habits' => $habits->count() > 100, 'events' => $events->count() > 100,
            ],
            'tasks' => $pack($tasks, 'task'),
            'completed_tasks' => $done->take(30)->map(fn (Task $task) => [
                'id' => $task->id, 'title' => Str::limit($task->title, 350),
                'due_date' => $task->due_date?->format('Y-m-d'),
                'completed_at' => ($task->completed_at ?? $task->updated_at)?->copy()->setTimezone($timezone)->format('Y-m-d H:i'),
            ])->values()->all(),
            'habits' => $pack($habits, 'habit', fn (Habit $habit) => [
                'logged_last_7_days' => $habit->logs->map(fn ($log) => $log->completed_date->format('Y-m-d'))->values()->all(),
            ]),
            'events' => $events->take(100)->map(fn (CalendarOccurrence $occurrence) => [
                'id' => $occurrence->eventId,
                ...$fields($occurrence->event, 'event'),
                'start_date' => $occurrence->start->setTimezone($timezone)->format('Y-m-d\TH:i'),
                'end_date' => $occurrence->end->setTimezone($timezone)->format('Y-m-d\TH:i'),
                'is_recurring' => $occurrence->isRecurring,
            ])->values()->all(),
            'finance' => config('assistant.finance_context', true)
                ? $this->finance->summary($user)
                : ['available' => false, 'note' => 'Resumo financeiro desativado neste servidor.'],
        ];
    }

    public function send(User $user, Conversation $conversation, array $input): Message
    {
        return $this->exclusive($user, function () use ($user, $conversation, $input) {
            $existing = $conversation->messages()->where('request_id', $input['request_id'])->where('role', 'assistant')->first();
            if ($existing) {
                $original = $conversation->messages()->where('request_id', $input['request_id'])->where('role', 'user')->first();
                abort_unless($original?->content === $input['message'], 409, 'Esta mensagem já foi enviada com outro conteúdo.');

                return $existing;
            }
            abort_unless(config('assistant.api_key'), 503, 'O assistente ainda não foi configurado no servidor.');
            abort_if($conversation->messages()->count() >= 200, 422, 'Esta conversa chegou ao limite. Comece uma nova conversa.');
            $key = 'assistant:daily:'.$user->id.':'.UserClock::today($user);
            abort_if(RateLimiter::tooManyAttempts($key, max(1, config('assistant.daily_requests'))), 429,
                'Você atingiu o limite diário do assistente. Tente novamente amanhã.');
            RateLimiter::hit($key, 86400);

            $history = $conversation->messages()->orderByDesc('created_at')->orderByDesc('id')->limit(20)->get()->reverse()
                ->map(fn (Message $message) => [
                    'role' => $message->role,
                    'content' => $message->role === 'user' ? $message->content : json_encode([
                        'message' => $message->content, 'status' => $message->status,
                        'actions' => $message->actions, 'results' => $message->results,
                    ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                ])->values()->all();
            $result = $this->planner->respond($this->context($user, $input['date']), $history, $input['message']);
            $actions = $this->actions->prepare($user, $result['actions']);

            return DB::transaction(function () use ($conversation, $input, $result, $actions) {
                $conversation->messages()->where('status', 'pending')->update(['status' => 'superseded']);
                $conversation->messages()->create([
                    'request_id' => $input['request_id'], 'role' => 'user', 'content' => $input['message'],
                ]);
                $message = $conversation->messages()->create([
                    'request_id' => $input['request_id'], 'role' => 'assistant', 'content' => $result['message'],
                    'actions' => $actions, 'status' => $actions ? 'pending' : null,
                    'expires_at' => $actions ? now()->addDay() : null,
                ]);
                if ($conversation->title === 'Nova conversa') {
                    $conversation->title = Str::limit($input['message'], 100);
                }
                $conversation->touch();

                return $message;
            });
        });
    }

    /**
     * Approves the selected action indexes of the saved proposal (all when null) or rejects it.
     * The client only picks indexes: the actions themselves always come from the stored message.
     *
     * @param  list<int>|null  $selected
     */
    public function decide(User $user, Conversation $conversation, string $messageId, bool $approve, ?array $selected = null): Message
    {
        return $this->exclusive($user, fn () => DB::transaction(function () use ($user, $conversation, $messageId, $approve, $selected) {
            $message = $conversation->messages()->lockForUpdate()->findOrFail($messageId);
            $count = count($message->actions ?? []);
            $selected = $selected === null ? array_keys($message->actions ?? []) : array_map('intval', $selected);
            $selected = array_values(array_unique($selected));
            sort($selected);
            if ($approve && $message->status === 'applied') {
                // A retry of the same approval is a no-op; a different selection would need a new plan.
                abort_unless($this->appliedIndexes($message) === $selected, 409,
                    'Esta proposta já foi aplicada. Peça um novo plano para o que ficou de fora.');

                return $message;
            }
            if (! $approve && $message->status === 'rejected') {
                return $message;
            }
            abort_unless($message->status === 'pending', 409, 'Esta proposta não está mais disponível. Peça um novo plano.');
            abort_if($approve && $message->expires_at?->isPast(), 409, 'Esta proposta expirou. Peça um plano atualizado.');
            if ($approve) {
                if (! $selected || array_filter($selected, fn (int $i) => $i < 0 || $i >= $count)) {
                    throw ValidationException::withMessages(['selected' => 'Selecione itens desta proposta.']);
                }
                $message->results = $this->actions->apply($user, $message->actions, $selected);
            }
            $message->status = $approve ? 'applied' : 'rejected';
            $message->save();
            $conversation->touch();

            return $message;
        }));
    }

    /** @return list<int> */
    private function appliedIndexes(Message $message): array
    {
        $applied = [];
        // Proposals applied before per-item approval stored only applied results, without index/status.
        foreach ($message->results ?? [] as $position => $result) {
            if (($result['status'] ?? 'applied') === 'applied') {
                $applied[] = (int) ($result['index'] ?? $position);
            }
        }
        sort($applied);

        return $applied;
    }

    private function exclusive(User $user, callable $callback): mixed
    {
        $lock = Cache::lock('assistant:user:'.$user->id, 180);
        abort_unless($lock->get(), 409, 'Há uma solicitação em andamento. Aguarde e tente novamente.');
        try {
            return $callback();
        } finally {
            $lock->release();
        }
    }
}
