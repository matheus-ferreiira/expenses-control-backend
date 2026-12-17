<?php

namespace Tests\Feature\Notes;

use App\Domains\Notes\Models\Note;
use App\Domains\Notes\Models\NoteTag;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class NotesListTest extends TestCase
{
    use RefreshDatabase;

    // ── paging ────────────────────────────────────────────────────────────────

    public function test_notes_beyond_the_first_page_are_reachable(): void
    {
        $user = User::factory()->create();
        Note::factory()->count(35)->create(['user_id' => $user->id]);

        $first = $this->actingAs($user, 'sanctum')->getJson('/api/v1/notes')->assertOk();
        $first->assertJsonCount(30, 'data')
            ->assertJsonPath('meta.total', 35)
            ->assertJsonPath('meta.current_page', 1)
            ->assertJsonPath('meta.last_page', 2);

        $second = $this->actingAs($user, 'sanctum')->getJson('/api/v1/notes?page=2')->assertOk();
        $second->assertJsonCount(5, 'data')->assertJsonPath('meta.current_page', 2);

        $ids = collect($first->json('data'))->pluck('id')
            ->merge(collect($second->json('data'))->pluck('id'));
        $this->assertCount(35, $ids->unique());
    }

    public function test_per_page_is_respected_and_capped(): void
    {
        $user = User::factory()->create();
        Note::factory()->count(12)->create(['user_id' => $user->id]);

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/notes?per_page=5&page=3')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.per_page', 5)
            ->assertJsonPath('meta.last_page', 3);

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/notes?per_page=101')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('per_page');
    }

    public function test_pinned_notes_come_first_then_most_recent(): void
    {
        $user = User::factory()->create();
        $old = Note::factory()->create(['user_id' => $user->id, 'updated_at' => now()->subDays(3)]);
        $recent = Note::factory()->create(['user_id' => $user->id, 'updated_at' => now()->subDay()]);
        $pinnedOld = Note::factory()->pinned()->create(['user_id' => $user->id, 'updated_at' => now()->subDays(10)]);

        $ids = $this->actingAs($user, 'sanctum')->getJson('/api/v1/notes')->assertOk()->json('data.*.id');

        $this->assertSame([$pinnedOld->id, $recent->id, $old->id], $ids);
    }

    // ── search ────────────────────────────────────────────────────────────────

    public function test_search_runs_on_the_server_over_title_and_content(): void
    {
        $user = User::factory()->create();
        // The match is the oldest note, outside the first page of 30.
        $byTitle = Note::factory()->create([
            'user_id' => $user->id,
            'title' => 'Reunião de condomínio',
            'content' => 'Pauta',
            'updated_at' => now()->subYear(),
        ]);
        $byContent = Note::factory()->create([
            'user_id' => $user->id,
            'title' => 'Lista',
            'content' => 'Levar a ata da REUNIÃO',
            'updated_at' => now()->subMonths(11),
        ]);
        Note::factory()->count(35)->create(['user_id' => $user->id, 'title' => 'Outra coisa', 'content' => 'Nada aqui']);

        $response = $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/notes?search='.urlencode('reunião'))
            ->assertOk()
            ->assertJsonPath('meta.total', 2);

        $this->assertEqualsCanonicalizing(
            [$byTitle->id, $byContent->id],
            $response->json('data.*.id'),
        );
    }

    public function test_search_treats_like_wildcards_as_text(): void
    {
        $user = User::factory()->create();
        $percent = Note::factory()->create(['user_id' => $user->id, 'title' => 'Meta 100% batida', 'content' => '']);
        Note::factory()->create(['user_id' => $user->id, 'title' => 'Meta 1000 batida', 'content' => '']);
        Note::factory()->create(['user_id' => $user->id, 'title' => 'a_b', 'content' => '']);
        Note::factory()->create(['user_id' => $user->id, 'title' => 'axb', 'content' => '']);

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/notes?search='.urlencode('0%'))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $percent->id);

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/notes?search=a_b')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.title', 'a_b');
    }

    public function test_search_never_returns_other_users_notes(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        Note::factory()->create(['user_id' => $other->id, 'title' => 'Senha do wifi']);

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/notes?search=wifi')
            ->assertOk()
            ->assertJsonCount(0, 'data')
            ->assertJsonPath('meta.total', 0);
    }

    // ── views (archived, favorites, pinned, tag) ──────────────────────────────

    public function test_archived_view_lists_archived_notes_from_the_server(): void
    {
        $user = User::factory()->create();
        Note::factory()->count(32)->create(['user_id' => $user->id]);
        $archived = Note::factory()->archived()->count(3)->create(['user_id' => $user->id]);

        // The query string carries booleans as text.
        $response = $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/notes?archived=true')
            ->assertOk()
            ->assertJsonPath('meta.total', 3);

        $this->assertEqualsCanonicalizing($archived->pluck('id')->all(), $response->json('data.*.id'));
        $this->assertTrue(collect($response->json('data'))->every(fn ($n) => $n['is_archived'] === true));

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/notes?archived=1')
            ->assertOk()
            ->assertJsonPath('meta.total', 3);

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/notes?archived=false')
            ->assertOk()
            ->assertJsonPath('meta.total', 32);
    }

    public function test_default_listing_excludes_archived_notes(): void
    {
        $user = User::factory()->create();
        $active = Note::factory()->create(['user_id' => $user->id]);
        Note::factory()->archived()->create(['user_id' => $user->id]);

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/notes')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $active->id);
    }

    public function test_favorite_pinned_and_tag_views_filter_on_the_server(): void
    {
        $user = User::factory()->create();
        $tag = NoteTag::factory()->create(['user_id' => $user->id]);

        Note::factory()->count(31)->create(['user_id' => $user->id]);
        $favorite = Note::factory()->create(['user_id' => $user->id, 'is_favorite' => true, 'updated_at' => now()->subYear()]);
        Note::factory()->archived()->create(['user_id' => $user->id, 'is_favorite' => true]);
        $pinned = Note::factory()->pinned()->create(['user_id' => $user->id]);
        Note::factory()->archived()->pinned()->create(['user_id' => $user->id]);
        $tagged = Note::factory()->create(['user_id' => $user->id, 'updated_at' => now()->subYear()]);
        $tagged->tags()->attach($tag->id);
        $archivedTagged = Note::factory()->archived()->create(['user_id' => $user->id]);
        $archivedTagged->tags()->attach($tag->id);

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/notes?is_favorite=true')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $favorite->id);

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/notes?is_pinned=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $pinned->id);

        $this->actingAs($user, 'sanctum')
            ->getJson("/api/v1/notes?tag_id={$tag->id}")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $tagged->id);
    }

    public function test_filtering_by_another_users_tag_returns_nothing(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $foreignTag = NoteTag::factory()->create(['user_id' => $other->id]);
        $foreignNote = Note::factory()->create(['user_id' => $other->id]);
        $foreignNote->tags()->attach($foreignTag->id);
        Note::factory()->create(['user_id' => $user->id]);

        $this->actingAs($user, 'sanctum')
            ->getJson("/api/v1/notes?tag_id={$foreignTag->id}")
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_invalid_filters_are_rejected(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/notes?archived=talvez&tag_id=nope&page=0')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['archived', 'tag_id', 'page']);
    }

    // ── counts for the sidebar ────────────────────────────────────────────────

    public function test_list_meta_carries_view_counts_from_the_server(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $work = NoteTag::factory()->create(['user_id' => $user->id, 'name' => 'trabalho']);
        $empty = NoteTag::factory()->create(['user_id' => $user->id, 'name' => 'vazia']);

        Note::factory()->count(33)->create(['user_id' => $user->id]);
        Note::factory()->count(2)->create(['user_id' => $user->id, 'is_favorite' => true]);
        Note::factory()->pinned()->create(['user_id' => $user->id]);
        $archived = Note::factory()->archived()->count(4)->create(['user_id' => $user->id, 'is_favorite' => true]);
        $archived->first()->tags()->attach($work->id);
        $tagged = Note::factory()->create(['user_id' => $user->id]);
        $tagged->tags()->attach($work->id);
        Note::factory()->create(['user_id' => $user->id])->delete();
        Note::factory()->count(6)->create(['user_id' => $other->id, 'is_favorite' => true]);

        // Counts ignore search and paging.
        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/notes?search=zzz-nada&page=1')
            ->assertOk()
            ->assertJsonPath('meta.total', 0)
            ->assertJsonPath('meta.counts.all', 37)
            ->assertJsonPath('meta.counts.favorites', 2)
            ->assertJsonPath('meta.counts.pinned', 1)
            ->assertJsonPath('meta.counts.archived', 4)
            ->assertJsonPath("meta.counts.tags.{$work->id}", 1)
            ->assertJsonPath("meta.counts.tags.{$empty->id}", 0);
    }

    public function test_tag_counts_are_an_object_when_there_are_no_tags(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user, 'sanctum')->getJson('/api/v1/notes')->assertOk();

        $this->assertStringContainsString('"tags":{}', $response->getContent());
        $response->assertJsonPath('meta.counts.all', 0);
    }

    // ── partial update keeps the fields that were not sent ────────────────────

    public function test_saving_text_keeps_pin_favorite_and_tags(): void
    {
        $user = User::factory()->create();
        $tag = NoteTag::factory()->create(['user_id' => $user->id]);
        $note = Note::factory()->pinned()->create(['user_id' => $user->id, 'is_favorite' => true]);
        $note->tags()->attach($tag->id);

        $this->actingAs($user, 'sanctum')
            ->patchJson("/api/v1/notes/{$note->id}", ['title' => 'Novo título', 'content' => 'Novo texto'])
            ->assertOk()
            ->assertJsonPath('data.is_pinned', true)
            ->assertJsonPath('data.is_favorite', true)
            ->assertJsonCount(1, 'data.tags');

        $fresh = $note->fresh();
        $this->assertSame('Novo título', $fresh->title);
        $this->assertTrue($fresh->is_pinned);
        $this->assertTrue($fresh->is_favorite);
        $this->assertSame(1, $fresh->tags()->count());
    }

    public function test_changing_tags_keeps_title_and_content(): void
    {
        $user = User::factory()->create();
        $tag = NoteTag::factory()->create(['user_id' => $user->id]);
        $note = Note::factory()->create(['user_id' => $user->id, 'title' => 'Ideias', 'content' => 'Texto longo']);

        $this->actingAs($user, 'sanctum')
            ->patchJson("/api/v1/notes/{$note->id}", ['tag_ids' => [$tag->id]])
            ->assertOk()
            ->assertJsonPath('data.title', 'Ideias')
            ->assertJsonPath('data.content', 'Texto longo');

        $this->actingAs($user, 'sanctum')
            ->patchJson("/api/v1/notes/{$note->id}", ['tag_ids' => []])
            ->assertOk()
            ->assertJsonCount(0, 'data.tags')
            ->assertJsonPath('data.title', 'Ideias');

        $this->assertSame('Texto longo', $note->fresh()->content);
    }

    public function test_user_cannot_update_another_users_note(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $note = Note::factory()->create(['user_id' => $other->id, 'title' => 'Dele']);

        $this->actingAs($user, 'sanctum')
            ->patchJson("/api/v1/notes/{$note->id}", ['title' => 'Meu'])
            ->assertForbidden();

        $this->assertSame('Dele', $note->fresh()->title);
    }
}
