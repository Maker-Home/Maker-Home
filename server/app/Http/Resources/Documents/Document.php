<?php

declare(strict_types=1);

namespace App\Http\Resources\Documents;

use App\Contracts\Includes\RecordIncludeName;
use App\Enums\Catalogue\Permission;
use App\Enums\Documents\DocumentBodyFormat;
use App\Enums\Documents\DocumentInclude;
use App\Http\Resources\Reference;
use App\Services\Documents\AttachedDocuments;
use App\Support\Contract\AtMost;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\Contract\IncludeDependent;
use App\Support\Contract\MayBeLeftOut;
use App\Support\Contract\ReadAlone;
use App\Support\Contract\References;
use App\Support\Contract\ShownWith;
use App\Support\Includes\Included;
use App\Support\PublicId;

/**
 * A document, as the API gives it (CNT-1, CNT-2, CNT-4, CNT-7): one shape for its read, a row of
 * its list and every write to it. Its title and its version are the version it stands at; its description, who may read it and
 * whether it is listed are the document's own, and so is whether it must be signed. Its body and its files, and the
 * programs and certifications it goes with, are given by the read alone; a link's web address and how its body is
 * drawn wherever the document is given, so a list links a document given as a PDF straight to its file. The body
 * is Markdown, or plain text with marks where the version's format says so, exactly as the admin wrote it,
 * markup included: a client draws what its format defines as markup of its own and shows everything else as
 * the text it is, never as markup (SEC-19). Whether its audience can
 * still be chosen is given only to a caller who holds the permission to read every document or to manage
 * documents.
 */
