<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Documents;

use App\Http\Resources\Documents\Document as DocumentResource;
use App\Models\Documents\Document;
use App\Services\Documents\DocumentAuthors;
use App\Services\Documents\DocumentRepository;
use App\Services\Documents\DocumentResources;
use App\Support\Api\Caller;
use App\Support\Documents\DocumentForAudience;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Retire a document (docs/design.md CNT-1, CNT-4): it is shown to nobody from then on, its files are removed,
 * and it and every version of it are kept, for the admins who manage documents. Where it held files, taking
 * them off is a version of its own, with who retired it. A document retired already is answered as it is.
 */
final readonly class RetireDocument
{
    /**
     * @param  DocumentRepository  $repository  The documents.
     * @param  DocumentResources  $resources  The answer.
     * @param  DocumentAuthors  $authors  Who is retiring it.
     */
    public function __construct(
        private DocumentRepository $repository,
        private DocumentResources $resources,
        private DocumentAuthors $authors,
    ) {}

    /**
     * Retire it.
     *
     * @param  Request  $request  The request, which names the caller.
     * @param  Document|DocumentForAudience  $documentId  The document the path names.
     * @return DocumentResource|Refusal The permission function's refusal where the caller may not write the
     *                                  document as it now stands, or a refusal with code `unavailable` for a key
     *                                  while a version cannot keep it, or `documentInUse` for an agreement that
     *                                  holds memberships or that a certification or an area requires.
     */
    public function __invoke(Request $request, Document|DocumentForAudience $documentId): DocumentResource|Refusal
    {
        $by = $this->authors->of($request);
        if ($by instanceof Refusal) {
            return $by;
        }

        $retired = $this->repository->retire(DocumentForAudience::documentOf($documentId), $by, Caller::of($request));

        return $retired instanceof Refusal ? $retired : $this->resources->one(Caller::of($request), $retired);
    }
}
