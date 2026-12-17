<?php

namespace App\Domains\Notes\Actions;

use App\Domains\Notes\Models\Note;
use App\Domains\Notes\Models\NoteTag;
use Illuminate\Support\Facades\DB;

/**
 * Partial update: only the fields present in the request change. The editor saves title/content
 * on its own and tags on their own; a missing field must never reset the others.
 */
final class UpdateNoteAction
{
    /**
     * @param  array{title?: ?string, content?: ?string, is_pinned?: bool, is_favorite?: bool, tag_ids?: array<int, string>}  $data
     */
    public function execute(Note $note, array $data): Note
    {
        $attributes = [];

        if (array_key_exists('title', $data)) {
            $attributes['title'] = $data['title'] ?? '';
        }
        if (array_key_exists('content', $data)) {
            $attributes['content'] = $data['content'];
        }
        if (array_key_exists('is_pinned', $data)) {
            $attributes['is_pinned'] = (bool) $data['is_pinned'];
        }
        if (array_key_exists('is_favorite', $data)) {
            $attributes['is_favorite'] = (bool) $data['is_favorite'];
        }

        DB::transaction(function () use ($note, $attributes, $data): void {
            if ($attributes !== []) {
                $note->update($attributes);
            }

            if (array_key_exists('tag_ids', $data)) {
                $tagIds = $data['tag_ids'] ?? [];
                $ownedTagIds = $tagIds === [] ? [] : NoteTag::where('user_id', $note->user_id)
                    ->whereIn('id', $tagIds)
                    ->pluck('id')
                    ->all();
                $note->tags()->sync($ownedTagIds);
            }
        });

        return $note->load('tags');
    }
}
