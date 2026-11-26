<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Documents;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Documents\DocumentVersionList;
use App\Models\Documents\Document;
use App\Services\Documents\DocumentAnswers;
use App\Services\Documents\DocumentBook;
use App\Support\Documents\DocumentForAudience;
use App\Support\Refusal;

/**
 * List a document's versions (docs/design.md CNT-4): every change to it, each the whole document as that change
 * left it, with who made it, the first first. A retired document's versions are kept and listed.
 */
final readonly class ListDocumentVersions
{
    /**
     * @param  DocumentBook  $book  The documents and their versions.
     * @param  DocumentAnswers  $answers  The answer for each.
     */
    public function __construct(
        private DocumentBook $book,
        private DocumentAnswers $answers,
    ) {}

    /**
     * One page of the versions.
     *
     * @param  PagedListRequest  $request  The document.
     * @param  Document|DocumentForAudience  $documentId  The document the path names.
     * @return DocumentVersionList|Refusal A refusal with code `malformed` for a cursor this list did not give,
     *                                     or `permissionMissing` for the versions of a document that need not be
     *                                     signed to a caller who does not read every document.
     */
    public function __invoke(PagedListRequest $request, Document|DocumentForAudience $documentId): DocumentVersionList|Refusal
    {
        $document = DocumentForAudience::documentOf($documentId);
        $refused = $this->book->refusalToReadVersions($request, $document);
        if ($refused !== null) {
            return $refused;
        }
        $versions = $this->book->versions($document, $request->page());

        return $versions instanceof Refusal ? $versions : new DocumentVersionList($this->answers->versions($document, $versions->items), $versions->nextCursor, $versions->previousCursor, $versions->totalSize, $versions->totalSizeIsMore);
    }
}
