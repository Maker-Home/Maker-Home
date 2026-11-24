<?php

declare(strict_types=1);

namespace App\Services\Documents;

use App\Contracts\Documents\DocumentLocks;
use App\Contracts\PermissionAnswer;
use App\Contracts\RateLimits\RefusedPermissions;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Models\Documents\Document;
use App\Support\Api\Caller;
use App\Support\Documents\DocumentForAudience;
use App\Support\Refusal;

/**
 * The lock on a document's row ({@see DocumentLocks}): the row is read again under `FOR UPDATE`, named as a path
 * would name it, a document for a set of people with its set, and the permission function is asked of it. A
 * refusal is counted as a security event, as the step for records counts its own, but for a document for a set
 * the caller is not in, which hides nothing. The certifications whose stewards write it are read again for the
 * row as it is locked, when the permission function first asks.
 */
final readonly class DocumentRowLocks implements DocumentLocks
{
    /**
     * @param  PermissionAnswer  $permissions  The permission function.
     * @param  DocumentVersions  $versions  The version a document stands at, and who may read it.
     * @param  RefusedPermissions  $refusals  Counts each refusal.
     * @param  AttachedDocuments  $attached  The certifications whose stewards write the document, read again for the row locked.
     */
    public function __construct(
        private PermissionAnswer $permissions,
        private DocumentVersions $versions,
        private RefusedPermissions $refusals,
        private AttachedDocuments $attached,
    ) {}

    /**
     * Take the lock, and ask again.
     *
     * @param  Document  $document  The document.
     * @param  ?Caller  $caller  Who is calling; null for the system's own act.
     * @param  Permission|list<Permission>  $permission  The permission the operation declares, or its every-record key and
     *                                                   its mine twin, either one answering.
     */
    #[\Override]
    public function lockToWrite(Document $document, ?Caller $caller, Permission|array $permission): Document|Refusal
    {
        $locked = $this->attached->readLater(Document::query()->whereKey($document->id)->lockForUpdate()->firstOrFail());
        if ($caller === null) {
            return $locked;
        }
        $answer = $this->permissions->forRecord($caller, $permission, $this->asNamed($locked));
        if ($answer === true) {
            return $locked;
        }
        if ($answer->code !== RefusalCode::AudienceExcludes) {
            $this->refusals->refusedPermission($caller->logName());
        }

        return $answer;
    }

    /**
     * A document as a path names it: with its set while it is for one and not retired, else its plain record.
     *
     * @param  Document  $document  The document.
     */
    private function asNamed(Document $document): Document|DocumentForAudience
    {
        if ($document->retired_at !== null) {
            return $document;
        }
        $current = $this->versions->current($document);
        $audience = $this->versions->audienceOf($document, $current);

        return $audience === null ? $document : new DocumentForAudience($document, $current, $audience);
    }
}
