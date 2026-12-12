<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Documents;

use App\Http\Resources\Documents\Document as DocumentAnswer;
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
     * @param  DocumentRepository  $book  The documents.
     * @param  DocumentResources  $answers  The answer.
     */
    public function __construct(
        private DocumentRepository $book,
        private DocumentResources $answers,
    ) {}

    /**
     * Clear it.
     *
     * @param  Request  $request  The request, which names the caller.
     * @param  Document|DocumentForAudience  $documentId  The document the path names.
     * @return DocumentAnswer|Refusal A refusal with code `documentRetired` for a retired document,
     *                                `documentIsPdf` for one that stands at a PDF, or `documentInUse` for an
     *                                agreement that a certification or an area requires.
     */
    public function __invoke(Request $request, Document|DocumentForAudience $documentId): DocumentAnswer|Refusal
    {
        $document = $this->book->clearSigning(DocumentForAudience::documentOf($documentId), Caller::of($request));

        return $document instanceof Refusal ? $document : $this->answers->one(Caller::of($request), $document);
    }
}
