<?php

declare(strict_types=1);

namespace App\Support\Search;

/**
 * One piece of a search line's text, as a page draws it: the text, and whether it holds words that
 * matched, which the page marks. A template writes the text escaped.
 */
final readonly class TextPiece
{
    /**
     * @param  string  $text  The piece's text, never empty.
     * @param  bool  $marked  Whether it is marked.
     */
    public function __construct(
        public string $text,
        public bool $marked,
    ) {}
}
