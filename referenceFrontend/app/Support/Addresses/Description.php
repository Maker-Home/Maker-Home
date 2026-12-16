<?php

declare(strict_types=1);

namespace App\Support\Addresses;

/**
 * The sentence a public page gives a search engine to show under its title (docs/design.md POR-24;
 * docs/codingStandards.md, Pages, the page shell): a record's description as plain text, cut at its first
 * sentence or at {@see LENGTH} characters, whichever comes first, a cut between two words ending in an
 * ellipsis; the given words where the description is empty.
 */
final class Description
{
    /** The most characters the sentence is. */
    public const int LENGTH = 160;

    /**
     * The sentence.
     *
     * @param  string|null  $text  The description as plain text, as the API's `descriptionText` gives it.
     * @param  string  $otherwise  The sentence where the description is empty.
     */
    public static function of(?string $text, string $otherwise): string
    {
        $flat = trim((string) preg_replace('/\s+/u', ' ', $text ?? ''));
        if ($flat === '') {
            return $otherwise;
        }
        $first = preg_match('/^.+?[.!?](?=\s|$)/u', $flat, $found) === 1 ? $found[0] : $flat;
        if (mb_strlen($first) <= self::LENGTH) {
            return $first;
        }
        $cut = mb_substr($first, 0, self::LENGTH - 1);
        $space = mb_strrpos($cut, ' ');

        return rtrim($space === false ? $cut : mb_substr($cut, 0, $space), ' ,;:').'…';
    }
}
