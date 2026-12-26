<?php

declare(strict_types=1);

namespace App\Http\Resources\Documents;

use App\Enums\Documents\DocumentBodyFormat;
use App\Models\Documents\Document as DocumentRecord;
use App\Models\Documents\DocumentVersion;
use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * A document named in another record's answer (CNT-7): one a program or a certification carries,
 * as the program, the certification, a session of the program, a registration for one or a holding of the
 * certification presents it. Its id, its title, its description and the number of the version it stands at, how that version's body
 * is drawn, so a client links one given as a PDF straight to its file, whether it must be signed, and the web
 * address of a link where the caller may read it; its body and its files are read by its own operation, which
 * asks who may read it.
 */
#[Example(['id' => 'Bs5kD8tL', 'title' => 'Shop safety agreement', 'description' => 'What every member agrees to before using the shops.', 'version' => 1, 'bodyFormat' => 'markdown', 'mustBeSigned' => true, 'linkUrl' => null])]
final readonly class DocumentSummary
{
    /**
     * @param  PublicId  $id  The document's id.
     * @param  string  $title  Its title, at the version it stands at.
     * @param  string  $description  What it is, one line, shown under its title wherever it is listed; empty for
     *                               none. It is the document's, not a version's.
     * @param  int  $version  The number of the version it stands at, from 1.
     * @param  DocumentBodyFormat  $bodyFormat  How the body of the version it stands at is drawn: `pdf` for one
     *                                          given as a PDF, whose file is read by readDocumentVersionPdf.
     * @param  bool  $mustBeSigned  Whether it must be signed: an agreement.
     * @param  ?string  $linkUrl  The web address of a document that is a link, written in ASCII, where the
     *                            caller may read the document; null for every other document, and where the
     *                            caller may not read it.
     */
    public function __construct(
        public PublicId $id,
        public string $title,
        public string $description,
        public int $version,
        public DocumentBodyFormat $bodyFormat,
        public bool $mustBeSigned,
        public ?string $linkUrl,
    ) {}

    /**
     * The summary of a document standing at a version.
     *
     * @param  DocumentRecord  $document  The document, saved.
     * @param  DocumentVersion  $current  The version it stands at.
     * @param  bool  $readable  Whether the caller may read the document, and so is given a link's address.
     */
    public static function of(DocumentRecord $document, DocumentVersion $current, bool $readable): self
    {
        return new self($document->publicId(), $current->title, $document->description, $current->number, $current->body_format, $document->mustBeSigned(), $readable ? $current->link_url : null);
    }
}
