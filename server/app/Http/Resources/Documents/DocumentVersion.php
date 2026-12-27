<?php

declare(strict_types=1);

namespace App\Http\Resources\Documents;

use App\Enums\Catalogue\Permission;
use App\Enums\Contract\StringFormat;
use App\Enums\Documents\DocumentBodyFormat;
use App\Http\Resources\Reference;
use App\Services\Documents\AttachedDocuments;
use App\Support\Contract\AtMost;
use App\Support\Contract\Example;
use App\Support\Contract\Format;
use App\Support\Contract\References;
use App\Support\Contract\ShownForRecord;
use App\Support\Contract\ShownWith;
use App\Support\PublicId;

/**
 * One version of a document, as the API gives it (CNT-4, CNT-7): the document's title, body and
 * files as that change left them, or the PDF it was given as, and on an agreement the day by which everyone signs it again. Who may read the document is the document's, in no
 * version. A version is never changed. A change to the document's
 * files is a version too: it says what the version before it says, and lists the files after the change.
 */
#[Example(['documentId' => 'Jx4pS9mC', 'number' => 2, 'title' => 'Shop safety agreement', 'body' => "# Shop safety\n\nI will wear eye protection in every shop.\n", 'bodyFormat' => 'markdown', 'linkUrl' => null, 'madeByPersonId' => 'Wd8fJ5kE', 'signAgainBy' => '2030-06-01', 'createdAt' => '2030-01-15T14:05:00Z', 'signed' => true])]
final readonly class DocumentVersion implements ShownForRecord
{
    /**
     * @param  PublicId  $documentId  The document's id.
     * @param  int  $number  Its number, from 1, one more than the version before.
     * @param  string  $title  The title it gave the document.
     * @param  string  $body  The body it gave the document, exactly as written; empty for a version given as a PDF.
     * @param  DocumentBodyFormat  $bodyFormat  How the body is drawn: `markdown`, as Markdown, which every text
     *                                          published is, `marks`, with the marks of a page, `plain`, exactly as
     *                                          typed, `pdf`, a version of an agreement given as a PDF, whose body is
     *                                          empty and whose whole is its PDF, or `link`, a link, whose body is
     *                                          empty. A version is always drawn as it was published.
     * @param  ?string  $linkUrl  The web address a link sends a person to, written in ASCII; null for every
     *                            other version.
     * @param  ?DocumentVersionPdf  $pdf  The PDF of a version given as one, its size and digest; null for text.
     * @param  list<DocumentVersionFile>  $files  The files the document held as it stood at this version, in the
     *                                            order they were first put, each read through the version.
     * @param  ?PublicId  $madeByPersonId  The person who made it; null where an integration key or the system did.
     *                                     Given only to a caller who reads every document, since a version is
     *                                     read by whoever may read its document, and by its signer.
     * @param  ?Reference  $madeByIntegrationKey  The integration key that made it, where a key did; null where a
     *                                            person or the system did. Given only to a caller who may see
     *                                            integration keys.
     * @param  ?string  $signAgainBy  The day by which everyone who signed an earlier version of the document must
     *                                sign this one. From that day, in the organization's time zone, a signature of
     *                                an earlier version does not count. Null where earlier signatures still count.
     * @param  \DateTimeInterface  $createdAt  When it was made.
     * @param  bool  $signed  Whether anyone has signed it, whatever has become of the signature since. A signed
     *                        version is never deleted, and one nobody signed may be, but for the current one
     *                        (removeDocumentVersion). Given to a caller who reads every document or who may delete
     *                        a version of this one, whoever manages agreements and a certification's stewards
     *                        among them, as the document is asked.
     * @param  ?object  $document  The document as a path names it, which a field shown with a permission is asked of;
     *                             not part of the answer.
     */
    public function __construct(
        public PublicId $documentId,
        public int $number,
        public string $title,
        public string $body,
        public DocumentBodyFormat $bodyFormat,
        public ?string $linkUrl,
        public ?DocumentVersionPdf $pdf,
        #[AtMost(AttachedDocuments::MOST)] public array $files,
        #[ShownWith(Permission::MessagesDocumentView, Permission::MessagesDocumentEdit)] public ?PublicId $madeByPersonId,
        #[References('integrationKey')] public ?Reference $madeByIntegrationKey,
        #[Format(StringFormat::Date)] public ?string $signAgainBy,
        public \DateTimeInterface $createdAt,
        #[ShownWith(Permission::MessagesDocumentView, Permission::MessagesDocumentVersionDelete, Permission::MessagesDocumentVersionMineDelete)] public bool $signed,
        private ?object $document = null,
    ) {}

    /**
     * The document, as a path names it: the fields shown with a permission are asked of it.
     */
    #[\Override]
    public function shownFor(): ?object
    {
        return $this->document;
    }
}
