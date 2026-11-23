<?php

declare(strict_types=1);

namespace App\Http\Resources\Documents;

use App\Enums\Catalogue\Permission;
use App\Enums\Documents\DocumentBodyFormat;
use App\Http\Resources\Certifications\CertificationSummary;
use App\Http\Resources\Courses\CourseSummary;
use App\Support\Contract\Derived;
use App\Support\Contract\MayBeLeftOut;
use App\Support\Contract\ReadAlone;
use App\Support\Contract\ShownWith;
use App\Support\PublicId;

/**
 * A document, as the API gives it (docs/design.md CNT-1, CNT-2, CNT-4, CNT-7): one shape for its read, a row of
 * its list and every write to it. Its title and its version are the version it stands at; who may read it and
 * whether it is listed are the document's own, and so is whether it must be signed. Its body and its files, and the
 * courses and certifications it goes with, are given by the read alone; a link's web address wherever the
 * document is given. The body
 * is Markdown, or plain text with marks in a version written before Markdown, exactly as the admin wrote it,
 * markup included: a client draws what its format defines as markup of its own and shows everything else as
 * the text it is, never as markup (SEC-19). Whether its audience can
 * still be chosen is given only to a caller who holds the permission to read every document or to manage
 * documents.
 */
final readonly class Document
{
    /**
     * @param  PublicId  $id  The document's id.
     * @param  string  $title  Its title, at the version it stands at.
     * @param  int  $version  The number of the version it stands at, from 1.
     * @param  \DateTimeInterface  $changedAt  When that version was made.
     * @param  ?DocumentAudience  $audience  Who may read the document: a set of people, or null for everyone. It
     *                                       belongs to the document, so changing it writes no version.
     * @param  bool  $inMenu  Whether the document is listed on the portal's Documents list, which the main menu
     *                        opens, for the people who may read it. A document not listed is still read at its
     *                        address. False for a retired document, which is listed nowhere.
     * @param  ?DocumentSigning  $signing  Whether the document must be signed, and on what terms: null where it
     *                                     need not be. A document that must be signed is an agreement.
     * @param  ?\DateTimeInterface  $retiredAt  When it was retired; null while it is shown.
     * @param  DocumentYours  $yours  What the document is to the caller.
     * @param  ?bool  $audienceInUse  Whether its audience can still be chosen: false where it names a role since
     *                                retired or a plan no longer on record, so the document is shown to nobody
     *                                until its audience is changed. Given only to a caller who holds the
     *                                permission to read every document or to manage documents.
     * @param  ?string  $linkAddress  The web address of a document that is a link, at the version it stands at:
     *                                http or https, written in ASCII; null for every other document. Nothing
     *                                fetches it.
     * @param  ?string  $body  Its body, in its format, every line ended by a line feed. Given by the read alone.
     * @param  ?DocumentBodyFormat  $bodyFormat  How its body is drawn: `markdown`, as Markdown, which every text
     *                                           published now is, `marks`, with the marks of a page, `plain`,
     *                                           exactly as typed, as a version of an agreement from before
     *                                           agreements were documents is, or `pdf`, a version of an agreement
     *                                           given as a PDF, whose body is empty, or `link`, a link, whose body
     *                                           is empty. Given by the read alone.
     * @param  ?DocumentVersionPdf  $pdf  The PDF of the version it stands at, where that is given as one; null for
     *                                    text. Given by the read alone.
     * @param  ?list<DocumentFile>  $files  Its files, in the order they were first put. Given by the read alone.
     * @param  ?list<CourseSummary>  $courses  The courses it goes with, by name. Given by the read alone.
     * @param  ?list<CertificationSummary>  $certifications  The certifications it goes with, by name. Given by the read alone.
     */
    public function __construct(
        public PublicId $id,
        public string $title,
        public int $version,
        public \DateTimeInterface $changedAt,
        public ?DocumentAudience $audience,
        public bool $inMenu,
        public ?DocumentSigning $signing,
        public ?\DateTimeInterface $retiredAt,
        public DocumentYours $yours,
        #[ShownWith(Permission::MessagesDocumentViewAll, Permission::MessagesDocumentManage)] #[MayBeLeftOut] #[Derived] public ?bool $audienceInUse,
        public ?string $linkAddress,
        /** @var string Its body, in its format, every line ended by a line feed. Given by the read alone. */
        #[ReadAlone] public ?string $body = null,
        /** @var DocumentBodyFormat How its body is drawn: as Markdown, with the marks of a page, exactly as typed, `pdf`, given as a PDF with an empty body, or `link`, a link with an empty body. Given by the read alone. */
        #[ReadAlone] public ?DocumentBodyFormat $bodyFormat = null,
        /** @var ?DocumentVersionPdf The PDF of the version it stands at, its size and digest, where that is given as one; null for text. Given by the read alone. */
        #[ReadAlone] public ?DocumentVersionPdf $pdf = null,
        /** @var list<DocumentFile> Its files, in the order they were first put. Given by the read alone. */
        #[ReadAlone] public ?array $files = null,
        /** @var list<CourseSummary> The courses it goes with, by name: a handout of a class goes with its course. Given by the read alone. */
        #[ReadAlone] public ?array $courses = null,
        /** @var list<CertificationSummary> The certifications it goes with, by name: a tool's procedure goes with its certification. Given by the read alone. */
        #[ReadAlone] public ?array $certifications = null,
    ) {}
}
