<?php

declare(strict_types=1);

namespace App\Support\Documents;

use App\Contracts\Permissions\AgreementManagedRecord;
use App\Contracts\Permissions\AudienceWhileRenewableRecord;
use App\Contracts\Permissions\CertificationStewardedRecord;
use App\Models\Documents\Document;
use App\Models\Documents\DocumentFile;
use App\Support\PeopleSets\PeopleSetChoice;

/**
 * A file of a document that is shown to a set of people, as a path names it (docs/design.md CNT-3, SEC-10):
 * files obey the document, so the file is a record for the document's set and is reached, and refused, exactly as
 * its document is. An id that names no file of such a document is given the same way, holding no file, so a
 * caller outside the set is refused as for the document whether the id names a file or not, and learns
 * nothing of which files the document holds; a caller who reaches the document is then answered not found
 * where it holds no file. A file
 * of a document for everyone, or of a retired one, is named by its plain record. It says whether its document
 * must be signed, and which certifications' stewards write it, as its document does, so whoever writes the
 * document writes its file. Its set is read as its
 * document's is, while what it follows can still be renewed (CNT-7).
 */
final readonly class DocumentFileForAudience implements AgreementManagedRecord, AudienceWhileRenewableRecord, CertificationStewardedRecord
{
    /**
     * @param  ?DocumentFile  $file  The file; null where the id names no file of the document.
     * @param  PeopleSetChoice  $audience  The set its document is for.
     * @param  bool  $onAgreement  Whether its document must be signed.
     * @param  ?Document  $document  Its document, which says whose stewards write it; null for none known.
     */
    public function __construct(
        public ?DocumentFile $file,
        public PeopleSetChoice $audience,
        public bool $onAgreement = false,
        public ?Document $document = null,
    ) {}

    /**
     * Whether the file's document must be signed.
     */
    #[\Override]
    public function mustBeSigned(): bool
    {
        return $this->onAgreement;
    }

    /**
     * The certifications whose stewards write the file's document.
     *
     * @return list<object>
     */
    #[\Override]
    public function stewardCertifications(): array
    {
        return $this->document?->stewardCertifications() ?? [];
    }

    /**
     * The document whose audience this is.
     */
    #[\Override]
    public function audienceDocument(): ?Document
    {
        return $this->document;
    }

    /**
     * The set of people the file's document is for.
     */
    #[\Override]
    public function audience(): PeopleSetChoice
    {
        return $this->audience;
    }

    /**
     * The file, whichever way a path named it; null where the id names no file of its document.
     *
     * @param  DocumentFile|self|MissingDocumentFile  $named  What the path's `documentFileId` was resolved to.
     */
    public static function fileOf(DocumentFile|self|MissingDocumentFile $named): ?DocumentFile
    {
        return match (true) {
            $named instanceof self => $named->file,
            $named instanceof MissingDocumentFile => null,
            default => $named,
        };
    }
}
