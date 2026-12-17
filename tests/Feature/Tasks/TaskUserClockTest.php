<?php

namespace Tests\Feature\Tasks;

use App\Domains\Tasks\Actions\RollRecurringTaskOccurrencesAction;
use App\Domains\Tasks\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "Hoje" das tarefas é o dia do usuário. O servidor roda em UTC: entre 21h e meia-noite em
 * Brasília o UTC já é o dia seguinte, e a aba Atrasadas marcava a tarefa de hoje como atrasada.
 */
class TaskUserClockTest extends TestCase
{
    use RefreshDatabase;

    /** 2026-11-20 01:30 UTC = 2026-11-19 22:30 em Brasília */
    private const LATE_EVENING_UTC = '2026-11-20 01:30:00';

    private function ids($response)
    {
        return collect($response->json('data'))->pluck('id');
    }

    public function test_overdue_today_and_upcoming_follow_the_users_day(): void
    {
        $this->travelTo(self::LATE_EVENING_UTC);
        $user = User::factory()->create(); // America/Sao_Paulo
        $yesterday = Task::factory()->create(['user_id' => $user->id, 'due_date' => '2026-11-18 00:00:00']);
        $today = Task::factory()->create(['user_id' => $user->id, 'due_date' => '2026-11-19 00:00:00']);
        $tomorrow = Task::factory()->create(['user_id' => $user->id, 'due_date' => '2026-11-20 00:00:00']);

        $overdue = $this->ids($this->actingAs($user, 'sanctum')->getJson('/api/v1/tasks?period=overdue')->assertOk());
        $this->assertTrue($overdue->contains($yesterday->id));
        $this->assertFalse($overdue->contains($today->id), 'às 22h30 em Brasília a tarefa de hoje ainda não atrasou');

        $todayIds = $this->ids($this->actingAs($user, 'sanctum')->getJson('/api/v1/tasks?period=today')->assertOk());
        $this->assertEquals([$today->id], $todayIds->all());

        $upcoming = $this->ids($this->actingAs($user, 'sanctum')->getJson('/api/v1/tasks?period=upcoming')->assertOk());
        $this->assertEquals([$tomorrow->id], $upcoming->all());
    }

    public function test_user_in_another_timezone_uses_their_own_day(): void
    {
        $this->travelTo('2026-11-19 16:00:00'); // 2026-11-20 01:00 em Tóquio
        $user = User::factory()->create(['timezone' => 'Asia/Tokyo']);
        $task = Task::factory()->create(['user_id' => $user->id, 'due_date' => '2026-11-19 00:00:00']);

        $overdue = $this->ids($this->actingAs($user, 'sanctum')->getJson('/api/v1/tasks?period=overdue')->assertOk());

        $this->assertTrue($overdue->contains($task->id));
    }

    public function test_overdue_scope_accepts_the_users_day_and_ignores_cancelled(): void
    {
        $this->travelTo(self::LATE_EVENING_UTC);
        $user = User::factory()->create();
        $pending = Task::factory()->create(['user_id' => $user->id, 'due_date' => '2026-11-18 00:00:00']);
        $cancelled = Task::factory()->create([
            'user_id' => $user->id,
            'due_date' => '2026-11-18 00:00:00',
            'status' => 'cancelled',
        ]);
        $today = Task::factory()->create(['user_id' => $user->id, 'due_date' => '2026-11-19 00:00:00']);

        $ids = Task::forUser($user->id)->overdue('2026-11-19')->pluck('id');
        $this->assertTrue($ids->contains($pending->id));
        $this->assertFalse($ids->contains($cancelled->id));
        $this->assertFalse($ids->contains($today->id));

        // Sem dia explícito: Brasília, não o UTC do servidor
        $this->assertFalse(Task::forUser($user->id)->overdue()->pluck('id')->contains($today->id));
        $this->assertTrue(Task::forUser($user->id)->dueToday()->pluck('id')->contains($today->id));
    }

    public function test_completing_late_in_the_evening_generates_next_from_the_users_day(): void
    {
        $this->travelTo(self::LATE_EVENING_UTC);
        $user = User::factory()->create();
        $task = Task::factory()->create([
            'user_id' => $user->id,
            'due_date' => '2026-11-16 07:00:00',
            'has_due_time' => true,
            'recurrence_type' => 'daily',
        ]);

        $this->actingAs($user, 'sanctum')->patchJson("/api/v1/tasks/{$task->id}/complete")->assertOk();

        $next = Task::where('parent_task_id', $task->id)->sole();
        $this->assertSame('2026-11-19 07:00', $next->due_date->format('Y-m-d H:i'), 'hoje em Brasília, não amanhã do UTC');
    }

