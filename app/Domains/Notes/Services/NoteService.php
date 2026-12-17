<?php

namespace App\Domains\Notes\Services;

use App\Domains\Notes\Actions\CreateNoteAction;
use App\Domains\Notes\Actions\UpdateNoteAction;
use App\Domains\Notes\DTOs\NoteDTO;
use App\Domains\Notes\Models\Note;
use App\Domains\Notes\Models\NoteTag;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;

final class NoteService
{
    public function __construct(
        private readonly CreateNoteAction $createNote,
        private readonly UpdateNoteAction $updateNote,
    ) {}

    public const DEFAULT_PER_PAGE = 30;

    /**
     * One page of notes for a view (active or archived, optionally pinned/favorite/tag) and search.
     * Order: pinned first, then most recently edited; `id` breaks ties so pages never overlap.
     */
    public function list(User $user, array $filters = []): LengthAwarePaginator
    {
        $query = Note::forUser($user->id)->with('tags');

        if (! empty($filters['archived'])) {
            $query->archived();
        } else {
            $query->active();
        }

        if (! empty($filters['is_pinned'])) {
            $query->pinned();
        }

        if (! empty($filters['is_favorite'])) {
            $query->favorite();
        }

        if (! empty($filters['tag_id'])) {
            $query->whereHas('tags', fn ($q) => $q->where('note_tags.id', $filters['tag_id']));
        }

        $term = trim((string) ($filters['search'] ?? ''));
        if ($term !== '') {
            // LIKE works on MySQL (case- and accent-insensitive with the default collation).
            $pattern = '%'.$this->escapeLike($term).'%';
            $query->where(function ($q) use ($pattern) {
                $q->where('title', 'like', $pattern)
                    ->orWhere('content', 'like', $pattern);
            });
        }

        return $query
            ->orderByDesc('is_pinned')
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->paginate((int) ($filters['per_page'] ?? self::DEFAULT_PER_PAGE));
    }

    /**
     * How many notes each sidebar view has, independent of search and paging.
     *
     * @return array{all: int, favorites: int, pinned: int, archived: int, tags: object}
     */
    public function counts(User $user): array
    {
        $notes = fn () => Note::forUser($user->id);

        $tagCounts = NoteTag::forUser($user->id)
            ->withCount(['notes' => fn ($q) => $q->active()])
            ->get()
            ->mapWithKeys(fn (NoteTag $tag) => [$tag->id => (int) $tag->notes_count])
            ->all();

        return [
            'all' => $notes()->active()->count(),
            'favorites' => $notes()->active()->favorite()->count(),
            'pinned' => $notes()->active()->pinned()->count(),
            'archived' => $notes()->archived()->count(),
            // Object so an empty map is `{}` in JSON, not `[]`.
            'tags' => (object) $tagCounts,
        ];
    }

    public function create(User $user, NoteDTO $dto): Note
    {
        return $this->createNote->execute($user, $dto);
    }

    /**
     * @param  array<string, mixed>  $data  validated fields; absent fields keep their value
     */
    public function update(Note $note, array $data): Note
    {
        return $this->updateNote->execute($note, $data);
    }

    public function delete(Note $note): void
    {
        $note->delete();
    }

    public function pin(Note $note, bool $pin): Note
    {
        $note->update(['is_pinned' => $pin]);

        return $note->load('tags');
    }

    public function favorite(Note $note, bool $favorite): Note
    {
        $note->update(['is_favorite' => $favorite]);

        return $note->load('tags');
    }

    public function archive(Note $note, bool $archive): Note
    {
        $note->update(['archived_at' => $archive ? now() : null]);

        return $note->load('tags');
    }

    public function touch(Note $note): Note
    {
        if ($note->last_viewed_at === null || $note->last_viewed_at->diffInMinutes(now()) >= 5) {
            $note->update(['last_viewed_at' => now()]);
        }

        return $note;
    }

    // Tags

    public function listTags(User $user): Collection
    {
        return NoteTag::forUser($user->id)->orderBy('name')->get();
    }

    public function createTag(User $user, array $data): NoteTag
    {
        return NoteTag::create([...$data, 'user_id' => $user->id]);
    }

    public function updateTag(NoteTag $tag, array $data): NoteTag
    {
        $tag->update($data);

        return $tag;
    }

    public function deleteTag(NoteTag $tag): void
    {
        $tag->delete();
    }

    /** Typed `%` and `_` are searched literally, not as wildcards. */
    private function escapeLike(string $term): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term);
    }
}
