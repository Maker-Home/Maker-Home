<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\SessionReviews;

use App\Contracts\Authorizer;
use App\Enums\Catalogue\Permission;
use App\Models\Programs\Program as ProgramRecord;
use App\Models\SessionReviews\SessionReviewPicture;
use App\Services\SessionReviews\SessionReviewPictures;
use App\Support\Api\Caller;
use App\Support\Api\ResponseWithheld;
use App\Support\Api\StandardRefusals;
use App\Support\Files\StoredFileDownload;
use App\Support\Programs\ProgramForAudience;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Read an approved picture of a review of a session of a program, as the file (docs/design.md EVT-47, POR-8, SEC-10,
 * SEC-17): the gallery of the program's page, for anyone, a visitor too, while the program is not retired; a
 * retired program's for whoever reads every program alone. A picture not approved, one of another program's
 * sessions, and one removed are answered not found, as an id that names none. Its bytes never change under its id.
 */
final readonly class ReadProgramReviewPicture
{
    /**
     * @param  SessionReviewPictures  $pictures  Gives the picture.
     * @param  Authorizer  $permissions  Whether the caller reads every program.
     */
    public function __construct(
        private SessionReviewPictures $pictures,
        private Authorizer $permissions,
    ) {}

    /**
     * The picture.
     *
     * @param  Request  $request  The request.
     * @param  ProgramRecord|ProgramForAudience  $programId  The program the path names, which the picture's path is resolved under.
     * @param  SessionReviewPicture  $sessionReviewPictureId  An approved picture of its classes' reviews the path names.
     * @return StoredFileDownload|Refusal A refusal with code `notFound` where the picture's file is gone, or for a
     *                                    retired program to a caller who does not read every program;
     *                                    `unavailable` when it cannot be given now.
     */
    public function __invoke(Request $request, ProgramRecord|ProgramForAudience $programId, SessionReviewPicture $sessionReviewPictureId): StoredFileDownload|Refusal
    {
        $caller = Caller::of($request);
        if (! $programId instanceof ProgramForAudience && $this->permissions->checkAllRecords($caller, Permission::EventsProgramView) !== true && $this->permissions->checkAllRecords($caller, Permission::EventsProgramEdit) !== true) {
            ResponseWithheld::mark($request);

            return StandardRefusals::notFound();
        }

        return $this->pictures->download($sessionReviewPictureId);
    }
}
