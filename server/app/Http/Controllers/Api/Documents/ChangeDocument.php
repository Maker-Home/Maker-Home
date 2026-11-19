<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Documents;

use App\Http\Requests\Documents\ChangeDocumentRequest;
use App\Http\Resources\Documents\Document as DocumentAnswer;
use App\Models\Documents\Document;
use App\Services\Documents\DocumentAnswers;
use App\Services\Documents\DocumentBook;
use App\Support\Api\Caller;
use App\Support\Documents\DocumentForAudience;
use App\Support\Refusal;

/**
 * Change a document's properties (docs/design.md CNT-1, CNT-7): who may read it and whether it is listed in
 * the menu, each sent and nothing else. They belong to the document, so no version is written: the text is
 * published as a version by {@see PublishDocumentVersion}.
 */
final readonly class ChangeDocument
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
     * Change it.
     *
     * @param  ChangeDocumentRequest  $request  The change.
     * @param  Document|DocumentForAudience  $documentId  The document the path names.
     * @return DocumentAnswer|Refusal A refusal with code `documentRetired` for a retired document, or
     *                                `unknownReference` for an audience that names nothing on record.
     */
    public function __invoke(ChangeDocumentRequest $request, Document|DocumentForAudience $documentId): DocumentAnswer|Refusal
    {
        $document = $this->book->change(DocumentForAudience::documentOf($documentId), $request->change(), Caller::of($request));

        return $document instanceof Refusal ? $document : $this->answers->one(Caller::of($request), $document);
    }
}
