<?php

declare(strict_types=1);

namespace App\Support\Portal;

use App\Enums\DocumentPieceType;

/**
 * One piece of a line of a document's text, as a page draws it (docs/design.md POR-15, SEC-19): its type,
 * its text, which a template writes escaped, and for a link the address, for a file or a picture the
 * file's id, which names it among the document's own files.
 */
final readonly class DocumentPiece
{
    /**
     * @param  DocumentPieceType  $type  What it is.
     * @param  string  $text  Its text: what is shown, or a picture's description.
     * @param  ?string  $address  A link's address; null for any other piece.
     * @param  ?string  $fileId  A file's or a picture's id among the document's files; null for any other piece.
     */
    public function __construct(
        public DocumentPieceType $type,
        public string $text,
        public ?string $address = null,
        public ?string $fileId = null,
    ) {}
}
