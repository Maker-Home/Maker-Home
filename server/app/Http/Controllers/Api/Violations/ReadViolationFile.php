<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Violations;

use App\Models\Violations\Violation;
use App\Services\Violations\ViolationFiles;
use App\Support\Files\StoredFileDownload;
use App\Support\Refusal;
use App\Support\Violations\ViolationFileInPath;

/**
 * Read a file kept as evidence of a violation, as the file (docs/design.md VIO-2, SEC-62), from the Evidence card
 * of the violation's page: an attachment that nothing along the way may keep, given to a caller who reads the
 * violation.
 */
final readonly class ReadViolationFile
{
    /**
     * @param  ViolationFiles  $files  Gives the file.
     */
    public function __construct(private ViolationFiles $files) {}

    /**
     * The file.
     *
     * @param  Violation  $violationId  The violation the path names.
     * @param  ViolationFileInPath  $violationFileId  The file the path names, with its violation.
     * @return StoredFileDownload|Refusal A refusal with code `unavailable` when it cannot be given now.
     */
    public function __invoke(Violation $violationId, ViolationFileInPath $violationFileId): StoredFileDownload|Refusal
    {
        return $this->files->download($violationId, $violationFileId->file);
    }
}
