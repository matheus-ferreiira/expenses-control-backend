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

/** The detail screen saves one field at a time: what was not sent stays as it is. */
class HabitUpdateTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-11-19 15:00:00', 'UTC'));
        $this->user = User::factory()->create(['timezone' => 'America/Sao_Paulo']);
    }

    public function test_only_the_sent_field_changes_and_null_clears(): void
    {
        $habit = $this->habit(['description' => 'Antes de dormir', 'color' => '#123456', 'icon' => 'BookOpen']);

        $this->save($habit, ['description' => null])
            ->assertOk()
            ->assertJsonPath('data.description', null)
            ->assertJsonPath('data.name', 'Ler')
            ->assertJsonPath('data.color', '#123456')
            ->assertJsonPath('data.icon', 'BookOpen')
            ->assertJsonPath('data.target_days', [1, 3, 5]);

        $this->save($habit, ['name' => 'Ler 20 minutos'])
            ->assertOk()
            ->assertJsonPath('data.name', 'Ler 20 minutos')
            ->assertJsonPath('data.schedule', 'weekdays');

        $this->save($habit, ['name' => ''])->assertUnprocessable()->assertJsonValidationErrors('name');
    }

    public function test_changing_the_schedule_drops_what_belonged_to_the_old_one(): void
    {
        $habit = $this->habit();

        // Weekdays left behind would turn "3 times per week" into fixed days.
        $this->save($habit, ['frequency_type' => 'weekly', 'target_frequency' => 3])
            ->assertOk()
            ->assertJsonPath('data.schedule', 'weekly')
            ->assertJsonPath('data.target_days', [])
            ->assertJsonPath('data.period_target', 3);

        $this->save($habit, ['frequency_type' => 'daily'])
            ->assertOk()
            ->assertJsonPath('data.schedule', 'daily')
            ->assertJsonPath('data.target_frequency', 1);
    }

    public function test_schedule_is_checked_against_what_is_already_saved(): void
    {
        $habit = $this->habit();
        $this->save($habit, ['target_days' => []])->assertUnprocessable()->assertJsonValidationErrors('target_days');
        $this->save($habit, ['frequency_type' => 'custom'])->assertOk()->assertJsonPath('data.target_days', [1, 3, 5]);

        $weekly = $this->habit(['frequency_type' => FrequencyType::Weekly, 'target_frequency' => 3, 'target_days' => null]);
        $this->save($weekly, ['target_frequency' => 8])->assertUnprocessable()->assertJsonValidationErrors('target_frequency');
        $this->save($weekly, ['frequency_type' => 'custom'])->assertUnprocessable()->assertJsonValidationErrors('target_days');
        $this->assertSame(3, $weekly->fresh()->target_frequency);
    }

    public function test_start_date_can_go_back_so_earlier_days_can_be_marked(): void
    {
        $habit = $this->habit(['frequency_type' => FrequencyType::Daily, 'target_days' => null, 'start_date' => '2026-11-19']);
        $this->log($habit, '2026-11-18')->assertUnprocessable();

        $this->save($habit, ['start_date' => '2026-11-17'])->assertOk()->assertJsonPath('data.start_date', '2026-11-17');

        $this->log($habit, '2026-11-17')->assertOk();
        $this->log($habit, '2026-11-18')->assertOk()->assertJsonPath('data.current_streak', 2);
    }

    public function test_start_date_cannot_pass_a_marked_day(): void
    {
        $habit = $this->habit(['start_date' => '2026-11-01']);
        HabitLog::factory()->create(['habit_id' => $habit->id, 'completed_date' => '2026-11-09']);

        $this->save($habit, ['start_date' => '2026-11-10'])->assertUnprocessable()->assertJsonValidationErrors('start_date');
        $this->save($habit, ['start_date' => null])->assertUnprocessable()->assertJsonValidationErrors('start_date');
        $this->assertSame('2026-11-01', $habit->fresh()->start_date->toDateString());

        $this->save($habit, ['start_date' => '2026-11-09'])->assertOk();
    }

    public function test_user_cannot_update_another_users_habit(): void
    {
        $other = Habit::factory()->create(['name' => 'De outra pessoa']);

        $this->save($other, ['name' => 'Invadido'])->assertForbidden();
        $this->assertSame('De outra pessoa', $other->fresh()->name);
    }

    private function habit(array $attributes = []): Habit
    {
        return Habit::factory()->create(array_merge([
            'user_id' => $this->user->id,
            'name' => 'Ler',
            'frequency_type' => FrequencyType::Custom,
            'target_frequency' => 1,
            'target_days' => [1, 3, 5],
            'start_date' => '2026-11-01',
        ], $attributes));
    }

    private function save(Habit $habit, array $data): TestResponse
    {
        return $this->actingAs($this->user, 'sanctum')->putJson("/api/v1/habits/{$habit->id}", $data);
    }

    private function log(Habit $habit, string $date): TestResponse
    {
        return $this->actingAs($this->user, 'sanctum')->postJson("/api/v1/habits/{$habit->id}/log", ['completed_date' => $date]);
    }
}
