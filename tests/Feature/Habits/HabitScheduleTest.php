<?php

namespace Tests\Feature\Habits;

use App\Domains\Habits\Enums\FrequencyType;
use App\Domains\Habits\Models\Habit;
use App\Domains\Habits\Models\HabitLog;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Streaks, rates and "due today" follow each habit's schedule, in the user's timezone.
 * Reference day: Thursday 2026-11-19 (week Mon 16 – Sun 22).
 */
class HabitScheduleTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-11-19 15:00:00', 'UTC')); // 12:00 in São Paulo
        $this->user = User::factory()->create(['timezone' => 'America/Sao_Paulo']);
    }

    // ── streaks by schedule ───────────────────────────────────────────────────

    public function test_daily_streak_is_not_broken_by_today_not_done_yet(): void
    {
        $habit = $this->habit(['start_date' => '2026-11-10'], [
            '2026-11-12', '2026-11-13', '2026-11-14', // 15 missed
            '2026-11-16', '2026-11-17', '2026-11-18',
        ]);

        $data = $this->show($habit)->json('data');
        $this->assertSame('daily', $data['schedule']);
        $this->assertSame('day', $data['streak_unit']);
        $this->assertSame(3, $data['current_streak']);
        $this->assertSame(3, $data['longest_streak']);
        $this->assertFalse($data['done_today']);
        $this->assertTrue($data['due_today']);
        // 7 days: 13..18 are due (5 done); today is open and not done, so it is not due yet.
        $this->assertEquals(83.3, $data['completion_rate_7d']);

        $this->log($habit, '2026-11-19')->assertOk();
        $data = $this->show($habit)->json('data');
        $this->assertSame(4, $data['current_streak']);
        $this->assertSame(4, $data['longest_streak']);
        $this->assertTrue($data['done_today']);
    }

    public function test_weekday_habit_only_counts_its_days(): void
    {
        // Monday, Wednesday and Friday.
        $habit = $this->habit(['frequency_type' => FrequencyType::Custom, 'target_days' => [1, 3, 5], 'start_date' => '2026-11-02'], [
            '2026-11-02', '2026-11-04', // Fri 06 missed
            '2026-11-09', '2026-11-11', '2026-11-13',
            '2026-11-16', '2026-11-17', '2026-11-18', // Tue 17 is an extra day
        ]);

        $data = $this->show($habit)->json('data');
        $this->assertSame('weekdays', $data['schedule']);
        $this->assertSame(5, $data['current_streak']);
        $this->assertSame(5, $data['longest_streak']);
        $this->assertFalse($data['due_today'], 'Thursday is not one of its days');
        $this->assertSame(0, $data['period_target']);
        $this->assertEquals(100.0, $data['completion_rate_7d']);
    }

    public function test_weekday_streak_breaks_when_the_last_due_day_was_missed(): void
    {
        $habit = $this->habit(['frequency_type' => FrequencyType::Custom, 'target_days' => [1, 3], 'start_date' => '2026-11-09'], [
            '2026-11-09', '2026-11-11', '2026-11-16', // Wed 18 missed
        ]);

        $data = $this->show($habit)->json('data');
        $this->assertSame(0, $data['current_streak']);
        $this->assertSame(3, $data['longest_streak']);
    }

    public function test_times_per_week_streak_counts_weeks_and_the_open_week_does_not_break_it(): void
    {
        $habit = $this->habit(['frequency_type' => FrequencyType::Weekly, 'target_frequency' => 3, 'start_date' => '2026-10-26'], [
            '2026-10-27', '2026-10-29',                             // 2/3: missed
            '2026-11-02', '2026-11-04', '2026-11-06',               // 3/3
            '2026-11-09', '2026-11-10', '2026-11-11', '2026-11-12', // 4/3
            '2026-11-17',                                           // this week: 1/3 so far
        ]);

        $data = $this->show($habit)->json('data');
        $this->assertSame('weekly', $data['schedule']);
        $this->assertSame('week', $data['streak_unit']);
        $this->assertSame(3, $data['target_frequency']);
        $this->assertSame(2, $data['current_streak']);
        $this->assertSame(2, $data['longest_streak']);
        $this->assertTrue($data['due_today']);
        $this->assertSame(1, $data['period_done']);
        $this->assertSame(3, $data['period_target']);
        // 30 days: (2 + 3 + 3 + 1 done so far) / (3 + 3 + 3 + 1) — not logs / 30 days.
        $this->assertEquals(90.0, $data['completion_rate_30d']);

        $this->log($habit, '2026-11-18')->assertOk();
        $this->log($habit, '2026-11-19')->assertOk();
        $data = $this->show($habit)->json('data');
        $this->assertSame(3, $data['current_streak']);
        $this->assertSame(3, $data['period_done']);
        $this->assertTrue($data['due_today'], 'done today stays on today\'s list');
    }

    public function test_times_per_week_first_partial_week_only_asks_for_the_days_left(): void
    {
        // Starts on Saturday 14: only Saturday and Sunday are left in that week.
        $habit = $this->habit(['frequency_type' => FrequencyType::Weekly, 'target_frequency' => 3, 'start_date' => '2026-11-14'], [
            '2026-11-14', '2026-11-15',
        ]);

        $this->assertSame(1, $this->show($habit)->json('data.current_streak'));
    }

    public function test_monthly_streak_counts_months(): void
    {
        $habit = $this->habit(['frequency_type' => FrequencyType::Monthly, 'target_frequency' => 2, 'start_date' => '2026-09-01'], [
            '2026-09-05', '2026-09-20',
            '2026-10-01', '2026-10-10', '2026-10-20',
            '2026-11-03',
        ]);

        $data = $this->show($habit)->json('data');
        $this->assertSame('monthly', $data['schedule']);
        $this->assertSame('month', $data['streak_unit']);
        $this->assertSame(2, $data['current_streak']);
        $this->assertSame(1, $data['period_done']);
        $this->assertSame(2, $data['period_target']);
        $this->assertTrue($data['due_today']);
    }

    public function test_legacy_weekly_habit_with_days_follows_those_days(): void
    {
        // The old form saved "Semanal" + days of the week.
        $habit = $this->habit(['frequency_type' => FrequencyType::Weekly, 'target_frequency' => 1, 'target_days' => [2, 4], 'start_date' => '2026-11-10'], [
            '2026-11-10', '2026-11-12', '2026-11-17',
        ]);

        $data = $this->show($habit)->json('data');
        $this->assertSame('weekdays', $data['schedule']);
        $this->assertSame(3, $data['current_streak']);
        $this->assertTrue($data['due_today'], 'Thursday is one of its days');
    }

    public function test_nothing_before_start_date_is_due(): void
    {
        $habit = $this->habit(['start_date' => '2026-11-17'], ['2026-11-17', '2026-11-18']);

        $data = $this->show($habit)->json('data');
        $this->assertSame(2, $data['current_streak']);
        $this->assertEquals(100.0, $data['completion_rate_7d']);
        $this->assertEquals(100.0, $data['completion_rate_30d']);
    }

    public function test_long_streak_is_not_cut_by_the_logs_sent_to_the_screen(): void
    {
        $dates = [];
        for ($day = Carbon::parse('2026-07-01'); $day->lt(Carbon::parse('2026-11-19')); $day->addDay()) {
            $dates[] = $day->toDateString();
        }
        $this->habit(['start_date' => '2026-07-01'], $dates);

        $habit = $this->actingAs($this->user, 'sanctum')->getJson('/api/v1/habits')->assertOk()->json('data.0');
        $this->assertSame(141, $habit['current_streak']);
        $this->assertSame(141, $habit['longest_streak']);
        $this->assertCount(89, $habit['logs'], 'the list sends only the last 90 days of logs');
    }

    public function test_stats_endpoint_follows_the_schedule(): void
    {
        $habit = $this->habit(['frequency_type' => FrequencyType::Weekly, 'target_frequency' => 2, 'start_date' => '2026-11-09'], [
            '2026-11-09', '2026-11-13', '2026-11-16',
        ]);

        $stats = $this->actingAs($this->user, 'sanctum')
            ->getJson("/api/v1/habits/{$habit->id}/stats")
            ->assertOk()
            ->json('data.stats');

        $this->assertSame(1, $stats['current_streak']);
        $this->assertSame('week', $stats['streak_unit']);
        $this->assertSame(1, $stats['completed_this_week']);
        $this->assertSame(1, $stats['period_done']);
        $this->assertSame(2, $stats['period_target']);
        $this->assertFalse($stats['completed_today']);
        $this->assertSame(3, $stats['total_completed']);
    }

    // ── today ──────────────────────────────────────────────────────────────────

    public function test_today_returns_only_habits_due_today_with_done_flag(): void
    {
        $daily = $this->habit(['name' => 'Diário', 'start_date' => '2026-11-01'], ['2026-11-19']);
        $this->habit(['name' => 'Só segunda', 'frequency_type' => FrequencyType::Custom, 'target_days' => [1], 'start_date' => '2026-11-01']);
        $this->habit(['name' => 'Semana cumprida', 'frequency_type' => FrequencyType::Weekly, 'target_frequency' => 2, 'start_date' => '2026-11-01'], ['2026-11-16', '2026-11-17']);
        $weeklyOpen = $this->habit(['name' => 'Semana aberta', 'frequency_type' => FrequencyType::Weekly, 'target_frequency' => 2, 'start_date' => '2026-11-01'], ['2026-11-16']);
        $thursday = $this->habit(['name' => 'Quinta', 'frequency_type' => FrequencyType::Custom, 'target_days' => [4], 'start_date' => '2026-11-01']);
        $this->habit(['name' => 'Começa depois', 'start_date' => '2026-11-25']);
        $this->habit(['name' => 'Arquivado', 'start_date' => '2026-11-01', 'archived_at' => now()]);
        Habit::factory()->create(['name' => 'De outra pessoa', 'start_date' => '2026-11-01']);

        $data = collect($this->actingAs($this->user, 'sanctum')->getJson('/api/v1/habits/today')->assertOk()->json('data'));

        $this->assertEqualsCanonicalizing(
            [$daily->id, $weeklyOpen->id, $thursday->id],
            $data->pluck('id')->all()
        );
        $this->assertTrue($data->firstWhere('id', $daily->id)['done_today']);
        $this->assertFalse($data->firstWhere('id', $thursday->id)['done_today']);
    }

    public function test_today_uses_the_users_timezone(): void
    {
        // 01:30 UTC on the 20th is still 22:30 on the 19th in São Paulo.
        $this->travelTo(Carbon::parse('2026-11-20 01:30:00', 'UTC'));
        $habit = $this->habit(['start_date' => '2026-11-10']);

        $this->log($habit, '2026-11-19')->assertOk()->assertJsonPath('data.done_today', true);
        $this->log($habit, '2026-11-20')->assertStatus(422)->assertJsonValidationErrors('completed_date');

        $today = $this->actingAs($this->user, 'sanctum')->getJson('/api/v1/habits/today')->assertOk();
        $this->assertTrue($today->json('data.0.done_today'));

        $heatmap = $this->actingAs($this->user, 'sanctum')->getJson("/api/v1/habits/{$habit->id}/heatmap?days=7")->assertOk();
        $this->assertSame('2026-11-19', $heatmap->json('data.6.date'));
        $this->assertSame(1, $heatmap->json('data.6.count'));

        $created = $this->actingAs($this->user, 'sanctum')->postJson('/api/v1/habits', ['name' => 'Ler'])->assertCreated();
        $this->assertSame('2026-11-19', $created->json('data.start_date'));
    }

    // ── backfill ─────────────────────────────────────────────────────────────

    public function test_past_day_can_be_logged_unlogged_and_logged_again(): void
    {
        $habit = $this->habit(['start_date' => '2026-11-01']);

        $this->log($habit, '2026-11-15')->assertOk();
        $this->assertContains('2026-11-15', collect($this->show($habit)->json('data.logs'))->pluck('completed_date')->all());

        $this->actingAs($this->user, 'sanctum')
            ->deleteJson("/api/v1/habits/{$habit->id}/log?date=2026-11-15")
            ->assertOk()
            ->assertJsonPath('data.id', $habit->id)
            ->assertJsonCount(0, 'data.logs');
        $this->assertSame(0, HabitLog::where('habit_id', $habit->id)->count());

        // The removed row still holds the unique (habit, day) slot: logging again restores it.
        $this->log($habit, '2026-11-15')->assertOk()->assertJsonCount(1, 'data.logs');
        $this->assertSame(1, HabitLog::withTrashed()->where('habit_id', $habit->id)->count());
        $this->assertSame(1, HabitLog::where('habit_id', $habit->id)->count());
    }

    public function test_future_day_is_refused(): void
    {
        $habit = $this->habit(['start_date' => '2026-11-01']);

        $this->log($habit, '2026-11-20')->assertStatus(422)->assertJsonValidationErrors('completed_date');
        $this->actingAs($this->user, 'sanctum')
            ->deleteJson("/api/v1/habits/{$habit->id}/log?date=2026-11-20")
            ->assertStatus(422)
            ->assertJsonValidationErrors('date');
        $this->assertSame(0, HabitLog::withTrashed()->where('habit_id', $habit->id)->count());
    }

    public function test_day_before_start_date_is_refused(): void
    {
        $habit = $this->habit(['start_date' => '2026-11-17']);

        $this->log($habit, '2026-11-16')->assertStatus(422)->assertJsonValidationErrors('completed_date');
        $this->actingAs($this->user, 'sanctum')
            ->deleteJson("/api/v1/habits/{$habit->id}/log?date=2026-11-16")
            ->assertStatus(422);
        $this->assertSame(0, HabitLog::withTrashed()->where('habit_id', $habit->id)->count());
    }

    public function test_log_date_must_be_a_plain_date(): void
    {
        $habit = $this->habit(['start_date' => '2026-11-01']);

        $this->log($habit, '19/11/2026')->assertStatus(422)->assertJsonValidationErrors('completed_date');
    }

    public function test_user_cannot_unlog_another_users_habit(): void
    {
        $other = Habit::factory()->create(['start_date' => '2026-11-01']);
        HabitLog::factory()->create(['habit_id' => $other->id, 'completed_date' => '2026-11-18']);

        $this->actingAs($this->user, 'sanctum')
            ->deleteJson("/api/v1/habits/{$other->id}/log?date=2026-11-18")
            ->assertForbidden();
        $this->assertSame(1, HabitLog::where('habit_id', $other->id)->count());
    }

    // ── form rules, search, archive ──────────────────────────────────────────

    public function test_times_per_week_is_saved_and_returned(): void
    {
        $response = $this->actingAs($this->user, 'sanctum')->postJson('/api/v1/habits', [
            'name' => 'Academia',
            'frequency_type' => 'weekly',
            'target_frequency' => 3,
            'target_days' => [],
        ])->assertCreated();

        $response->assertJsonPath('data.target_frequency', 3)
            ->assertJsonPath('data.schedule', 'weekly')
            ->assertJsonPath('data.period_target', 3);
        $this->assertIsArray($response->json('data.logs'));

        $id = $response->json('data.id');
        $this->actingAs($this->user, 'sanctum')->putJson("/api/v1/habits/{$id}", [
            'name' => 'Academia',
            'frequency_type' => 'custom',
            'target_frequency' => 1,
            'target_days' => [1, 3, 5],
        ])->assertOk()->assertJsonPath('data.schedule', 'weekdays');
        $this->assertDatabaseHas('habits', ['id' => $id, 'frequency_type' => 'custom', 'target_frequency' => 1]);
    }

    public function test_schedule_validation(): void
    {
        $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/habits', ['name' => 'Dias', 'frequency_type' => 'custom', 'target_days' => []])
            ->assertStatus(422)
            ->assertJsonValidationErrors('target_days');

        $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/habits', ['name' => 'Demais', 'frequency_type' => 'weekly', 'target_frequency' => 8])
            ->assertStatus(422)
            ->assertJsonValidationErrors('target_frequency');

        $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/habits', ['name' => 'Dia 7', 'frequency_type' => 'custom', 'target_days' => [7]])
            ->assertStatus(422)
            ->assertJsonValidationErrors('target_days.0');

        $habit = $this->habit(['start_date' => '2026-11-01']);
        $this->actingAs($this->user, 'sanctum')
            ->putJson("/api/v1/habits/{$habit->id}", ['name' => 'X', 'frequency_type' => 'monthly', 'target_frequency' => 40])
            ->assertStatus(422)
            ->assertJsonValidationErrors('target_frequency');

        $this->assertSame(1, Habit::where('user_id', $this->user->id)->count());
    }

    public function test_search_matches_part_of_the_name(): void
    {
        $this->habit(['name' => 'Meditar 10 minutos']);
        $this->habit(['name' => 'Correr']);

        $names = collect($this->actingAs($this->user, 'sanctum')->getJson('/api/v1/habits?search=medi')->assertOk()->json('data'))
            ->pluck('name')->all();

        $this->assertSame(['Meditar 10 minutos'], $names);
    }

    public function test_archived_habit_can_be_brought_back(): void
    {
        $habit = $this->habit(['archived_at' => now()]);

        $this->actingAs($this->user, 'sanctum')
            ->getJson('/api/v1/habits?archived=1')
            ->assertOk()
            ->assertJsonPath('data.0.id', $habit->id)
            ->assertJsonPath('data.0.is_archived', true);

        $this->actingAs($this->user, 'sanctum')
            ->patchJson("/api/v1/habits/{$habit->id}/unarchive")
            ->assertOk()
            ->assertJsonPath('data.is_active', true);

        $this->assertSame([$habit->id], collect($this->actingAs($this->user, 'sanctum')->getJson('/api/v1/habits')->json('data'))->pluck('id')->all());
    }

    public function test_user_cannot_unarchive_another_users_habit(): void
    {
        $other = Habit::factory()->archived()->create();

        $this->actingAs($this->user, 'sanctum')
            ->patchJson("/api/v1/habits/{$other->id}/unarchive")
            ->assertForbidden();
        $this->assertNotNull($other->fresh()->archived_at);
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    /** @param list<string> $dates */
    private function habit(array $attributes = [], array $dates = []): Habit
    {
        $habit = Habit::factory()->create(array_merge([
            'user_id' => $this->user->id,
            'frequency_type' => FrequencyType::Daily,
            'target_frequency' => 1,
            'target_days' => null,
            'start_date' => '2026-11-01',
        ], $attributes));

        foreach ($dates as $date) {
            HabitLog::factory()->create(['habit_id' => $habit->id, 'completed_date' => $date]);
        }

        return $habit;
    }

    private function show(Habit $habit): TestResponse
    {
        return $this->actingAs($this->user, 'sanctum')->getJson("/api/v1/habits/{$habit->id}")->assertOk();
    }

    private function log(Habit $habit, string $date): TestResponse
    {
        return $this->actingAs($this->user, 'sanctum')
            ->postJson("/api/v1/habits/{$habit->id}/log", ['completed_date' => $date]);
    }
}
