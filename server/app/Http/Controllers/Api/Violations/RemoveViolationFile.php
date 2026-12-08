<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Violations;

use App\Models\Violations\Violation;
use App\Services\Violations\ViolationFiles;
use App\Services\Violations\ViolationOwnRecord;
use App\Support\Api\Caller;
use App\Support\Refusal;
use App\Support\Violations\ViolationFileInPath;
use Illuminate\Http\Request;

/**
 * Remove a file kept as evidence of a violation (docs/design.md VIO-2, VIO-8), from Remove on its row in the
 * Evidence card. A withdrawn violation is not changed.
 */
final readonly class RemoveViolationFile
{
    /**
     * @param  ViolationFiles  $files  Removes the file.
     * @param  ViolationOwnRecord  $own  Whether the violation is the caller's own, or a key's maker's.
     */
    public function __construct(private ViolationFiles $files, private ViolationOwnRecord $own) {}

    /**
     * Remove it.
     *
     * @param  Request  $request  The request, which names the caller.
     * @param  Violation  $violationId  The violation the path names.
     * @param  ViolationFileInPath  $violationFileId  The file the path names, with its violation.
     * @return ?Refusal Nothing once it is removed, or a refusal with code `ownRecord` for a violation of the caller's own or a key's maker's, or `violationWithdrawn` for a withdrawn violation.
     */
    public function __invoke(Request $request, Violation $violationId, ViolationFileInPath $violationFileId): ?Refusal
    {
        $own = $this->own->refusalFor(Caller::of($request), $violationId->person_id);
        if ($own !== null) {
            return $own;
        }
        $removed = $this->files->remove($violationId, $violationFileId->file);

        return $removed === true ? null : $removed;
    }
}
