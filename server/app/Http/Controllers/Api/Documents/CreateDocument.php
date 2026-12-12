<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Documents;

use App\Http\Requests\Documents\CreateDocumentRequest;
use App\Http\Resources\Documents\Document as DocumentAnswer;
use App\Services\Documents\DocumentAuthors;
use App\Services\Documents\DocumentRepository;
use App\Services\Documents\DocumentResources;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Make a document (docs/design.md CNT-1, CNT-4, CNT-6, CNT-7): its title and its body, kept as its first version
 * under the person who made it, and who may read it and whether it is listed in the menu, kept on the document. A document that was kept before is entered this way, by hand.
 * The idempotency key is required, so a document sent twice is made once.
 */
final readonly class CreateDocument
{
    /**
     * @param  DocumentRepository  $book  The documents.
     * @param  DocumentAuthors  $authors  Who is making it.
     * @param  DocumentResources  $answers  The answer.
     */
    public function __construct(
        private DocumentRepository $book,
        private DocumentAuthors $authors,
        private DocumentResources $answers,
    ) {}

    /**
     * Make it.
     *
     * @param  CreateDocumentRequest  $request  The document, and the request, which names the caller.
     * @return DocumentAnswer|Refusal A refusal with code `unknownReference` for an audience that names
     *                                nothing on record, or `unavailable` for a key while a version cannot keep it.
     */
    public function __invoke(CreateDocumentRequest $request): DocumentAnswer|Refusal
    {
        $by = $this->authors->of($request);
        if ($by instanceof Refusal) {
            return $by;
        }
        $document = $this->book->create($request->writing(), $request->audience(), $request->inMenu(), $by);

        return $document instanceof Refusal ? $document : $this->answers->one(Caller::of($request), $document);
    }
}
