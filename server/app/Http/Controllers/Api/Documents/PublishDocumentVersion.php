<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Documents;

use App\Http\Requests\Documents\PublishDocumentVersionRequest;
use App\Http\Resources\Documents\Document as DocumentResource;
use App\Models\Documents\Document;
use App\Services\Documents\DocumentAuthors;
use App\Services\Documents\DocumentRepository;
use App\Services\Documents\DocumentResources;
use App\Support\Api\Caller;
use App\Support\Documents\DocumentForAudience;
use App\Support\Refusal;

/**
 * Publish a version of a document (docs/design.md CNT-4, CNT-7): its whole text, kept as its next version with
 * the document's files as they stand, under the person who wrote it. The version before is kept as it was, and
 * a text that is the current version's again writes nothing. The idempotency key is required, so a version
 * sent twice is written once. A version of a document that must be signed may require everyone to sign it again
 * by a day after today, which the version keeps, and may be given as a PDF in place of its text (AGR-1).
 */
final readonly class PublishDocumentVersion
{
    /**
     * @param  DocumentRepository  $repository  The documents.
     * @param  DocumentAuthors  $authors  Who is publishing it.
     * @param  DocumentResources  $resources  The answer.
     */
    public function __construct(
        private DocumentRepository $repository,
        private DocumentAuthors $authors,
        private DocumentResources $resources,
    ) {}

    /**
     * Publish it.
     *
     * @param  PublishDocumentVersionRequest  $request  The text, and the request, which names the caller.
     * @param  Document|DocumentForAudience  $documentId  The document the path names.
     * @return DocumentResource|Refusal A refusal with code `documentRetired` for a retired document,
     *                                  `invalidArgument` for a day to sign again by on a document that need not be
     *                                  signed, `documentNotAgreement` for a PDF on one, `fileRefused` for a PDF
     *                                  that is not one or is too large, or `unavailable` for a key while a version
     *                                  cannot keep it, or when no storage plugin can take a PDF now.
     */
    public function __invoke(PublishDocumentVersionRequest $request, Document|DocumentForAudience $documentId): DocumentResource|Refusal
    {
        $by = $this->authors->of($request);
        if ($by instanceof Refusal) {
            return $by;
        }
        $document = DocumentForAudience::documentOf($documentId);
        $pdf = $request->pdf();
        $current = $pdf === null
            ? $this->repository->publish($document, $request->writing(), $by, $request->signAgainBy(), Caller::of($request))
            : $this->repository->publishPdf($document, $request->title(), $pdf, $by, $request->signAgainBy(), Caller::of($request));

        return $current instanceof Refusal ? $current : $this->resources->one(Caller::of($request), $document, $current);
    }
}
