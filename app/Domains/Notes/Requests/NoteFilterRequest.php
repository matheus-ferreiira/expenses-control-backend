<?php

namespace App\Domains\Notes\Requests;

use App\Http\Requests\BaseFormRequest;

class NoteFilterRequest extends BaseFormRequest
{
    private const BOOLEAN_FILTERS = ['is_pinned', 'is_favorite', 'archived'];

    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:255'],
            'tag_id' => ['nullable', 'uuid'],
            'is_pinned' => ['nullable', 'boolean'],
            'is_favorite' => ['nullable', 'boolean'],
            'archived' => ['nullable', 'boolean'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }

    /**
     * Query strings carry booleans as text ("true"/"false"), which the boolean rule rejects.
     */
    protected function prepareForValidation(): void
    {
        $normalized = [];

        foreach (self::BOOLEAN_FILTERS as $key) {
            $value = $this->query($key);
            if (! is_string($value)) {
                continue;
            }

            $bool = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($bool !== null) {
                $normalized[$key] = $bool;
            }
        }

        if ($normalized !== []) {
            $this->merge($normalized);
        }
    }
}
