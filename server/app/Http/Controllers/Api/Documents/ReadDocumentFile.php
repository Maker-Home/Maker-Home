<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Documents;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Models\Documents\Document;
use App\Models\Documents\DocumentFile;
use App\Services\Documents\DocumentFiles;
use App\Services\Documents\DocumentRepository;
use App\Services\Permissions\RecordPermissions;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Documents\DocumentFileForAudience;
use App\Support\Documents\DocumentForAudience;
use App\Support\Documents\MissingDocumentFile;
use App\Support\Files\StoredFileDownload;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Fetch a file of a document (docs/design.md CNT-3): the file itself, as an attachment that must not be stored
 * and is never shown as a page, where the body of a document a client draws names it.
 *
 * Anyone may call it. Files obey the document, and the document is judged before the file is looked for: a
 * caller who may not read the document is refused as the document refuses them, a retired one included, so
 * on a document for a set of people an id that names no file of it is refused the same way to a caller
 * outside the set, who learns nothing of which ids are its files. To a caller who reads every document, a
 * file of a retired document is not found. The file's address holds its random id, which cannot be guessed.
 */
final readonly class ReadDocumentFile
{
    /**
     * @param  DocumentRepository  $repository  Whether the caller may read its document.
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
     * @param  DocumentFile|DocumentFileForAudience|MissingDocumentFile  $documentFileId  The file of it the path names, or what stands for an id that names none.
     * @return StoredFileDownload|Refusal A refusal as {@see ReadDocument} refuses the document, with code
     *                                    `permissionMissing` naming `messages.document.view` for a retired one;
     *                                    to a caller the document is given, `notFound` for an id that names no
     *                                    file of it or a file of a retired document; or `unavailable` when the
     *                                    file cannot be given now.
     */
    public function __invoke(Request $request, Document|DocumentForAudience $documentId, DocumentFile|DocumentFileForAudience|MissingDocumentFile $documentFileId): StoredFileDownload|Refusal
    {
        $document = DocumentForAudience::documentOf($documentId);
        $refused = $this->repository->refusalToRead(Caller::of($request), $document, $documentId instanceof DocumentForAudience ? $documentId->current : null);
        if ($refused !== null) {
            return $refused->code === RefusalCode::PermissionMissing ? RecordPermissions::notPermitted($request, Permission::MessagesDocumentView) : $refused;
        }
        if ($document->retired_at !== null) {
            return StandardRefusals::notFound();
        }
        $file = DocumentFileForAudience::fileOf($documentFileId);

        return $file === null ? StandardRefusals::notFound() : $this->files->download($document, $file);
    }
}
