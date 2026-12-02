<?php

declare(strict_types=1);

namespace App\Support\Documents;

use App\Contracts\ReadByOperationInPath;
use App\Models\Documents\DocumentVersionFile;

/**
 * A file of a version of a document as a path names it (docs/design.md SEC-10, CNT-4): the file the version held
 * under the id the path gives, or none where the id names no file of it. The operation judges the version before
 * it tells anything of its files, so a caller it refuses the version is refused alike whether or not the id names
 * a file, and is not found only to a caller it gives the version.
 */
final readonly class DocumentVersionFileInPath implements ReadByOperationInPath
{
    /**
     * @param  ?DocumentVersionFile  $file  The file; null where the id names no file of the version.
     */
    public function __construct(public ?DocumentVersionFile $file) {}
}
