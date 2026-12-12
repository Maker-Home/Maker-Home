<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Documents;

use App\Http\Resources\Documents\DocumentVersion;
use App\Models\Documents\Document;
use App\Models\Documents\DocumentVersion as DocumentVersionRecord;
use App\Services\Documents\DocumentRepository;
use App\Services\Documents\DocumentResources;
use App\Support\Documents\DocumentForAudience;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Read one version of a document (docs/design.md CNT-4, CNT-7, AGR-1): the whole document as that change left it,
 * how its body is drawn, its files, and who made it. It is read by whoever may read the document now, and by a
 * person signed in who signed it, for themselves or for a child, whoever the document is for now.
 */
final readonly class ReadDocumentVersion
{
    /**
     * @param  DocumentRepository  $repository  Whether the caller may read the version.
     * @param  DocumentResources  $resources  The answer.
     */
    public function __construct(
        private DocumentRepository $repository,
        private DocumentResources $resources,
    ) {}

    /**
     * The version.
     *
     * @param  Request  $request  The request, which names the caller.
     * @param  Document|DocumentForAudience  $documentId  The document the path names.
     * @param  DocumentVersionRecord  $documentVersionNumber  The version of it the path names.
     * @return DocumentVersion|Refusal A refusal as {@see ReadDocument} refuses the document, to a caller who did
     *                                 not sign the version.
     */
    public function __invoke(Request $request, Document|DocumentForAudience $documentId, DocumentVersionRecord $documentVersionNumber): DocumentVersion|Refusal
    {
        $document = DocumentForAudience::documentOf($documentId);

        return $this->repository->refusalToReadVersion($request, $document, $documentVersionNumber) ?? $this->resources->versions($document, [$documentVersionNumber])[0];
    }
}
