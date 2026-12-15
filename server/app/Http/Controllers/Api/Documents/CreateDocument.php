<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Documents;

use App\Http\Requests\Documents\CreateDocumentRequest;
use App\Http\Resources\Documents\Document as DocumentResource;
use App\Services\Documents\DocumentAuthors;
use App\Services\Documents\DocumentRepository;
use App\Services\Documents\DocumentResources;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Make a document (docs/design.md CNT-1, CNT-4, CNT-6, CNT-7): its title and its body, kept as its first version
 * under the person who made it, and its description, who may read it and whether it is listed in the menu, kept on the document. A document that was kept before is entered this way, by hand.
 * The idempotency key is required, so a document sent twice is made once.
 */
final readonly class CreateDocument
{
    /**
     * @param  DocumentRepository  $repository  The documents.
     * @param  DocumentAuthors  $authors  Who is making it.
     * @param  DocumentResources  $resources  The answer.
     */
    public function __construct(
        private DocumentRepository $repository,
        private DocumentAuthors $authors,
        private DocumentResources $resources,
    ) {}

    /**
     * Make it.
     *
     * @param  CreateDocumentRequest  $request  The document, and the request, which names the caller.
     * @return DocumentResource|Refusal A refusal with code `unknownReference` for an audience that names
     *                                  nothing on record, or `unavailable` for a key while a version cannot keep it.
     */
    public function __invoke(CreateDocumentRequest $request): DocumentResource|Refusal
    {
        $by = $this->authors->of($request);
        if ($by instanceof Refusal) {
            return $by;
        }
        $document = $this->repository->create($request->writing(), $request->audience(), $request->inMenu(), $by, $request->description());

        return $document instanceof Refusal ? $document : $this->resources->one(Caller::of($request), $document);
    }
}
