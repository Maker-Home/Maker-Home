<?php

declare(strict_types=1);

namespace App\Support\Portal;

use App\Enums\PagePieceType;

/**
 * One piece of a line of a page's text, as a page draws it (docs/design.md POR-15, SEC-19): its type,
 * its text, which a template writes escaped, and for a link the address, for a file or a picture the
 * file's id, which names it among the page's own files.
 */
final readonly class PagePiece
{
    /**
     * @param  PagePieceType  $type  What it is.
     * @param  string  $text  Its text: what is shown, or a picture's description.
     * @param  ?string  $address  A link's address; null for any other piece.
     * @param  ?string  $fileId  A file's or a picture's id among the page's files; null for any other piece.
     */
    public function __construct(
        public PagePieceType $type,
        public string $text,
        public ?string $address = null,
        public ?string $fileId = null,
    ) {}
}
