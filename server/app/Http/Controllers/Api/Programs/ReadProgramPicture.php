<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Programs;

use App\Contracts\Authorizer;
use App\Enums\Catalogue\Permission;
use App\Models\Programs\Program as ProgramRecord;
use App\Services\Programs\ProgramPictures;
use App\Support\Api\Caller;
use App\Support\Api\ResponseWithheld;
use App\Support\Api\StandardRefusals;
use App\Support\Files\StoredFileDownload;
use App\Support\Programs\ProgramForAudience;
use App\Support\Programs\ProgramPictureInPath;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Read a program's picture, as the file (docs/design.md EVT-1, EVT-38, SEC-17, POR-8): for anyone, a visitor
 * too, while the program is not retired, a program for members among them, since the list of programs shows a
 * visitor such a program by its name and its picture; a retired program's for whoever reads every program alone,
 * and to anyone else not found, as an id that names none. A picture since replaced or removed is not found, as one that
 * never was. Its bytes never change under its id. Every session of the program shows this picture, at this
 * address.
 */
final readonly class ReadProgramPicture
{
    /**
     * @param  ProgramPictures  $pictures  Gives the picture.
     * @param  Authorizer  $permissions  Whether the caller reads every program.
     */
    public function __construct(
        private ProgramPictures $pictures,
        private Authorizer $permissions,
    ) {}

    /**
     * The picture.
     *
     * @param  Request  $request  The request.
     * @param  ProgramRecord|ProgramForAudience  $programId  The program the path names, which the picture's path is resolved under.
     * @param  ProgramPictureInPath  $programPictureId  Its picture the path names.
     * @return StoredFileDownload|Refusal A refusal with code `notFound` where the picture's file is gone, or for a
     *                                    retired program to a caller who does not read every program;
     *                                    `unavailable` when it cannot be given now.
     */
    public function __invoke(Request $request, ProgramRecord|ProgramForAudience $programId, ProgramPictureInPath $programPictureId): StoredFileDownload|Refusal
    {
        $caller = Caller::of($request);
        if (! $programId instanceof ProgramForAudience && $this->permissions->checkAllRecords($caller, Permission::EventsProgramView) !== true && $this->permissions->checkAllRecords($caller, Permission::EventsProgramEdit) !== true) {
            ResponseWithheld::mark($request);

            return StandardRefusals::notFound();
        }

        return $this->pictures->download($programPictureId->picture);
    }
}
