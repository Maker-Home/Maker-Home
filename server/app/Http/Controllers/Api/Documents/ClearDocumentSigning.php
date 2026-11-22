<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Documents;

use App\Http\Resources\Documents\Document as DocumentAnswer;
use App\Models\Documents\Document;
use App\Services\Documents\DocumentAnswers;
use App\Services\Documents\DocumentBook;
use App\Support\Api\Caller;
use App\Support\Documents\DocumentForAudience;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Make a document one that need not be signed (docs/design.md CNT-7, AGR-1): its terms are cleared, and it stays
 * on file with every version. A document that need not be signed is answered as it stands.
 */
final readonly class ClearDocumentSigning
{
    /**
     * @param  DocumentBook  $book  The documents.
     * @param  DocumentAnswers  $answers  The answer.
     */
    public function __construct(
        private DocumentBook $book,
        private DocumentAnswers $answers,
    ) {}

    /**
     * Clear it.
     *
     * @param  Request  $request  The request, which names the caller.
     * @param  Document|DocumentForAudience  $documentId  The document the path names.
     * @return DocumentAnswer|Refusal A refusal with code `documentRetired` for a retired document,
     *                                `documentHasSignatures` for one that anyone has signed, `documentIsPdf` for
     *                                one that stands at a PDF, or `documentInUse` for an agreement that holds
     *                                memberships or that events ask as the waiver.
     */
    public function __invoke(Request $request, Document|DocumentForAudience $documentId): DocumentAnswer|Refusal
    {
        $document = $this->book->clearSigning(DocumentForAudience::documentOf($documentId), Caller::of($request));

        return $document instanceof Refusal ? $document : $this->answers->one(Caller::of($request), $document);
    }
}
