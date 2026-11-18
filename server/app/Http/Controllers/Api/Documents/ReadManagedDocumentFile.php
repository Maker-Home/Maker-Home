<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Documents;

use App\Models\Documents\Document;
use App\Models\Documents\DocumentFile;
use App\Services\Documents\DocumentFiles;
use App\Support\Api\StandardRefusals;
use App\Support\Documents\DocumentFileForAudience;
use App\Support\Documents\DocumentForAudience;
use App\Support\Files\StoredFileDownload;
use App\Support\Refusal;

/**
 * Fetch a file of any document, for the admins who look after documents (docs/design.md CNT-3): the file itself,
 * as an attachment that must not be stored and is never shown as a page, whoever its document is for. Only
 * the bytes the document holds as it stands are given; a retired document holds none.
 */
final readonly class ReadManagedDocumentFile
{
    /**
     * @param  DocumentFiles  $files  Gives the file.
     */
    public function __construct(private DocumentFiles $files) {}

    /**
     * The file.
     *
     * @param  Document|DocumentForAudience  $documentId  The document the path names.
     * @param  DocumentFile|DocumentFileForAudience  $documentFileId  The file of it the path names.
     * @return StoredFileDownload|Refusal A refusal with code `notFound` for an id that names no file of the
     *                                    document or a file of a retired document, or `unavailable` when the file
     *                                    cannot be given now.
     */
    public function __invoke(Document|DocumentForAudience $documentId, DocumentFile|DocumentFileForAudience $documentFileId): StoredFileDownload|Refusal
    {
        $document = DocumentForAudience::documentOf($documentId);
        $file = DocumentFileForAudience::fileOf($documentFileId);
        if ($document->retired_at !== null || $file === null) {
            return StandardRefusals::notFound();
        }

        return $this->files->download($document, $file);
    }
}
