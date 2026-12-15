<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\People;

use App\Contracts\Authorizer;
use App\Contracts\Permissions\StudentAuthorization;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\VisibilityClass;
use App\Models\People\Person;
use App\Services\People\PersonPhotos;
use App\Services\Permissions\RecordPermissions;
use App\Support\Api\Caller;
use App\Support\Files\StoredFileDownload;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Read a person's photo, as the file (docs/design.md MEM-13, SEC-17, SEC-62): an attachment that nothing
 * along the way may keep. The photo is part of the person's profile, so it is given to whoever sees that
 * class of the person: the person, a guardian, and the roles that see contact details. Anyone else the path
 * gives the person to, a household's payer or another adult on the account among them, is refused naming the
 * permission that shows that class, whether or not the person has a photo; the API layer decides it from what
 * the photo's purpose declares, and a photo that is not there is answered so here. An instructor whose student the person is (the relationship `student`) is
 * given it as a roster gives it (EVT-1).
 */
final readonly class ReadPersonPhoto
{
    /**
     * @param  PersonPhotos  $photos  Gives the photo.
     * @param  Authorizer  $permissions  Which of the person's sessions the caller sees.
     * @param  StudentAuthorization  $students  Whether the caller is the person's instructor.
     */
    public function __construct(
        private PersonPhotos $photos,
        private Authorizer $permissions,
        private StudentAuthorization $students,
    ) {}

    /**
     * The photo.
     *
     * @param  Request  $request  The request, which carries the caller.
     * @param  Person  $personId  The person the path names.
     * @return StoredFileDownload|Refusal A refusal with code `permissionMissing` where the caller does not see
     *                                    their profile; `notFound` where the person has no photo; `unavailable`
     *                                    when it cannot be given now.
     */
    public function __invoke(Request $request, Person $personId): StoredFileDownload|Refusal
    {
        $caller = Caller::of($request);
        $seesProfile = in_array(VisibilityClass::Profile, $this->permissions->visibleClasses($caller, $personId->publicId()), true);
        if (! $seesProfile && $this->students->listStudentsAmong($caller, [$personId]) !== []) {
            return $this->photos->shownDownload($personId);
        }
        $download = $this->photos->download($personId);
        // A photo that is not there is refused as one there is, to a caller who may not see it (SEC-10).
        if (! $seesProfile && $download instanceof Refusal && $download->code === RefusalCode::NotFound) {
            return RecordPermissions::notPermitted($request, VisibilityClass::Profile);
        }

        return $download;
    }
}
