<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Documents;

use App\Enums\Documents\DocumentBodyFormat;
use App\Models\Documents\Document;
use App\Models\Documents\DocumentVersion;
use App\Services\Documents\DocumentBook;
use App\Services\Documents\DocumentVersionPdfs;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Documents\DocumentForAudience;
use App\Support\Files\StoredFileDownload;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Fetch the PDF of a version of a document given as one (docs/design.md AGR-1, AGR-2, SEC-17): the file itself, as
 * an attachment of type PDF that must not be stored and is never shown as a page, exactly as it was published and
 * signed. Who may read it is exactly who may read the version: anyone, with no credential, on an agreement, a
 * retired one included; any other document's, a caller who reads every document. A version of text has no PDF.
 */
final readonly class ReadDocumentVersionPdf
{
    /**
     * @param  DocumentBook  $book  Whether the caller may read the document's versions.
     * @param  DocumentVersionPdfs  $pdfs  Gives the file.
     */
    public function __construct(
        private DocumentBook $book,
        private DocumentVersionPdfs $pdfs,
    ) {}

    /**
     * The file.
     *
     * @param  Request  $request  The request, which names the caller.
     * @param  Document|DocumentForAudience  $documentId  The document the path names.
     * @param  DocumentVersion  $documentVersionNumber  The version of it the path names.
     * @return StoredFileDownload|Refusal A refusal with code `permissionMissing` for a version of a document that
     *                                    need not be signed to a caller who does not read every document,
     *                                    `notFound` for a version of text, or `unavailable` when the file cannot
     *                                    be given now.
     */
    public function __invoke(Request $request, Document|DocumentForAudience $documentId, DocumentVersion $documentVersionNumber): StoredFileDownload|Refusal
    {
        $refused = $this->book->refusalToReadVersions(Caller::of($request), DocumentForAudience::documentOf($documentId));
        if ($refused !== null) {
            return $refused;
        }

        return $documentVersionNumber->body_format === DocumentBodyFormat::Pdf ? $this->pdfs->download($documentVersionNumber) : StandardRefusals::notFound();
    }
}
