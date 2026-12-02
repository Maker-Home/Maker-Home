<?php

declare(strict_types=1);

namespace App\Services\Documents;

use App\Models\Documents\DocumentVersion;
use App\Support\Documents\DocumentVersionFileInPath;

/**
 * Resolves `documentFileId` in a path under a version of a document (docs/design.md SEC-10, CNT-4): the file the
 * version the path named before it held under that id, the id it had on the document. The file is given as
 * {@see DocumentVersionFileInPath}, holding none where the id names no file of the version, so the operation judges
 * the version before it answers that there is no such file. {@see DocumentFilePathResolver} hands it a path that
 * names a version, since one parameter has one resolver.
 */
final readonly class DocumentVersionFilePathResolver
{
    /**
     * @param  DocumentVersions  $versions  The files each version held.
     */
    public function __construct(private DocumentVersions $versions) {}

    /**
     * The file of the version an id names, or the stand-in holding none.
     *
     * @param  string  $value  The path segment.
     * @param  DocumentVersion  $version  The version the path named.
     */
    public function resolve(string $value, DocumentVersion $version): DocumentVersionFileInPath
    {
        return new DocumentVersionFileInPath($this->versions->fileOf($version, $value));
    }
}
