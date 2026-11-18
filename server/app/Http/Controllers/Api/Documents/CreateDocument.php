<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Documents;

use App\Http\Requests\Documents\CreateDocumentRequest;
use App\Http\Resources\Documents\DocumentContent;
use App\Services\Documents\DocumentAnswers;
use App\Services\Documents\DocumentAuthors;
use App\Services\Documents\DocumentBook;
use App\Support\Refusal;

/**
 * Make a document (docs/design.md CNT-1, CNT-4, CNT-6): its title, its body and who it is shown to, kept as its
 * first version under the person who made it. A document that was kept before is entered this way, by hand.
 * The idempotency key is required, so a document sent twice is made once.
 */
final readonly class CreateDocument
{
    /**
     * @param  DocumentBook  $book  The documents.
     * @param  DocumentAuthors  $authors  Who is making it.
     * @param  DocumentAnswers  $answers  The answer.
     */
    public function __construct(
        private DocumentBook $book,
        private DocumentAuthors $authors,
        private DocumentAnswers $answers,
    ) {}

    /**
     * Make it.
     *
     * @param  CreateDocumentRequest  $request  The document, and the request, which names the caller.
     * @return DocumentContent|Refusal A refusal with code `unknownReference` for an audience that names
     *                                 nothing on record.
     */
    public function __invoke(CreateDocumentRequest $request): DocumentContent|Refusal
    {
        $document = $this->book->create($request->writing(), $this->authors->of($request));

        return $document instanceof Refusal ? $document : $this->answers->content($document);
    }
}
