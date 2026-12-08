<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Violations;

use App\Http\Requests\Violations\AddViolationFileRequest;
use App\Http\Resources\Violations\ViolationFile;
use App\Models\Violations\Violation;
use App\Services\Violations\ViolationFiles;
use App\Services\Violations\ViolationOwnRecord;
use App\Support\Api\Caller;
use App\Support\Files\FileRefused;
use App\Support\Refusal;

/**
 * Add a picture or a PDF as evidence of a violation (docs/design.md VIO-2, SEC-17), from Add in the Evidence
 * card of the violation's page, or right after Record violation. A violation has at most ten. The file's type is
 * read from its bytes and it is kept encrypted. A withdrawn violation takes none.
 */
final readonly class AddViolationFile
{
    /**
     * @param  ViolationFiles  $files  Keeps the file.
     * @param  ViolationOwnRecord  $own  Whether the violation is the caller's own, or a key's maker's.
     */
    public function __construct(private ViolationFiles $files, private ViolationOwnRecord $own) {}

    /**
     * Add it.
     *
     * @param  AddViolationFileRequest  $request  The file.
     * @param  Violation  $violationId  The violation the path names.
     * @return ViolationFile|Refusal A refusal with code `ownRecord` for a violation of the caller's own or a key's maker's; `fileRefused` for a file of a type not taken, too large or
     *                               empty; `violationFileLimitReached` where the violation has ten;
     *                               `violationWithdrawn` for a withdrawn one; `requestTooLarge` for a body past
     *                               what one request may carry; `unavailable` when no file can be kept now.
     */
    public function __invoke(AddViolationFileRequest $request, Violation $violationId): ViolationFile|Refusal
    {
        $own = $this->own->refusalFor(Caller::of($request), $violationId->person_id);
        if ($own !== null) {
            return $own;
        }
        $sent = $request->sentFile($this->files->largestBytes());
        if ($sent instanceof Refusal) {
            return $sent;
        }
        $kept = $this->files->add($violationId, $sent);
        if ($kept instanceof FileRefused) {
            return $kept->refusal();
        }

        return $kept instanceof Refusal ? $kept : ViolationFile::of($kept);
    }
}