    public function test_roll_materializes_the_users_today_not_utc_tomorrow(): void
    {
        $this->travelTo(self::LATE_EVENING_UTC);
        $user = User::factory()->create();
        $task = Task::factory()->create([
            'user_id' => $user->id,
            'due_date' => '2026-11-18 00:00:00',
            'recurrence_type' => 'daily',
        ]);
        $todaySeries = Task::factory()->create([
            'user_id' => $user->id,
            'due_date' => '2026-11-19 00:00:00',
            'recurrence_type' => 'daily',
        ]);

        $created = app(RollRecurringTaskOccurrencesAction::class)->executeForUser($user->id);

        $this->assertSame(1, $created, 'a série que já tem a ocorrência de hoje (Brasília) não rola');
        $this->assertSame('2026-11-19', Task::where('parent_task_id', $task->id)->sole()->due_date->toDateString());
        $this->assertSame(0, Task::where('parent_task_id', $todaySeries->id)->count());
    }

    // ── Série que parou de repetir ────────────────────────────────────────────

    public function test_roll_stops_when_latest_occurrence_no_longer_repeats(): void
    {
        $this->travelTo('2026-11-19 15:00:00');
        $user = User::factory()->create();
        $root = Task::factory()->create([
            'user_id' => $user->id,
            'due_date' => '2026-11-17 00:00:00',
            'recurrence_type' => 'daily',
            'status' => 'completed',
            'completed_at' => '2026-11-17 12:00:00',
        ]);
        $latest = Task::factory()->create([
            'user_id' => $user->id,
            'parent_task_id' => $root->id,
            'due_date' => '2026-11-18 00:00:00',
            'recurrence_type' => 'daily',
        ]);

        // O usuário tira a repetição da última ocorrência
        $this->actingAs($user, 'sanctum')
            ->putJson("/api/v1/tasks/{$latest->id}", ['recurrence_type' => 'none'])
            ->assertOk();

        $created = app(RollRecurringTaskOccurrencesAction::class)->executeForUser($user->id);

        $this->assertSame(0, $created, 'a ocorrência antiga ainda repete, mas a rotina parou na última');
        $this->assertSame(1, Task::where('parent_task_id', $root->id)->count());
    }

    // ── Carregar tudo que está em aberto ──────────────────────────────────────

    public function test_open_filter_returns_pending_and_in_progress_only(): void
    {
        $this->travelTo('2026-11-19 15:00:00');
        $user = User::factory()->create();
        $pending = Task::factory()->create(['user_id' => $user->id, 'status' => 'pending']);
        $inProgress = Task::factory()->create(['user_id' => $user->id, 'status' => 'in_progress']);
        Task::factory()->completed()->create(['user_id' => $user->id]);
        Task::factory()->create(['user_id' => $user->id, 'status' => 'cancelled']);
        Task::factory()->create(['status' => 'pending']); // outro usuário

        $ids = $this->ids($this->actingAs($user, 'sanctum')->getJson('/api/v1/tasks?open=1&per_page=500')->assertOk());

        $this->assertEqualsCanonicalizing([$pending->id, $inProgress->id], $ids->all());
    }

    public function test_open_filter_rejects_non_boolean(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user, 'sanctum')->getJson('/api/v1/tasks?open=talvez')->assertUnprocessable();
    }

    public function test_paging_through_tasks_with_equal_positions_returns_each_once(): void
    {
        $this->travelTo('2026-11-19 15:00:00');
        $user = User::factory()->create();
        // Ocorrências de rotina repetem a posição do modelo
        $created = Task::factory()->count(12)->create(['user_id' => $user->id, 'position' => 7])->pluck('id');

        $seen = collect();
        for ($page = 1; $page <= 4; $page++) {
            $seen = $seen->merge($this->ids(
                $this->actingAs($user, 'sanctum')->getJson("/api/v1/tasks?open=1&per_page=3&page={$page}")->assertOk()
            ));
        }

        $this->assertCount(12, $seen);
        $this->assertEqualsCanonicalizing($created->all(), $seen->unique()->all());
    }

    public function test_completed_tasks_can_be_sorted_by_completion(): void
    {
        $this->travelTo('2026-11-19 15:00:00');
        $user = User::factory()->create();
        $older = Task::factory()->create(['user_id' => $user->id, 'status' => 'completed', 'completed_at' => '2026-11-10 10:00:00']);
        $newer = Task::factory()->create(['user_id' => $user->id, 'status' => 'completed', 'completed_at' => '2026-11-18 10:00:00']);

        $ids = $this->ids($this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/tasks?status=completed&sort_by=completed_at&sort_direction=desc')
            ->assertOk());

        $this->assertEquals([$newer->id, $older->id], $ids->all());
    }
}
