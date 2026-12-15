<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Documents;

use App\Http\Requests\Documents\ChangeDocumentRequest;
use App\Http\Resources\Documents\Document as DocumentResource;
use App\Models\Documents\Document;
use App\Services\Documents\DocumentRepository;
use App\Services\Documents\DocumentResources;
use App\Support\Api\Caller;
use App\Support\Documents\DocumentForAudience;
use App\Support\Refusal;

/**
 * Change a document's properties (docs/design.md CNT-1, CNT-7): its description, who may read it and whether
 * it is listed in the menu, each sent and nothing else. They belong to the document, so no version is written: the text is
 * published as a version by {@see PublishDocumentVersion}.
 */
final readonly class ChangeDocument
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
     * Change it.
     *
     * @param  ChangeDocumentRequest  $request  The change.
     * @param  Document|DocumentForAudience  $documentId  The document the path names.
     * @return DocumentResource|Refusal A refusal with code `documentRetired` for a retired document, or
     *                                  `unknownReference` for an audience that names nothing on record.
     */
    public function __invoke(ChangeDocumentRequest $request, Document|DocumentForAudience $documentId): DocumentResource|Refusal
    {
        $document = $this->repository->change(DocumentForAudience::documentOf($documentId), $request->change(), Caller::of($request));

        return $document instanceof Refusal ? $document : $this->resources->one(Caller::of($request), $document);
    }
}
