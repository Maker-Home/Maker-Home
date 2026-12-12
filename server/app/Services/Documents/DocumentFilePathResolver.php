<?php

declare(strict_types=1);

namespace App\Services\Documents;

use App\Contracts\PathRecordResolver;
use App\Models\Documents\Document;
use App\Models\Documents\DocumentFile;
use App\Models\Documents\DocumentVersion;
use App\Support\Documents\DocumentFileForAudience;
use App\Support\Documents\DocumentForAudience;
use App\Support\Documents\DocumentVersionFileInPath;
use App\Support\Documents\MissingDocumentFile;

/**
 * Resolves `documentFileId` in a path (docs/design.md SEC-10, CNT-3): a file of the document the path named before
 * it, by its public id. Files obey the document, so a file of a document shown to a set of people is given as
 * {@see DocumentFileForAudience}, reached as its document is, and a file of any other document as its plain record. On
 * a document shown to a set, an id that names no file of it, another document's file included, is given the same
 * way holding no file, so a caller outside the set is refused as for the document and learns nothing of which
 * ids are its files; on any other document such an id is given as {@see MissingDocumentFile}, so the public read
 * judges the document before it answers that there is no such file, and a caller it refuses the document, a
 * retired one among them, is refused alike whether or not the id names a file. Under a version of the document,
 * the id names a file the version held, and {@see DocumentVersionFilePathResolver} answers it.
 */
final readonly class DocumentFilePathResolver implements PathRecordResolver
{
    /**
     * @param  DocumentFiles  $files  The documents' files.
     * @param  DocumentVersionFilePathResolver  $versionFiles  The files a version held, where the path names a version.
     */
    public function __construct(
        private DocumentFiles $files,
        private DocumentVersionFilePathResolver $versionFiles,
    ) {}

    /**
     * The file an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  The document, under `documentId`, and the version of it under
     *                                                 `documentVersionNumber` where the path names one.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): DocumentFile|DocumentFileForAudience|MissingDocumentFile|DocumentVersionFileInPath|null
    {
        $named = $resolvedBefore['documentId'] ?? null;
        if (! $named instanceof Document && ! $named instanceof DocumentForAudience) {
            return null;
        }
        $version = $resolvedBefore['documentVersionNumber'] ?? null;
        if ($version instanceof DocumentVersion) {
            return $this->versionFiles->resolve($value, $version);
        }
        $file = $this->files->find(DocumentForAudience::documentOf($named), $value);
        if ($named instanceof DocumentForAudience) {
            return new DocumentFileForAudience($file, $named->audience, $named->mustBeSigned(), $named->document);
        }

        // The document is judged before its files are told: the operation answers an id of no file of it.
        return $file?->namedOn($named->mustBeSigned(), $named) ?? new MissingDocumentFile;
    }

    /**
     * The record it is a part of: it narrows to the `documentId` before it, and answers another's as none.
     */
    #[\Override]
    public function parentParameter(): string
    {
        return 'documentId';
    }
}
