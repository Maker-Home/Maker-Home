<?php

declare(strict_types=1);

namespace App\Http\Resources\Documents;

use App\Enums\Catalogue\Permission;
use App\Enums\Contract\StringFormat;
use App\Enums\Documents\DocumentBodyFormat;
use App\Support\Contract\Format;
use App\Support\Contract\ShownWith;
use App\Support\PublicId;

/**
 * One version of a document, as the API gives it (docs/design.md CNT-4, CNT-7): the document's title, body and
 * files as that change left them, or the PDF it was given as, and on an agreement the day by which everyone signs it again. Who may read the document is the document's, in no
 * version. A version is never changed. A change to the document's
 * files is a version too: it says what the version before it says, and lists the files after the change.
 */
final readonly class DocumentVersion
{
    /**
     * @param  PublicId  $documentId  The document's id.
     * @param  int  $number  Its number, from 1, one more than the version before.
     * @param  string  $title  The title it gave the document.
     * @param  string  $body  The body it gave the document, exactly as written; empty for a version given as a PDF.
     * @param  DocumentBodyFormat  $bodyFormat  How the body is drawn: `markdown`, as Markdown, which every text
     *                                          published now is, `marks`, with the marks of a page, `plain`,
     *                                          exactly as typed, as a version of an agreement from before agreements
     *                                          were documents is, or `pdf`, a version of an agreement given as a PDF,
     *                                          whose body is empty and whose whole is its PDF, or `link`, a link,
     *                                          whose body is empty. A version is always drawn as it was published.
     * @param  ?string  $linkAddress  The web address a link sends a person to, written in ASCII; null for every
     *                                other version.
     * @param  ?DocumentVersionPdf  $pdf  The PDF of a version given as one, its size and digest; null for text.
     * @param  list<DocumentVersionFile>  $files  The files the document held as it stood at this version, in the
     *                                            order they were first put, each saying whether its bytes are
     *                                            still kept.
     * @param  ?PublicId  $madeByPersonId  The person who made it; null where an integration key or the system did.
     *                                     Given only to a caller who reads every document, since a version of an
     *                                     agreement is read by anyone.
     * @param  ?PublicId  $madeByIntegrationKeyId  The integration key that made it, where a key did; null where a
     *                                             person or the system did. Given only to a caller who may see
     *                                             integration keys.
     * @param  ?string  $signAgainBy  The day by which everyone who signed an earlier version of the document must
     *                                sign this one. From that day, in the organization's time zone, a signature of
     *                                an earlier version no longer counts. Null where earlier signatures still count.
     * @param  \DateTimeInterface  $createdAt  When it was made.
     */
    public function __construct(
        public PublicId $documentId,
        public int $number,
        public string $title,
        public string $body,
        public DocumentBodyFormat $bodyFormat,
        public ?string $linkAddress,
        public ?DocumentVersionPdf $pdf,
        public array $files,
        #[ShownWith(Permission::MessagesDocumentView, Permission::MessagesDocumentVersionCreate, Permission::MessagesDocumentVersionMineCreate)] public ?PublicId $madeByPersonId,
        #[ShownWith(Permission::SystemIntegrationKeyView)] public ?PublicId $madeByIntegrationKeyId,
        #[Format(StringFormat::Date)] public ?string $signAgainBy,
        public \DateTimeInterface $createdAt,
    ) {}
}
