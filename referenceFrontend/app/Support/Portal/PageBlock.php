<?php

declare(strict_types=1);

namespace App\Support\Portal;

use App\Enums\PageBlockType;

/**
 * One block of a page's text, as a page draws it (docs/design.md POR-15, SEC-19): its type, a heading's
 * level, and its lines, each a list of pieces: a heading's one line, a list's items, a paragraph's lines.
 */
final readonly class PageBlock
{
    /**
     * @param  PageBlockType  $type  What it is.
     * @param  list<list<PagePiece>>  $lines  Its lines, each in pieces.
     * @param  int  $level  A heading's level, 1 to 3, as its # marks give it; 0 for any other block.
     */
    public function __construct(
        public PageBlockType $type,
        public array $lines,
        public int $level = 0,
    ) {}
}
