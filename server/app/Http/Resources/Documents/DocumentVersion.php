<?php

declare(strict_types=1);

namespace App\Http\Resources\Documents;

use App\Support\PublicId;

/**
 * One version of a document, as the API gives it (docs/design.md CNT-4): the whole document as that change left
 * it, its files included, and who made the change. A version is never changed. A change to the document's
 * files is a version too: it says what the version before it says, and lists the files after the change.
 */
final readonly class DocumentVersion
{
    /**
     * @param  PublicId  $documentId  The document's id.
     * @param  int  $number  Its number, from 1, one more than the version before.
     * @param  string  $title  The title it gave the document.
     * @param  string  $body  The body it gave the document: plain text with marks, exactly as written.
     * @param  ?DocumentAudience  $audience  Who it showed the document to; null for everyone.
     * @param  list<DocumentVersionFile>  $files  The files the document held as it stood at this version, in the
     *                                            order they were first put, each saying whether its bytes are
     *                                            still kept.
     * @param  ?PublicId  $madeByPersonId  The person who made it; null where an integration key did.
     * @param  \DateTimeInterface  $createdAt  When it was made.
     */
    public function __construct(
        public PublicId $documentId,
        public int $number,
        public string $title,
        public string $body,
        public ?DocumentAudience $audience,
        public array $files,
        public ?PublicId $madeByPersonId,
        public \DateTimeInterface $createdAt,
    ) {}
}
