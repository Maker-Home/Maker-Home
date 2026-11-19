<?php

declare(strict_types=1);

namespace App\Http\Resources\Documents;

use App\Support\PublicId;

/**
 * One version of a document, as the API gives it (docs/design.md CNT-4, CNT-7): the document's title, body and
 * files as that change left them, and who made the change. Who may read the document is the document's, in no
 * version. A version is never changed. A change to the document's
 * files is a version too: it says what the version before it says, and lists the files after the change.
 */
final readonly class DocumentVersion
{
    /**
     * @param  PublicId  $documentId  The document's id.
     * @param  int  $number  Its number, from 1, one more than the version before.
     * @param  string  $title  The title it gave the document.
     * @param  string  $body  The body it gave the document: plain text with marks, exactly as written.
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
        public array $files,
        public ?PublicId $madeByPersonId,
        public \DateTimeInterface $createdAt,
    ) {}
}
