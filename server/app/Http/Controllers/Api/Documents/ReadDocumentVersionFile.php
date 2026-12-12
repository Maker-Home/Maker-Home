<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Documents;

use App\Models\Documents\Document;
use App\Models\Documents\DocumentVersion;
use App\Services\Documents\DocumentFiles;
use App\Services\Documents\DocumentRepository;
use App\Support\Api\StandardRefusals;
use App\Support\Documents\DocumentForAudience;
use App\Support\Documents\DocumentVersionFileInPath;
use App\Support\Files\StoredFileDownload;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Fetch a file as a version of a document held it (docs/design.md CNT-4, CNT-3, SEC-62): the bytes it held then, as
 * an attachment that must not be stored and is never shown as a page, where the body of a version a client draws
 * names it, whatever the document holds now.
 *
 * Anyone may call it, and who reads it is exactly who reads the version ({@see ReadDocumentVersion}): whoever may
 * read the document now, and a person signed in who signed the version. The version is judged before its files are
 * told, so to a caller refused the version an id that names no file of it is refused alike, and is not found only
 * to a caller given the version.
 */
final readonly class ReadDocumentVersionFile
{
    /**
     * @param  DocumentRepository  $repository  Whether the caller may read the version.
     * @param  DocumentFiles  $files  Gives the file.
     */
    public function __construct(
        private DocumentRepository $repository,
        private DocumentFiles $files,
    ) {}

    /**
     * The file.
     *
     * @param  Request  $request  The request, which names the caller.
     * @param  Document|DocumentForAudience  $documentId  The document the path names.
     * @param  DocumentVersion  $documentVersionNumber  The version of it the path names.
     * @param  DocumentVersionFileInPath  $documentFileId  The file of the version the path names, or what stands for an id that names none.
     * @return StoredFileDownload|Refusal A refusal as {@see ReadDocumentVersion} refuses the version; to a caller
     *                                    given it, `notFound` for an id that names no file of it, or `unavailable`
     *                                    when the file cannot be given now.
     */
    public function __invoke(Request $request, Document|DocumentForAudience $documentId, DocumentVersion $documentVersionNumber, DocumentVersionFileInPath $documentFileId): StoredFileDownload|Refusal
    {
        $document = DocumentForAudience::documentOf($documentId);
        $refused = $this->repository->refusalToReadVersion($request, $document, $documentVersionNumber);
        if ($refused !== null) {
            return $refused;
        }

        return $documentFileId->file === null ? StandardRefusals::notFound() : $this->files->downloadOfVersion($document, $documentFileId->file);
    }
}
