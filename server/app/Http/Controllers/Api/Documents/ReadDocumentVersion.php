<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Documents;

use App\Http\Resources\Documents\DocumentVersion;
use App\Models\Documents\Document;
use App\Models\Documents\DocumentVersion as DocumentVersionRecord;
use App\Services\Documents\DocumentAnswers;
use App\Services\Documents\DocumentBook;
use App\Support\Api\Caller;
use App\Support\Documents\DocumentForAudience;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Read one version of a document (docs/design.md CNT-4, AGR-1): the whole document as that change left it, how its
 * body is drawn, and who made it. Every version of a document that must be signed is read by anyone; any other
 * document's, by a caller who reads every document.
 */
final readonly class ReadDocumentVersion
{
    /**
     * @param  DocumentBook  $book  Whether the caller may read the document's versions.
     * @param  DocumentAnswers  $answers  The answer.
     */
    public function __construct(
        private DocumentBook $book,
        private DocumentAnswers $answers,
    ) {}

    /**
     * The version.
     *
     * @param  Request  $request  The request, which names the caller.
     * @param  Document|DocumentForAudience  $documentId  The document the path names.
     * @param  DocumentVersionRecord  $documentVersionNumber  The version of it the path names.
     * @return DocumentVersion|Refusal A refusal with code `permissionMissing` for a version of a document that need
     *                                 not be signed to a caller who does not read every document.
     */
    public function __invoke(Request $request, Document|DocumentForAudience $documentId, DocumentVersionRecord $documentVersionNumber): DocumentVersion|Refusal
    {
        $document = DocumentForAudience::documentOf($documentId);

        return $this->book->refusalToReadVersions(Caller::of($request), $document) ?? $this->answers->versions($document, [$documentVersionNumber])[0];
    }
}
