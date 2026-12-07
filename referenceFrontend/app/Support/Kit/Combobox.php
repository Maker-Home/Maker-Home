<?php

declare(strict_types=1);

namespace App\Support\Kit;

use App\ApiClient\MarkedText;
use App\ApiClient\TextMark;
use App\Support\Search\MarkedPieces;
use Illuminate\Support\HtmlString;

/**
 * The kit's search that offers rows to pick from as a person types (<x-combobox>, its rows
 * <x-combobox.rows> and each row <x-combobox.row>; public/assets/combobox.js; docs/codingStandards.md,
 * Pages). It holds the words the rows say of themselves, and marks in a row's words the letters that were
 * typed, as a line of the system's search marks what the server matched: each typed word, wherever it
 * stands in the text and whatever its case, in a `<mark>`, each piece escaped (MarkedPieces).
 *
 *     Combobox::marked('Sample Person', 'sam per')
 */
final readonly class Combobox
{
    /** The one row of a search that found nothing. */
    public const string NO_RESULTS = 'No results.';

    /** The line under the list that says which keys move and pick. */
    public const string KEYS = '↑ ↓ to move · Enter to pick · Esc to close';

    /** How many rows a source answers where the page names no other number. */
    public const int ROWS = 10;

    /** The values of `picks`: one thing, or a line of several. */
    public const array PICKS = ['one', 'many'];

    /** The values of `before`: nothing asked before the fewest letters, or the source's first rows as the box takes the focus. */
    public const array BEFORE = ['none', 'rows'];

    /**
     * The last row where the source has more than it drew.
     *
     * @param  int  $shown  How many rows it drew.
     */
    public static function more(int $shown): string
    {
        return 'More than '.$shown.'. Type more of the name.';
    }

    /**
     * A row's words as markup, the typed words marked in them.
     *
     * @param  string  $text  The words, as the API gave them.
     * @param  ?string  $words  What was typed; none marks nothing.
     */
    public static function marked(string $text, ?string $words): HtmlString
    {
        return MarkedPieces::html(new MarkedText($text, self::marks($text, $words ?? '')));
    }

    /**
     * Where each typed word stands in a text, counted in characters, in no case.
     *
     * @param  string  $text  The text.
     * @param  string  $words  What was typed, its words split at spaces.
     * @return list<TextMark> Every place of every word; MarkedPieces drops the overlaps.
     */
    private static function marks(string $text, string $words): array
    {
        $folded = mb_strtolower($text, 'UTF-8');
        $marks = [];
        foreach (preg_split('/\s+/u', mb_strtolower(trim($words), 'UTF-8'), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            $length = mb_strlen($word, 'UTF-8');
            $at = mb_strpos($folded, $word, 0, 'UTF-8');
            while ($at !== false) {
                $marks[] = new TextMark($at, $length);
                $at = mb_strpos($folded, $word, $at + $length, 'UTF-8');
            }
        }

        return $marks;
    }
}
