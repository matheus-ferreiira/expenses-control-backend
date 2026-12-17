<?php

namespace Tests\Feature\Calendar;

use App\Domains\Calendar\Models\CalendarEvent;
use App\Domains\Calendar\Services\CalendarOccurrences;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CalendarRecurrenceTest extends TestCase
{
    use RefreshDatabase;

    private const TZ = 'America/Sao_Paulo';

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ── expansion ─────────────────────────────────────────────────────────────

    public function test_daily_event_repeats_every_day_in_the_range(): void
    {
        $user = $this->user();
        $event = $this->series($user, '2026-11-02 10:00', '2026-11-02 11:00', 'FREQ=DAILY');

        $items = $this->list($user, '2026-11-10', '2026-11-12');

        $this->assertSame(['2026-11-10', '2026-11-11', '2026-11-12'], array_column($items, 'occurrence_date'));
        $this->assertSame("{$event->id}:2026-11-10", $items[0]['id']);
        $this->assertSame($event->id, $items[0]['event_id']);
        $this->assertSame($event->id, $items[0]['series_id']);
        $this->assertTrue($items[0]['is_recurring']);
        $this->assertSame('2026-11-10T13:00:00.000000Z', $items[0]['start_date']);
        $this->assertSame('2026-11-10T14:00:00.000000Z', $items[0]['end_date']);
    }

    public function test_weekly_tuesday_evening_stays_tuesday_evening_in_brasilia(): void
    {
        $user = $this->user();
        // 19:00 in Brasília is 22:00 UTC; 22:00 in Brasília is already Wednesday 01:00 UTC.
        $this->series($user, '2026-11-03 19:00', '2026-11-03 20:00', 'FREQ=WEEKLY;BYDAY=TU', ['title' => 'Treino']);
        $this->series($user, '2026-11-03 22:00', '2026-11-03 23:00', 'FREQ=WEEKLY;BYDAY=TU', ['title' => 'Plantão']);

        $items = collect($this->list($user, '2026-11-01', '2026-11-30'));

        foreach (['Treino' => '19:00', 'Plantão' => '22:00'] as $title => $time) {
            $mine = $items->where('title', $title)->values();
            $this->assertSame(['2026-11-03', '2026-11-10', '2026-11-17', '2026-11-24'], $mine->pluck('start_day')->all());
            foreach ($mine as $item) {
                $local = CarbonImmutable::parse($item['start_date'])->setTimezone(self::TZ);
                $this->assertSame(2, $local->dayOfWeekIso, "{$title} should stay on Tuesday");
                $this->assertSame($time, $local->format('H:i'));
                $this->assertSame($item['start_day'], $item['end_day']);
            }
        }
        $this->assertSame('2026-11-25T01:00:00.000000Z', $items->where('title', 'Plantão')->last()['start_date']);

        // Same answer from the shared service the "Hoje" screen and reminders use.
        $today = CalendarOccurrences::between(
            $user,
            CarbonImmutable::parse('2026-11-24 00:00', self::TZ),
            CarbonImmutable::parse('2026-11-24 23:59:59', self::TZ),
        );
        $this->assertSame(['Treino', 'Plantão'], $today->pluck('title')->all());
        $this->assertSame(['2026-11-24', '2026-11-24'], $today->pluck('startDay')->all());
    }

    public function test_weekly_rule_with_several_days_and_interval(): void
    {
        $user = $this->user();
        $this->series($user, '2026-11-02 08:00', '2026-11-02 09:00', 'FREQ=WEEKLY;INTERVAL=2;BYDAY=MO,WE,FR');

        $items = $this->list($user, '2026-11-01', '2026-11-30');

        $this->assertSame(
            ['2026-11-02', '2026-11-04', '2026-11-06', '2026-11-16', '2026-11-18', '2026-11-20', '2026-11-30'],
            array_column($items, 'occurrence_date'),
        );
    }

    public function test_monthly_rule_keeps_the_day_and_skips_months_without_it(): void
    {
        $user = $this->user();
        $this->series($user, '2027-01-31 09:00', '2027-01-31 10:00', 'FREQ=MONTHLY');

        $items = $this->list($user, '2027-01-01', '2027-06-30');

        $this->assertSame(['2027-01-31', '2027-03-31', '2027-05-31'], array_column($items, 'occurrence_date'));
    }

    public function test_yearly_all_day_event_stays_on_its_date(): void
    {
        $user = $this->user();
        $this->allDaySeries($user, '2026-12-25', '2026-12-25', 'FREQ=YEARLY');

        $items = $this->list($user, '2027-12-01', '2027-12-31');

        $this->assertCount(1, $items);
        $this->assertSame('2027-12-25', $items[0]['start_day']);
        $this->assertSame('2027-12-25', $items[0]['end_day']);
        $this->assertTrue($items[0]['is_all_day']);
        // Local midnight in Brasília, so clients reading the instant also land on the 25th.
        $this->assertSame('2027-12-25T03:00:00.000000Z', $items[0]['start_date']);
    }

    public function test_count_limits_the_number_of_occurrences(): void
    {
        $user = $this->user();
        $this->series($user, '2026-11-02 10:00', '2026-11-02 11:00', 'FREQ=DAILY;COUNT=3');

        $this->assertSame(['2026-11-02', '2026-11-03', '2026-11-04'], array_column($this->list($user, '2026-11-01', '2026-11-30'), 'occurrence_date'));
        $this->assertSame([], $this->list($user, '2026-11-05', '2026-11-30'));
    }

    public function test_until_limits_the_last_occurrence(): void
    {
        $user = $this->user();
        $this->series($user, '2026-11-03 19:00', '2026-11-03 20:00', 'FREQ=WEEKLY;BYDAY=TU;UNTIL=20261117');

        $items = $this->list($user, '2026-11-01', '2026-12-31');

        $this->assertSame(['2026-11-03', '2026-11-10', '2026-11-17'], array_column($items, 'occurrence_date'));
    }

    public function test_old_series_expands_only_inside_the_window(): void
    {
        $user = $this->user();
        $this->series($user, '2016-01-01 07:00', '2016-01-01 07:30', 'FREQ=DAILY');

        $items = $this->list($user, '2026-11-10', '2026-11-11');

        $this->assertSame(['2026-11-10', '2026-11-11'], array_column($items, 'occurrence_date'));
    }

    public function test_single_events_keep_their_own_id_and_local_day(): void
    {
        $user = $this->user();
        $event = CalendarEvent::factory()->create([
            'user_id' => $user->id,
            'start_date' => $this->utc('2026-11-19 22:30'),
            'end_date' => $this->utc('2026-11-19 23:30'),
        ]);

        $items = $this->list($user, '2026-11-19', '2026-11-19');

        $this->assertCount(1, $items);
        $this->assertSame($event->id, $items[0]['id']);
        $this->assertNull($items[0]['series_id']);
        $this->assertFalse($items[0]['is_recurring']);
        $this->assertSame('2026-11-19', $items[0]['start_day']);
        $this->assertSame([], $this->list($user, '2026-11-20', '2026-11-20'));
    }

    public function test_all_day_event_created_with_a_date_lists_on_that_date(): void
    {
        $user = $this->user();

        $this->actingAs($user, 'sanctum')->postJson('/api/v1/calendar', [
            'title' => 'Feriado',
            'start_date' => '2026-11-20',
            'end_date' => '2026-11-20',
            'is_all_day' => true,
        ])->assertCreated();

        $items = $this->list($user, '2026-11-20', '2026-11-20');
        $this->assertCount(1, $items);
        $this->assertSame('2026-11-20', $items[0]['start_day']);
        $this->assertSame([], $this->list($user, '2026-11-19', '2026-11-19'));
    }

    public function test_upcoming_includes_repetitions(): void
    {
        Carbon::setTestNow('2026-11-20 12:00:00');
        $user = $this->user();
        $this->series($user, '2026-11-01 10:00', '2026-11-01 11:00', 'FREQ=DAILY');

        $response = $this->actingAs($user, 'sanctum')->getJson('/api/v1/calendar/upcoming?days=3')->assertOk();

        $this->assertSame(['2026-11-20', '2026-11-21', '2026-11-22'], array_column($response->json('data'), 'occurrence_date'));
    }

    public function test_listing_window_is_limited_to_about_a_year(): void
    {
        $this->actingAs($this->user(), 'sanctum')
            ->getJson('/api/v1/calendar?start_date=2026-01-01&end_date=2027-12-31')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('end_date');
    }

    // ── "Só este" / "Toda a série" ────────────────────────────────────────────

    public function test_user_can_remove_only_one_occurrence(): void
    {
        $user = $this->user();
        $event = $this->series($user, '2026-11-03 19:00', '2026-11-03 20:00', 'FREQ=WEEKLY;BYDAY=TU');

        $this->actingAs($user, 'sanctum')
            ->deleteJson("/api/v1/calendar/{$event->id}?scope=occurrence&occurrence_date=2026-11-10")
            ->assertNoContent();

        $this->assertSame(['2026-11-03', '2026-11-17', '2026-11-24'], array_column($this->list($user, '2026-11-01', '2026-11-30'), 'occurrence_date'));
        $this->assertSame(['2026-11-10'], $event->fresh()->metadata['excluded_dates']);
        $this->assertNotSoftDeleted('calendar_events', ['id' => $event->id]);
    }

    public function test_removing_a_day_that_is_not_a_repetition_is_refused(): void
    {
        $user = $this->user();
        $series = $this->series($user, '2026-11-03 19:00', '2026-11-03 20:00', 'FREQ=WEEKLY;BYDAY=TU');
        $single = CalendarEvent::factory()->create(['user_id' => $user->id, 'start_date' => $this->utc('2026-11-05 10:00'), 'end_date' => $this->utc('2026-11-05 11:00')]);

        $this->actingAs($user, 'sanctum')
            ->deleteJson("/api/v1/calendar/{$series->id}?scope=occurrence&occurrence_date=2026-11-11")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('occurrence_date');
        $this->actingAs($user, 'sanctum')
            ->deleteJson("/api/v1/calendar/{$single->id}?scope=occurrence&occurrence_date=2026-11-05")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('scope');
        $this->actingAs($user, 'sanctum')
            ->deleteJson("/api/v1/calendar/{$series->id}?scope=occurrence")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('occurrence_date');

        $this->assertNull($series->fresh()->metadata);
        $this->assertNotSoftDeleted('calendar_events', ['id' => $single->id]);
    }

    public function test_editing_only_one_occurrence_creates_a_single_event(): void
    {
        $user = $this->user();
        $series = $this->series($user, '2026-11-03 19:00', '2026-11-03 20:00', 'FREQ=WEEKLY;BYDAY=TU', ['title' => 'Treino']);

        $response = $this->actingAs($user, 'sanctum')->putJson("/api/v1/calendar/{$series->id}", [
            'scope' => 'occurrence',
            'occurrence_date' => '2026-11-10',
            'title' => 'Treino remarcado',
            'start_date' => '2026-11-11T22:00:00.000Z',
            'end_date' => '2026-11-11T23:00:00.000Z',
            'recurrence_rule' => 'FREQ=WEEKLY;BYDAY=WE',
        ])->assertCreated();

        $detached = CalendarEvent::findOrFail($response->json('data.id'));
        $this->assertNull($detached->recurrence_rule);
        $this->assertSame(['series_id' => $series->id, 'occurrence_date' => '2026-11-10'], $detached->metadata['detached_from']);

        $items = collect($this->list($user, '2026-11-01', '2026-11-30'));
        $this->assertSame(['2026-11-03', '2026-11-11', '2026-11-17', '2026-11-24'], $items->pluck('start_day')->all());
        $moved = $items->firstWhere('start_day', '2026-11-11');
        $this->assertSame('Treino remarcado', $moved['title']);
        $this->assertFalse($moved['is_recurring']);
        $this->assertSame('Treino', $items->firstWhere('start_day', '2026-11-17')['title']);
        $this->assertSame('Treino', $series->fresh()->title);
    }

    public function test_editing_one_occurrence_keeps_unchanged_fields_from_the_series(): void
    {
        $user = $this->user();
        $series = $this->series($user, '2026-11-03 19:00', '2026-11-03 20:00', 'FREQ=WEEKLY;BYDAY=TU', ['title' => 'Treino', 'location' => 'Academia']);

        $response = $this->actingAs($user, 'sanctum')->putJson("/api/v1/calendar/{$series->id}", [
            'scope' => 'occurrence',
            'occurrence_date' => '2026-11-17',
            'title' => 'Treino leve',
        ])->assertCreated();

        $this->assertSame('Academia', $response->json('data.location'));
        $this->assertSame('2026-11-17T22:00:00.000000Z', $response->json('data.start_date'));
        $this->assertSame('2026-11-17T23:00:00.000000Z', $response->json('data.end_date'));
    }

    public function test_editing_the_series_from_an_occurrence_moves_every_repetition(): void
    {
        $user = $this->user();
        $series = $this->series($user, '2026-11-03 19:00', '2026-11-03 20:00', 'FREQ=WEEKLY;BYDAY=TU');

        // Seen on Nov 17, moved from 19:00 to 20:00 for the whole series.
        $this->actingAs($user, 'sanctum')->putJson("/api/v1/calendar/{$series->id}", [
            'scope' => 'series',
            'occurrence_date' => '2026-11-17',
            'start_date' => '2026-11-17T23:00:00.000Z',
            'end_date' => '2026-11-18T00:30:00.000Z',
            'recurrence_rule' => 'FREQ=WEEKLY;BYDAY=TU',
        ])->assertOk();

        $this->assertSame('2026-11-03 23:00:00', $series->fresh()->start_date->format('Y-m-d H:i:s'));
        $items = $this->list($user, '2026-11-01', '2026-11-30');
        $this->assertSame(['2026-11-03', '2026-11-10', '2026-11-17', '2026-11-24'], array_column($items, 'occurrence_date'));
        foreach ($items as $item) {
            $this->assertSame('20:00', CarbonImmutable::parse($item['start_date'])->setTimezone(self::TZ)->format('H:i'));
            $this->assertSame('21:30', CarbonImmutable::parse($item['end_date'])->setTimezone(self::TZ)->format('H:i'));
        }
    }

    public function test_weekly_series_starts_on_the_first_chosen_weekday(): void
    {
        $user = $this->user();

        // Nov 3 is a Tuesday; the series is Monday and Wednesday, so it starts on Wednesday.
        $this->actingAs($user, 'sanctum')->postJson('/api/v1/calendar', [
            'title' => 'Natação',
            'start_date' => '2026-11-04T01:00:00Z', // Tuesday 22:00 in Brasília
            'end_date' => '2026-11-04T02:00:00Z',
            'recurrence_rule' => 'FREQ=WEEKLY;BYDAY=MO,WE',
        ])->assertCreated();
        $this->actingAs($user, 'sanctum')->postJson('/api/v1/calendar', [
            'title' => 'Feira',
            'start_date' => '2026-11-03',
            'end_date' => '2026-11-03',
            'is_all_day' => true,
            'recurrence_rule' => 'FREQ=WEEKLY;BYDAY=SA',
        ])->assertCreated();

        $items = collect($this->list($user, '2026-11-01', '2026-11-12'));
        $this->assertSame(['2026-11-04', '2026-11-09', '2026-11-11'], $items->where('title', 'Natação')->pluck('occurrence_date')->all());
        $this->assertSame('22:00', CarbonImmutable::parse($items->where('title', 'Natação')->first()['start_date'])->setTimezone(self::TZ)->format('H:i'));
        $this->assertSame(['2026-11-07'], $items->where('title', 'Feira')->pluck('start_day')->all());
    }

    public function test_changing_the_weekdays_from_a_later_occurrence_keeps_the_series_on_its_days(): void
    {
        $user = $this->user();
        $series = $this->series($user, '2026-11-02 08:00', '2026-11-02 09:00', 'FREQ=WEEKLY;BYDAY=MO,WE');

        // Seen on Wednesday Nov 11; from now on only on Wednesdays.
        $this->actingAs($user, 'sanctum')->putJson("/api/v1/calendar/{$series->id}", [
            'scope' => 'series',
            'occurrence_date' => '2026-11-11',
            'start_date' => '2026-11-11T11:00:00Z',
            'end_date' => '2026-11-11T12:00:00Z',
            'recurrence_rule' => 'FREQ=WEEKLY;BYDAY=WE',
        ])->assertOk();

        $items = $this->list($user, '2026-11-01', '2026-11-20');
        $this->assertSame(['2026-11-04', '2026-11-11', '2026-11-18'], array_column($items, 'occurrence_date'));
    }

    public function test_turning_the_repetition_off_keeps_the_seen_day_and_forgets_removed_days(): void
    {
        $user = $this->user();
        $series = $this->series($user, '2026-11-03 19:00', '2026-11-03 20:00', 'FREQ=WEEKLY;BYDAY=TU', ['location' => 'Academia']);
        $this->actingAs($user, 'sanctum')
            ->deleteJson("/api/v1/calendar/{$series->id}?scope=occurrence&occurrence_date=2026-11-10")->assertNoContent();

        $this->actingAs($user, 'sanctum')->putJson("/api/v1/calendar/{$series->id}", [
            'scope' => 'series',
            'occurrence_date' => '2026-11-17',
            'start_date' => '2026-11-17T22:00:00Z',
            'end_date' => '2026-11-17T23:00:00Z',
            'location' => null,
            'recurrence_rule' => null,
        ])->assertOk();

        $items = $this->list($user, '2026-11-01', '2026-11-30');
        $this->assertSame(['2026-11-17'], array_column($items, 'start_day'));
        $this->assertFalse($items[0]['is_recurring']);
        $this->assertNull($items[0]['location']);
        $this->assertNull($series->fresh()->metadata);
    }

    public function test_deleting_the_series_removes_every_occurrence_and_edited_copies(): void
    {
        $user = $this->user();
        $series = $this->series($user, '2026-11-03 19:00', '2026-11-03 20:00', 'FREQ=WEEKLY;BYDAY=TU');
        $this->actingAs($user, 'sanctum')->putJson("/api/v1/calendar/{$series->id}", [
            'scope' => 'occurrence', 'occurrence_date' => '2026-11-10', 'title' => 'Remarcado',
        ])->assertCreated();
        $other = CalendarEvent::factory()->create(['user_id' => $user->id, 'start_date' => $this->utc('2026-11-05 10:00'), 'end_date' => $this->utc('2026-11-05 11:00')]);

        $this->actingAs($user, 'sanctum')->deleteJson("/api/v1/calendar/{$series->id}")->assertNoContent();

        $this->assertSoftDeleted('calendar_events', ['id' => $series->id]);
        $this->assertSame([$other->id], array_column($this->list($user, '2026-11-01', '2026-11-30'), 'id'));
    }

    // ── isolation and validation ──────────────────────────────────────────────

    public function test_another_users_series_is_refused(): void
    {
        $user = $this->user();
        $other = $this->user();
        $series = $this->series($other, '2026-11-03 19:00', '2026-11-03 20:00', 'FREQ=WEEKLY;BYDAY=TU', ['title' => 'Treino']);

        $this->actingAs($user, 'sanctum')
            ->deleteJson("/api/v1/calendar/{$series->id}?scope=occurrence&occurrence_date=2026-11-10")
            ->assertForbidden();
        $this->actingAs($user, 'sanctum')
            ->putJson("/api/v1/calendar/{$series->id}", ['scope' => 'occurrence', 'occurrence_date' => '2026-11-10', 'title' => 'Hijacked'])
            ->assertForbidden();
        $this->actingAs($user, 'sanctum')
            ->putJson("/api/v1/calendar/{$series->id}", ['scope' => 'series', 'occurrence_date' => '2026-11-10', 'title' => 'Hijacked'])
            ->assertForbidden();

        $fresh = $series->fresh();
        $this->assertSame('Treino', $fresh->title);
        $this->assertNull($fresh->metadata);
        $this->assertSame(1, CalendarEvent::count());
        $this->assertSame([], $this->list($user, '2026-11-01', '2026-11-30'));
    }

    public function test_recurrence_rule_outside_the_supported_subset_is_refused(): void
    {
        $user = $this->user();
        $invalid = [
            'FREQ=HOURLY',
            'BYDAY=MO',
            'FREQ=DAILY;COUNT=2;UNTIL=20261231',
            'FREQ=WEEKLY;BYDAY=XX',
            'FREQ=WEEKLY;BYDAY=1MO',
            'FREQ=DAILY;INTERVAL=0',
            'FREQ=DAILY;BYSETPOS=1',
            'FREQ=MONTHLY;BYDAY=MO',
            'FREQ=DAILY;COUNT=5000',
            'FREQ=DAILY;UNTIL=20261340',
            'FREQ=DAILY;FREQ=WEEKLY',
            'qualquer coisa',
        ];

        foreach ($invalid as $rule) {
            $this->actingAs($user, 'sanctum')->postJson('/api/v1/calendar', [
                'title' => 'Teste',
                'start_date' => '2026-11-03T22:00:00Z',
                'end_date' => '2026-11-03T23:00:00Z',
                'recurrence_rule' => $rule,
            ])->assertUnprocessable()->assertJsonValidationErrors('recurrence_rule');
        }
        $this->assertSame(0, CalendarEvent::count());

        $event = $this->series($user, '2026-11-03 19:00', '2026-11-03 20:00', 'FREQ=DAILY');
        $this->actingAs($user, 'sanctum')
            ->putJson("/api/v1/calendar/{$event->id}", ['recurrence_rule' => 'FREQ=SECONDLY'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('recurrence_rule');
        $this->actingAs($user, 'sanctum')
            ->putJson("/api/v1/calendar/{$event->id}", ['scope' => 'qualquer'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('scope');
        $this->assertSame('FREQ=DAILY', $event->fresh()->recurrence_rule);
    }

    public function test_supported_rule_is_saved_in_canonical_form(): void
    {
        $user = $this->user();

        $response = $this->actingAs($user, 'sanctum')->postJson('/api/v1/calendar', [
            'title' => 'Aula',
            'start_date' => '2026-11-03T22:00:00Z',
            'end_date' => '2026-11-03T23:00:00Z',
            'recurrence_rule' => 'RRULE:byday=tu;freq=weekly;interval=1',
        ])->assertCreated();

        $this->assertSame('FREQ=WEEKLY;BYDAY=TU', $response->json('data.recurrence_rule'));
    }

    // ── helpers ───────────────────────────────────────────────────────────────

    private function user(): User
    {
        return User::factory()->create(['timezone' => self::TZ]);
    }

    /** Local Brasília time → UTC string as stored. */
    private function utc(string $local): string
    {
        return CarbonImmutable::parse($local, self::TZ)->utc()->format('Y-m-d H:i:s');
    }

    private function series(User $user, string $localStart, string $localEnd, string $rule, array $extra = []): CalendarEvent
    {
        return CalendarEvent::factory()->create(array_merge([
            'user_id' => $user->id,
            'start_date' => $this->utc($localStart),
            'end_date' => $this->utc($localEnd),
            'recurrence_rule' => $rule,
        ], $extra));
    }

    private function allDaySeries(User $user, string $startDay, string $endDay, string $rule): CalendarEvent
    {
        return CalendarEvent::factory()->allDay()->create([
            'user_id' => $user->id,
            'start_date' => $startDay.' 00:00:00',
            'end_date' => $endDay.' 00:00:00',
            'recurrence_rule' => $rule,
        ]);
    }

    private function list(User $user, string $from, string $to): array
    {
        return $this->actingAs($user, 'sanctum')
            ->getJson("/api/v1/calendar?start_date={$from}&end_date={$to}")
            ->assertOk()
            ->json('data');
    }
}
