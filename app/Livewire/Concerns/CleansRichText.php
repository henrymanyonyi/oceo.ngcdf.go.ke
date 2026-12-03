<?php

namespace App\Livewire\Concerns;

use App\Models\Activity;
use App\Support\RichText;

/**
 * Before a memo form is validated, its formatted sections (the rich-text editor, 3 December 2026) are reduced to
 * what App\Support\RichText allows, so an editor left holding only an empty paragraph counts as empty and a
 * "required" rule means something. The service cleans again when it saves.
 */
trait CleansRichText
{
    protected function cleanRichText(): void
    {
        foreach (Activity::RICH_FIELDS as $field) {
            $this->{$field} = RichText::clean($this->{$field});
        }

        if (property_exists($this, 'memo_sections')) {
            $this->memo_sections = array_map(fn ($s) => array_merge($s, ['body' => RichText::clean((string) ($s['body'] ?? ''))]), $this->memo_sections);
        }
    }
}
