<?php

declare(strict_types=1);

namespace App\Http\Resources\Documents;

use App\Models\Documents\Document as DocumentRecord;
use App\Models\Documents\DocumentVersion;
use App\Support\PublicId;

/**
 * A document named in another record's answer (docs/design.md CNT-7): one a course or a certification carries,
 * as the course, the certification, a class of the course, a registration for one or a holding of the
 * certification presents it. Its id, its title at the version it stands at, and whether it must be signed; its
 * body and its files are read by its own operation, which asks who may read it.
 */
final readonly class DocumentSummary
{
    /**
     * @param  PublicId  $id  The document's id.
     * @param  string  $title  Its title, at the version it stands at.
     * @param  bool  $mustBeSigned  Whether it must be signed: an agreement.
     */
    public function __construct(
        public PublicId $id,
        public string $title,
        public bool $mustBeSigned,
    ) {}

    /**
     * The summary of a document standing at a version.
     *
     * @param  DocumentRecord  $document  The document, saved.
     * @param  DocumentVersion  $current  The version it stands at.
     */
    public static function of(DocumentRecord $document, DocumentVersion $current): self
    {
        return new self($document->publicId(), $current->title, $document->mustBeSigned());
    }
}