#[Example(['id' => 'Bs5kD8tL', 'title' => 'Shop safety agreement', 'description' => 'What every member agrees to before using the shops.', 'version' => 2, 'changedAt' => '2030-03-02T19:40:00Z', 'inMenu' => true, 'retiredAt' => null, 'audienceInUse' => true, 'linkUrl' => null, 'bodyFormat' => 'markdown', 'body' => "# Shop safety\n\nI will wear eye protection in every shop.\n", 'includable' => ['versions'], 'includeWaiting' => []])]
final readonly class Document
{
    /**
     * @param  PublicId  $id  The document's id.
     * @param  string  $title  Its title, at the version it stands at.
     * @param  string  $description  What it is, one line, shown under its title wherever it is listed; empty for
     *                               none. It is the document's, not a version's.
     * @param  int  $version  The number of the version it stands at, from 1.
     * @param  \DateTimeInterface  $changedAt  When that version was made.
     * @param  ?DocumentAudience  $audience  Who may read the document: a set of people, or null for everyone. It
     *                                       belongs to the document, so changing it writes no version.
     * @param  bool  $inMenu  Whether the document is listed in the menu, for the people who may read it (POR-15).
     *                        A document not listed is still read at its address. False for a retired document,
     *                        which is listed nowhere.
     * @param  ?DocumentSigning  $signing  Whether the document must be signed, and on what terms: null where it
     *                                     need not be. A document that must be signed is an agreement.
     * @param  ?\DateTimeInterface  $retiredAt  When it was retired; null while it is shown.
     * @param  DocumentYours  $yours  What the document is to the caller.
     * @param  ?bool  $audienceInUse  Whether its audience can still be chosen: false where it names a role since
     *                                retired or a plan not on record, so the document is shown to nobody
     *                                until its audience is changed. Given only to a caller who holds the
     *                                permission to read every document or to manage documents.
     * @param  ?string  $linkUrl  The web address of a document that is a link, at the version it stands at:
     *                            http or https, written in ASCII; null for every other document. Nothing
     *                            fetches it.
     * @param  DocumentBodyFormat  $bodyFormat  How its body is drawn, at the version it stands at: `markdown`, as
     *                                          Markdown, which every text published is, `marks`, with the marks of a
     *                                          page, `plain`, exactly as typed, `pdf`, a version given as a PDF,
     *                                          whose body is empty, or `link`, a link, whose body is empty.
     * @param  ?string  $body  Its body, in its format, every line ended by a line feed. Given by the read alone.
     * @param  ?DocumentVersionPdf  $pdf  The PDF of the version it stands at, where that is given as one; null for
     *                                    text. Given by the read alone.
     * @param  ?list<DocumentFile>  $files  Its files, in the order they were first put. Given by the read alone.
     * @param  ?list<Reference>  $programs  The programs it goes with, by name. Given by the read alone.
     * @param  ?list<Reference>  $certifications  The certifications it goes with, by name. Given by the read alone.
     * @param  ?array<string, object>  $included  Each include asked for and given, under its name: the first page of its list, in that list's own answer (API-25). Given only by a read that sent `include`, and empty where none was given.
     * @param  ?list<DocumentInclude>  $includable  Every include this caller may be given for this document, asked for or not, one that waits among them (API-25). Given only by a read that sent `include`.
     * @param  ?list<DocumentInclude>  $includeWaiting  The includes asked for that are held back until the caller confirms it is them: by the second factor while their roles' powers are not live, or by a reauthentication (API-25). Given only by a read that sent `include`.
     */
    public function __construct(
        public PublicId $id,
        public string $title,
        public string $description,
        public int $version,
        public \DateTimeInterface $changedAt,
        public ?DocumentAudience $audience,
        public bool $inMenu,
        public ?DocumentSigning $signing,
        public ?\DateTimeInterface $retiredAt,
        public DocumentYours $yours,
        #[ShownWith(Permission::MessagesDocumentView, Permission::MessagesDocumentEdit)] #[MayBeLeftOut] #[Derived] public ?bool $audienceInUse,
        public ?string $linkUrl,
        public DocumentBodyFormat $bodyFormat,
        /** @var string Its body, in its format, every line ended by a line feed. Given by the read alone. */
        #[ReadAlone] public ?string $body = null,
        /** @var ?DocumentVersionPdf The PDF of the version it stands at, its size and digest, where that is given as one; null for text. Given by the read alone. */
        #[ReadAlone] public ?DocumentVersionPdf $pdf = null,
        /** @var list<DocumentFile> Its files, in the order they were first put. Given by the read alone. */
        #[ReadAlone] #[AtMost(AttachedDocuments::MOST)] public ?array $files = null,
        /** @var list<Reference> The programs it goes with, by name: a handout of a session goes with its program. Given by the read alone. */
        #[ReadAlone] #[References('program')] public ?array $programs = null,
        /** @var list<Reference> The certifications it goes with, by name: a tool's procedure goes with its certification. Given by the read alone. */
        #[ReadAlone] #[References('certification')] public ?array $certifications = null,
        /** @var array<string, object> */
        #[IncludeDependent(DocumentInclude::class)] public ?array $included = null,
        /** @var list<DocumentInclude> */
        #[IncludeDependent(DocumentInclude::class)] public ?array $includable = null,
        /** @var list<DocumentInclude> */
        #[IncludeDependent(DocumentInclude::class)] public ?array $includeWaiting = null,
    ) {}

    /**
     * The document with what its read gives beside it for the includes named.
     *
     * @param  Included  $included  What the reader of includes gave.
     */
    public function withIncluded(Included $included): self
    {
        return clone ($this, [
            'included' => $included->values,
            'includable' => self::recordIncludes($included->includable),
            'includeWaiting' => self::recordIncludes($included->waiting),
        ]);
    }

    /**
     * The includes of a document among some names, in their order.
     *
     * @param  list<RecordIncludeName>  $names  The names.
     * @return list<DocumentInclude>
     */
    private static function recordIncludes(array $names): array
    {
        return array_values(array_filter($names, static fn (RecordIncludeName $name): bool => $name instanceof DocumentInclude));
    }
}
