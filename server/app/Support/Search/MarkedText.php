<?php

declare(strict_types=1);

namespace App\Support\Search;

/**
 * A text of a line of a search result, with the places to mark in it (docs/design.md ADM-13): the text is
 * drawn from the record, never from the engine's copy, and the marks are where it holds the words that
 * matched. A client draws each piece escaped.
 */
final readonly class MarkedText
{
    /**
     * @param  string  $text  The text, as the record holds it.
     * @param  list<SearchMark>  $marks  The places to mark, in order, none overlapping another or passing
     *                                   the end of the text.
     *
     * @throws \InvalidArgumentException When a mark passes the end, overlaps the one before or is out of order.
     */
    public function __construct(
        public string $text,
        public array $marks = [],
    ) {
        $end = 0;
        $length = mb_strlen($text);
        foreach ($marks as $mark) {
            if ($mark->start < $end || $mark->start + $mark->length > $length) {
                throw new \InvalidArgumentException('The marks of a text are in order, apart and within it.');
            }
            $end = $mark->start + $mark->length;
        }
    }

    /**
     * A text with a mark on each word of it that begins with one of the words given, matched without regard
     * to case: the words an engine said matched, or those typed where it says none. The mark covers the
     * part of the text's word that the given word matches, so typing "mak" marks "Mak" of "Maker".
     *
     * @param  string  $text  The text, as the record holds it.
     * @param  list<string>  $words  The words to mark.
     */
    public static function marking(string $text, array $words): self
    {
        $wanted = [];
        foreach ($words as $word) {
            foreach (preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($word), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $piece) {
                $wanted[$piece] = mb_strlen($piece);
            }
        }
        if ($wanted === [] || preg_match_all('/[\p{L}\p{N}]+/u', $text, $found, PREG_OFFSET_CAPTURE) === false) {
            return new self($text);
        }
        arsort($wanted);
        $marks = [];
        foreach ($found[0] as [$word, $byteOffset]) {
            $lower = mb_strtolower($word);
            foreach ($wanted as $piece => $pieceLength) {
                if (str_starts_with($lower, (string) $piece)) {
                    $marks[] = new SearchMark(mb_strlen(substr($text, 0, $byteOffset)), min($pieceLength, mb_strlen($word)));

                    break;
                }
            }
        }

        return new self($text, $marks);
    }
}
