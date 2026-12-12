<?php

declare(strict_types=1);

namespace App\Services\Documents;

use App\Contracts\Documents\DocumentLocks;
use App\Contracts\PathRecordResource;
use App\Enums\Catalogue\Permission;
use App\Http\Controllers\Api\Documents\ReadDocument;
use App\Http\Resources\Documents\Document as DocumentResource;
use App\Models\Documents\Document;
use App\Support\Api\Caller;
use App\Support\Api\ResolvedPath;
use App\Support\Documents\DocumentForAudience;

/**
 * A document as its read gives it to the caller, built again under the document's lock, for the check of a
 * write's `If-Match` (docs/design.md API-26, CNT-4): the lock every change to a document takes, then what
 * {@see ReadDocument} answers, nothing where the read would refuse: a caller who may not read the document drew
 * no version of it, and is asked no tag.
 */
final readonly class DocumentRecordResource implements PathRecordResource
{
    /** The path parameter that names a document. */
    public const string PARAMETER = 'documentId';

    /**
     * @param  DocumentLocks  $locks  The lock every change to a document takes.
     * @param  DocumentRepository  $repository  Whether the caller may read it.
     * @param  DocumentResources  $resources  The read's answer.
     */
    public function __construct(
        private DocumentLocks $locks,
        private DocumentRepository $repository,
        private DocumentResources $resources,
    ) {}

    /**
     * Lock the document the path names, and answer it as its read would.
     *
     * @param  ResolvedPath  $path  The path's records, the document among them.
     * @param  Caller  $caller  Who is calling.
     */
    #[\Override]
    public function lockAndGet(ResolvedPath $path, Caller $caller): ?DocumentResource
    {
        $named = $path->records[self::PARAMETER] ?? null;
        if (! $named instanceof Document && ! $named instanceof DocumentForAudience) {
            return null;
        }
        // Locked as the system's own act: who may write it is asked by the write itself, and who may read it here.
        $locked = $this->locks->lockForUpdate(DocumentForAudience::documentOf($named), null, Permission::MessagesDocumentEdit);
        if (! $locked instanceof Document) {
            return null;
        }

        return $this->repository->refusalToRead($caller, $locked) === null ? $this->resources->one($caller, $locked) : null;
    }
}
