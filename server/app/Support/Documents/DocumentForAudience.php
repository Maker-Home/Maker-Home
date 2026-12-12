<?php

declare(strict_types=1);

namespace App\Support\Documents;

use App\Contracts\Permissions\AgreementManagedRecord;
use App\Contracts\Permissions\AudienceWhileRenewableRecord;
use App\Contracts\Permissions\CertificationStewardedRecord;
use App\Models\Documents\Document;
use App\Models\Documents\DocumentVersion;
use App\Services\Documents\DocumentPathResolver;
use App\Support\PeopleSets\PeopleSetChoice;

/**
 * A document that is for a set of people, as a path or a list names it (docs/design.md CNT-1, CNT-2, CNT-7): the
 * document, the version it stands at, and the set, which is the document's own audience and in no version.
 *
 * It is a record for a set of people, so the permission function reaches it through `audience` for a
 * caller in the set, and refuses any other with `audienceExcludes`, naming the set, since a document is no
 * person's record and its being there is no secret. A document for everyone, and a retired one, is named by
 * its plain record instead ({@see DocumentPathResolver}), which no relationship reaches: a document for
 * everyone is read by every caller, and a retired one only by a caller who reads every document. It says whether
 * the document must be signed, as the document does, so no caller has to know which way the path named it.
 * Its set is read while what it follows can still be renewed (CNT-7): the holders of a certification read it
 * while their holding is current, due for renewal or expired, and not once it has lapsed or been revoked. The
 * read, the list and search each ask the permission function of this record, so each reads the set so.
 */
final readonly class DocumentForAudience implements AgreementManagedRecord, AudienceWhileRenewableRecord, CertificationStewardedRecord
{
    /**
     * @param  Document  $document  The document, not retired.
     * @param  DocumentVersion  $current  The version it stands at.
     * @param  PeopleSetChoice  $audience  The set the document is for.
     */
    public function __construct(
        public Document $document,
        public DocumentVersion $current,
        public PeopleSetChoice $audience,
    ) {}

    /**
     * The document whose audience this is.
     */
    #[\Override]
    public function audienceDocument(): Document
    {
        return $this->document;
    }

    /**
     * The set of people the document is for.
     */
    #[\Override]
    public function audience(): PeopleSetChoice
    {
        return $this->audience;
    }

    /**
     * Whether the document must be signed.
     */
    #[\Override]
    public function mustBeSigned(): bool
    {
        return $this->document->mustBeSigned();
    }

    /**
     * The certifications whose stewards write the document, as the document reads them.
     *
     * @return list<object>
     */
    #[\Override]
    public function stewardCertifications(): array
    {
        return $this->document->stewardCertifications();
    }

    /**
     * The document, whichever way a path named it.
     *
     * @param  Document|self  $named  What the path's `documentId` was resolved to.
     */
    public static function documentOf(Document|self $named): Document
    {
        return $named instanceof self ? $named->document : $named;
    }
}
