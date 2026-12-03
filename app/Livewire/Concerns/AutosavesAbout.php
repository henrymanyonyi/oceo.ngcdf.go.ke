<?php

namespace App\Livewire\Concerns;

use Illuminate\Support\Facades\Validator;

/**
 * Autosave of step 1 of a memo (3 December 2026): what is typed is saved to the draft as it is typed, so a
 * reload, a closed tab or a dropped connection loses nothing. It is quiet and never blocks: a field that is not
 * valid yet (too long, a category with no matching type) is left as last saved, and an unfinished field is saved
 * as it stands, because the "required" rules belong to Continue and Submit, not to a draft in progress.
 */
trait AutosavesAbout
{
    /** The time of the last autosave, shown beside the form. */
    public string $autosavedAt = '';

    /**
     * The fields that can be saved right now, from the form's own rules with "required" and "regex" relaxed.
     * A blank title or category is skipped (they are never empty on a saved draft); a blank purpose saves as ''.
     *
     * @param  array<string, mixed>  $rules
     * @param  list<string>  $keys
     * @return array<string, mixed>
     */
    protected function autosavableAbout(array $rules, array $keys): array
    {
        $attributes = [];

        foreach ($keys as $key) {
            $value = $this->{$key} ?? '';
            if (! isset($rules[$key]) || (in_array($key, ['title', 'activity_category_id'], true) && trim((string) $value) === '')) {
                continue;
            }

            $relaxed = array_values(array_filter((array) $rules[$key], fn ($rule) => ! (is_string($rule) && ($rule === 'required' || str_starts_with($rule, 'regex:')))));
            if (Validator::make([$key => $value], [$key => ['nullable', ...$relaxed]])->passes()) {
                $attributes[$key] = $key === 'purpose' ? (string) $value : ($value === '' ? null : $value);
            }
        }

        return $attributes;
    }
}
