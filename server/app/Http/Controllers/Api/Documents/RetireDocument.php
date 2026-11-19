<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Documents;

use App\Http\Resources\Documents\Document as DocumentAnswer;
use App\Models\Documents\Document;
use App\Services\Documents\DocumentAnswers;
use App\Services\Documents\DocumentAuthors;
use App\Services\Documents\DocumentBook;
use App\Support\Api\Caller;
use App\Support\Documents\DocumentForAudience;
use Illuminate\Http\Request;

/**
 * Retire a document (docs/design.md CNT-1, CNT-4): it is shown to nobody from then on, its files are removed,
 * and it and every version of it are kept, for the admins who manage documents. Where it held files, taking
 * them off is a version of its own, with who retired it. A document retired already is answered as it is.
 */
final readonly class RetireDocument
{
    /**
     * @param  DocumentBook  $book  The documents.
     * @param  DocumentAnswers  $answers  The answer.
     * @param  DocumentAuthors  $authors  Who is retiring it.
     */
    public function __construct(
        private DocumentBook $book,
        private DocumentAnswers $answers,
        private DocumentAuthors $authors,
    ) {}

    /**
     * Retire it.
     *
     * @param  Request  $request  The request, which names the caller.
     * @param  Document|DocumentForAudience  $documentId  The document the path names.
     */
    public function __invoke(Request $request, Document|DocumentForAudience $documentId): DocumentAnswer
    {
        return $this->answers->one(Caller::of($request), $this->book->retire(DocumentForAudience::documentOf($documentId), $this->authors->of($request)));
    }
}
