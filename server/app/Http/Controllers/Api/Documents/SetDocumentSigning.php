<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Documents;

use App\Http\Requests\Documents\SetDocumentSigningRequest;
use App\Http\Resources\Documents\Document as DocumentResource;
use App\Models\Documents\Document;
use App\Services\Documents\DocumentRepository;
use App\Services\Documents\DocumentResources;
use App\Support\Api\Caller;
use App\Support\Documents\DocumentForAudience;
use App\Support\Refusal;

/**
 * Make a document one that must be signed, or set the terms of one that must be already (docs/design.md CNT-7,
 * AGR-1, AGR-4, MEM-6): a document that must be signed is an agreement, signed by whoever may read it, whoever it is for
 * and whatever files it holds. A link is never one. It belongs to the document, so no version is written. Terms that are the stored ones again
 * change nothing. Signing is turned on over the version the caller read, and is refused where the document has
 * moved past it.
 */
final readonly class SetDocumentSigning
{
    /**
     * @param  DocumentRepository  $repository  The documents.
     * @param  DocumentResources  $resources  The answer.
     */
    public function __construct(
        private DocumentRepository $repository,
        private DocumentResources $resources,
    ) {}

    /**
     * Set it.
     *
     * @param  SetDocumentSigningRequest  $request  The terms.
     * @param  Document|DocumentForAudience  $documentId  The document the path names.
     * @return DocumentResource|Refusal A refusal with code `documentRetired` for a retired document,
     *                                  `documentIsLink` for a link, `audienceExcludes` or `scopeExcludes` as
     *                                  {@see ReadDocument} refuses a caller who may not read the document, or
     *                                  `unavailable` while the server's update has not finished.
     */
    public function __invoke(SetDocumentSigningRequest $request, Document|DocumentForAudience $documentId): DocumentResource|Refusal
    {
        $document = $this->repository->setSigning(DocumentForAudience::documentOf($documentId), $request->requiredFor(), $request->signatureLifetimeDays(), Caller::of($request));

        return $document instanceof Refusal ? $document : $this->resources->one(Caller::of($request), $document);
    }
}
