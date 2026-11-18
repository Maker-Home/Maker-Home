<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Documents;

use App\Http\Requests\Documents\ChangeDocumentRequest;
use App\Http\Resources\Documents\DocumentContent;
use App\Models\Documents\Document;
use App\Services\Documents\DocumentAnswers;
use App\Services\Documents\DocumentAuthors;
use App\Services\Documents\DocumentBook;
use App\Support\Documents\DocumentForAudience;
use App\Support\Refusal;

/**
 * Change a document (docs/design.md CNT-1, CNT-4): its title, its body or who it is shown to, each sent and
 * nothing else. The document as the change leaves it is kept as its next version, under the person who made
 * it, and the version before is kept as it was. A change that changes nothing makes no version.
 */
final readonly class ChangeDocument
{
    /**
     * @param  DocumentBook  $book  The documents.
     * @param  DocumentAuthors  $authors  Who is changing it.
     * @param  DocumentAnswers  $answers  The answer.
     */
    public function __construct(
        private DocumentBook $book,
        private DocumentAuthors $authors,
        private DocumentAnswers $answers,
    ) {}

    /**
     * Change it.
     *
     * @param  ChangeDocumentRequest  $request  The change, and the request, which names the caller.
     * @param  Document|DocumentForAudience  $documentId  The document the path names.
     * @return DocumentContent|Refusal A refusal with code `documentRetired` for a retired document, or
     *                                 `unknownReference` for an audience that names nothing on record.
     */
    public function __invoke(ChangeDocumentRequest $request, Document|DocumentForAudience $documentId): DocumentContent|Refusal
    {
        $document = DocumentForAudience::documentOf($documentId);
        $current = $this->book->change($document, $request->change(), $this->authors->of($request));

        return $current instanceof Refusal ? $current : $this->answers->content($document, $current);
    }
}
