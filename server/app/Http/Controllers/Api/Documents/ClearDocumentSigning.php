<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Documents;

use App\Http\Resources\Documents\Document as DocumentResource;
use App\Models\Documents\Document;
use App\Services\Documents\DocumentRepository;
use App\Services\Documents\DocumentResources;
use App\Support\Api\Caller;
use App\Support\Documents\DocumentForAudience;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Make a document one that need not be signed (docs/design.md CNT-7, AGR-1): its terms are cleared, and it stays
 * on file with every version and every signature, each naming the version that was signed. A document that need not be signed is answered as it stands.
 */
final readonly class ClearDocumentSigning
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
     * Clear it.
     *
     * @param  Request  $request  The request, which names the caller.
     * @param  Document|DocumentForAudience  $documentId  The document the path names.
     * @return DocumentResource|Refusal A refusal with code `documentRetired` for a retired document,
     *                                  `documentIsPdf` for one that stands at a PDF, or `documentInUse` for an
     *                                  agreement that a certification or an area requires.
     */
    public function __invoke(Request $request, Document|DocumentForAudience $documentId): DocumentResource|Refusal
    {
        $document = $this->repository->clearSigning(DocumentForAudience::documentOf($documentId), Caller::of($request));

        return $document instanceof Refusal ? $document : $this->resources->one(Caller::of($request), $document);
    }
}
