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
 * Fetch a file of a document for everyone (docs/design.md CNT-1, CNT-3; decision 51 of the plan): the file
 * itself, as an attachment that must not be stored and is never shown as a page. Anyone may fetch it. A
 * file of a document for a set of people is answered not found here, as its document is.
 */
final readonly class ReadPublicDocumentFile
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
     * @return StoredFileDownload|Refusal A refusal with code `notFound` for a file of a document that is not for
     *                                    everyone, or `unavailable` when the file cannot be given now.
     */
    public function __invoke(Document|DocumentForAudience $documentId, DocumentFile|DocumentFileForAudience $documentFileId): StoredFileDownload|Refusal
    {
        if (! $documentId instanceof Document || ! $documentFileId instanceof DocumentFile || $documentId->retired_at !== null) {
            return StandardRefusals::notFound();
        }

        return $this->files->download($documentId, $documentFileId);
    }
}
