<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Documents;

use App\Models\Documents\Document;
use App\Models\Documents\DocumentFile;
use App\Services\Documents\DocumentAuthors;
use App\Services\Documents\DocumentFiles;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Documents\DocumentFileForAudience;
use App\Support\Documents\DocumentForAudience;
use App\Support\Documents\MissingDocumentFile;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Remove a file from a document (docs/design.md CNT-1, CNT-3, CNT-4): it can no longer be fetched from the
 * document. A body that named it then names nothing, which a client shows as a missing file. Removing a file is a
 * change to the document, so the document stands at its next version, with who removed it; the versions that held
 * the file keep it, its bytes included, and it is read through them.
 */
final readonly class RemoveDocumentFile
{
    /**
     * @param  DocumentFiles  $files  The documents' files.
     * @param  DocumentAuthors  $authors  Who is removing it.
     */
    public function __construct(
        private DocumentFiles $files,
        private DocumentAuthors $authors,
    ) {}

    /**
     * Remove it.
     *
     * @param  Request  $request  The request, which names the caller.
     * @param  Document|DocumentForAudience  $documentId  The document the path names.
     * @param  DocumentFile|DocumentFileForAudience|MissingDocumentFile  $documentFileId  The file of it the path names, or what stands for an id that names none.
     * @return ?Refusal A refusal with code `notFound` for an id that names no file of the document,
     *                  `documentRetired` for a retired document, or `unavailable` for a key while a version
     *                  cannot keep it.
     */
    public function __invoke(Request $request, Document|DocumentForAudience $documentId, DocumentFile|DocumentFileForAudience|MissingDocumentFile $documentFileId): ?Refusal
    {
        $file = DocumentFileForAudience::fileOf($documentFileId);
        if ($file === null) {
            return StandardRefusals::notFound();
        }
        $by = $this->authors->of($request);
        if ($by instanceof Refusal) {
            return $by;
        }
        $removed = $this->files->remove(DocumentForAudience::documentOf($documentId), $file, $by, Caller::of($request));

        return $removed instanceof Refusal ? $removed : null;
    }
}
