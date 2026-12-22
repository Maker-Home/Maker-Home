<?php

declare(strict_types=1);

namespace App\Support\Kit;

/**
 * The rule of the kit's filter box (<x-filter-box>), which a page and public/assets/filterBox.js share: an
 * item is kept where every word of the search, in any case, stands somewhere in its text. With script the
 * script applies it as a person types; with script off the page applies it to the search sent and draws
 * every item it drops hidden, so the same items are shown either way.
 */
final class FilterBox
{
    /** The search's field in the page's address. */
    public const string FIELD = 'search';

    /**
     * Whether an item is kept for a search.
     *
     * @param  string  $text  The item's words, as its mark `data-mh-filter-text` holds them.
     * @param  string  $search  The search typed; an empty one keeps every item.
     */
    public static function keeps(string $text, string $search): bool
    {
        $text = mb_strtolower($text);
        foreach (preg_split('/\s+/u', mb_strtolower(trim($search)), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            if (! str_contains($text, $word)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The search a request sends: its field as text, trimmed; empty where it sends none.
     *
     * @param  string|array<array-key, mixed>|null  $sent  The field as the query holds it: an array where the address repeats it, null where it is not sent.
     */
    public static function searchOf(string|array|null $sent): string
    {
        return is_string($sent) ? trim($sent) : '';
    }
}
