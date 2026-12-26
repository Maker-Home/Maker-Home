<?php

declare(strict_types=1);

namespace App\Http\Resources\Search;

use App\Support\Contract\Example;
use App\Support\Search\SearchMark;

/**
 * One place to mark in a text of a search's line (ADM-13), counted in characters.
 */
#[Example(['start' => 0, 'length' => 3])]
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
