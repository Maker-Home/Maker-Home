<?php

declare(strict_types=1);

namespace App\Http\Resources\Search;

use App\Support\Search\SearchMark;

/**
 * One place to mark in a text of a search's line (docs/design.md ADM-13), counted in characters.
 */
final readonly class TextMark
{
    /**
     * @param  int  $start  The character the mark starts at, from 0.
     * @param  int  $length  How many characters it marks, from 1.
     */
    public function __construct(
        public int $start,
        public int $length,
    ) {}

    /**
     * The answer for one mark.
     *
     * @param  SearchMark  $mark  The mark.
     */
    public static function of(SearchMark $mark): self
    {
        return new self($mark->start, $mark->length);
    }
}
