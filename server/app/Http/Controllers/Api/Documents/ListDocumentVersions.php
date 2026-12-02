<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Documents;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Documents\DocumentVersionList;
use App\Models\Documents\Document;
use App\Services\Documents\DocumentBook;
use App\Services\Documents\DocumentVersionsInclude;
use App\Support\Documents\DocumentForAudience;
use App\Support\Refusal;

/**
 * List a document's versions (docs/design.md CNT-4): every change to it, each the whole document as that change
 * left it, with who made it, the first first. A retired document's versions are kept and listed.
 */
final readonly class ListDocumentVersions
{
    /**
     * @param  DocumentBook  $book  Who reads a document's versions.
     * @param  DocumentVersionsInclude  $versions  The pages of the versions, as the document's include reads its first.
     */
    public function __construct(
        private DocumentBook $book,
        private DocumentVersionsInclude $versions,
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

        return $this->versions->page($document, $request->page());
    }
}
