<?php

declare(strict_types=1);

namespace App\Support\Documents;

use App\Contracts\Permissions\AudienceRecord;
use App\Models\Documents\Document;
use App\Models\Documents\DocumentVersion;
use App\Services\Documents\DocumentPathResolver;
use App\Support\PeopleSets\PeopleSetChoice;

/**
 * A document that is shown to a set of people, as a path names it (docs/design.md CNT-1, CNT-2): the document and
 * the version it stands at, which names the set.
 *
 * It is a record for a set of people, so the permission function reaches it through `audience` for a
 * caller in the set, and refuses any other with `audienceExcludes`, naming the set, since a document is no
 * person's record and its being there is no secret (decision 52 of the plan). A document for everyone, and a
 * retired one, is named by its plain record instead ({@see DocumentPathResolver}), which no relationship
 * reaches: a document for everyone is read at its public address, and a retired one by nobody but an admin.
 */
final readonly class DocumentForAudience implements AudienceRecord
{
    /**
     * @param  Document  $document  The document, not retired.
     * @param  DocumentVersion  $current  The version it stands at, which names a set.
     * @param  PeopleSetChoice  $audience  The set that version names.
     */
    public function __construct(
        public Document $document,
        public DocumentVersion $current,
        public PeopleSetChoice $audience,
    ) {}

    /**
     * The set of people the document is for.
     */
    #[\Override]
    public function audience(): PeopleSetChoice
    {
        return $this->audience;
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
