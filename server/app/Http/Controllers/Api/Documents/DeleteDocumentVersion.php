<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Documents;

use App\Models\Documents\Document;
use App\Models\Documents\DocumentVersion;
use App\Services\Documents\DocumentRepository;
use App\Support\Api\Caller;
use App\Support\Documents\DocumentForAudience;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Delete a version of a document (docs/design.md AGR-1, CNT-4): one nobody has signed and that is not current, with
 * the files it held and its PDF. A signed version is never deleted, whatever has become of the signature since, and
 * the current one is not, so a new version is published first. The numbers of the other versions stay. It is asked
 * of whoever may publish a version of the document, and recorded in the audit as every delete is. A version
 * deleted already is not found, so a delete sent again changes nothing.
 */
final readonly class DeleteDocumentVersion
{
    /**
     * @param  DocumentRepository  $repository  The documents and their versions.
     */
    public function __construct(private DocumentRepository $repository) {}

    /**
     * Delete it.
     *
     * @param  Request  $request  The request, which names the caller.
     * @param  Document|DocumentForAudience  $documentId  The document the path names.
     * @param  DocumentVersion  $documentVersionNumber  The version of it the path names.
     * @return ?Refusal A refusal with code `documentRetired` for a retired document, `documentVersionCurrent` for
     *                  the version the document stands at, or `documentVersionSigned` for a version anyone has
     *                  signed.
     */
    public function __invoke(Request $request, Document|DocumentForAudience $documentId, DocumentVersion $documentVersionNumber): ?Refusal
    {
        $deleted = $this->repository->deleteVersion(DocumentForAudience::documentOf($documentId), $documentVersionNumber, Caller::of($request));

        return $deleted instanceof Refusal ? $deleted : null;
    }
}
