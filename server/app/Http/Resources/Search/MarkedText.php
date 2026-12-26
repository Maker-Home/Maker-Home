<?php

declare(strict_types=1);

namespace App\Http\Resources\Search;

use App\Support\Contract\Example;
use App\Support\Search\MarkedText as Marked;

/**
 * A text of a search's line with the places to mark in it (ADM-13): the text as the record
 * holds it, never the engine's copy, and the places where it holds the words that matched. A client draws
 * each piece escaped.
 */
#[Example(['text' => 'Sam Member'])]
final readonly class MarkedText
{
    /**
     * @param  string  $text  The text, as the record holds it.
     * @param  list<TextMark>  $marks  The places to mark, in order, apart, each within the text.
     */
    public function __construct(
        public string $text,
        public array $marks,
    ) {}

    /**
     * The answer for one text.
     *
     * @param  Marked  $text  The text with its marks.
     */
    public static function of(Marked $text): self
    {
        return new self($text->text, array_map(TextMark::of(...), $text->marks));
    }
}
