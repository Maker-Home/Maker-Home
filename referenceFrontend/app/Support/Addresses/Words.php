<?php

declare(strict_types=1);

namespace App\Support\Addresses;

use Illuminate\Support\Str;

/**
 * The words of a title in an address (docs/design.md POR-24; docs/codingStandards.md, Pages): lowercase
 * letters and digits, a hyphen between the words and nothing else, at most {@see LENGTH} characters, and
 * nothing where nothing is left. A letter with an accent is written as its plain letter, and a title cut to
 * the length is cut between two words.
 */
final class Words
{
    /** The most characters the words of a title are. */
    public const int LENGTH = 80;

    /**
     * The words of a title.
     *
     * @param  string  $title  The title, as a person typed it.
     * @param  int  $length  The most characters the words may be.
     */
    public static function of(string $title, int $length = self::LENGTH): string
    {
        $words = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower(Str::ascii($title, 'en'))), '-');
        if (strlen($words) <= $length) {
            return $words;
        }
        $cut = substr($words, 0, $length + 1);
        $last = strrpos($cut, '-');

        return rtrim($last === false || $last === 0 ? substr($words, 0, $length) : substr($cut, 0, $last), '-');
    }
}
