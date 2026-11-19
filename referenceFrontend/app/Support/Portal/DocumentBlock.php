<?php

declare(strict_types=1);

namespace App\Support\Portal;

use App\Enums\DocumentBlockType;

/**
 * One block of a document's text, as a page draws it (docs/design.md POR-15, SEC-19): its type, a heading's
 * level, and its lines, each a list of pieces: a heading's one line, a list's items, a paragraph's lines.
 */
final readonly class DocumentBlock
{
    /**
     * @param  DocumentBlockType  $type  What it is.
     * @param  list<list<DocumentPiece>>  $lines  Its lines, each in pieces.
     * @param  int  $level  A heading's level, 1 to 3, as its # marks give it; 0 for any other block.
     */
    public function __construct(
        public DocumentBlockType $type,
        public array $lines,
        public int $level = 0,
    ) {}
}
