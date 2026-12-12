<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Documents;

use App\Enums\Documents\DocumentBodyFormat;
use App\Models\Documents\Document;
use App\Models\Documents\DocumentVersion;
use App\Services\Documents\DocumentRepository;
use App\Services\Documents\DocumentVersionPdfs;
use App\Support\Api\StandardRefusals;
use App\Support\Documents\DocumentForAudience;
use App\Support\Files\StoredFileDownload;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Fetch the PDF of a version of a document given as one (docs/design.md AGR-1, AGR-2, SEC-17): the file itself, as
 * an attachment of type PDF that must not be stored and is never shown as a page, exactly as it was published and
 * signed. Who may read it is exactly who may read the version: whoever may read the document now, and a person
 * signed in who signed the version. A version of text has no PDF.
 */
final readonly class ReadDocumentVersionPdf
{
    /**
     * @param  DocumentRepository  $repository  Whether the caller may read the version.
     * @param  DocumentVersionPdfs  $pdfs  Gives the file.
     */
    public function __construct(
        private DocumentRepository $repository,
        private DocumentVersionPdfs $pdfs,
    ) {}

    /**
     * The file.
     *
     * @param  Request  $request  The request, which names the caller.
     * @param  Document|DocumentForAudience  $documentId  The document the path names.
     * @param  DocumentVersion  $documentVersionNumber  The version of it the path names.
     * @return StoredFileDownload|Refusal A refusal as {@see ReadDocumentVersion} refuses the version; to a caller
     *                                    given it, `notFound` for a version of text, or `unavailable` when the file
     *                                    cannot be given now.
     */
    public function __invoke(Request $request, Document|DocumentForAudience $documentId, DocumentVersion $documentVersionNumber): StoredFileDownload|Refusal
    {
        $refused = $this->repository->refusalToReadVersion($request, DocumentForAudience::documentOf($documentId), $documentVersionNumber);
        if ($refused !== null) {
            return $refused;
        }

        return $documentVersionNumber->body_format === DocumentBodyFormat::Pdf ? $this->pdfs->download($documentVersionNumber) : StandardRefusals::notFound();
    }
}
