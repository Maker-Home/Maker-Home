<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\People;

use App\Contracts\Authorizer;
use App\Contracts\Permissions\StudentAuthorization;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\VisibilityClass;
use App\Models\People\Person;
use App\Services\People\PersonPrivatePhotos;
use App\Services\Permissions\RecordPermissions;
use App\Support\Api\Caller;
use App\Support\Files\StoredFileDownload;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Read a person's private photo, as the file (docs/design.md MEM-13, MEM-18, SEC-17, SEC-62): an
 * attachment that nothing along the way may keep. It is given to the person themselves, and to a caller
 * who sees the person's class `private`, by the permission to view people. A household's payer, another
 * adult on the account and a guardian are not given it: each is
 * refused, exactly as a person the caller may not see is, whether or not the person has a private photo; the
 * API layer decides it from what the photo's purpose declares, and a photo that is not there is answered so
 * here. To a caller given it, a photo that is not there is not found. An instructor whose student the person is
 * (the relationship `student`) is given it as a roster gives it (EVT-1).
 */
final readonly class ReadPersonPrivatePhoto
{
    /**
     * @param  PersonPrivatePhotos  $photos  Gives the photo.
     * @param  Authorizer  $permissions  Which of the person's classes the caller sees.
     * @param  StudentAuthorization  $students  Whether the caller is the person's instructor.
     */
    public function __construct(
        private PersonPrivatePhotos $photos,
        private Authorizer $permissions,
        private StudentAuthorization $students,
    ) {}

    /**
     * The photo.
     *
     * @param  Request  $request  The request, which carries the caller.
     * @param  Person  $personId  The person the path names.
     * @return StoredFileDownload|Refusal A refusal with code `permissionMissing` where the caller is neither
     *                                    the person, nor one who sees their private photo, nor their
     *                                    instructor; `notFound` where the person has no private photo;
     *                                    `unavailable` when it cannot be given now.
     */
    public function __invoke(Request $request, Person $personId): StoredFileDownload|Refusal
    {
        $caller = Caller::of($request);
        if ($caller->signedInPersonId()?->equals($personId->publicId()) === true) {
            return $this->photos->shownDownload($personId);
        }
        $seesPhoto = in_array(VisibilityClass::Private, $this->permissions->visibleClasses($caller, $personId->publicId()), true);
        $asInstructor = ! $seesPhoto && $this->students->listStudentsAmong($caller, [$personId]) !== [];
        $download = $asInstructor ? $this->photos->shownDownload($personId) : $this->photos->download($personId);
        // A photo that is not there is refused as one there is, to a caller who may not see it (SEC-10).
        if (! $seesPhoto && ! $asInstructor && $download instanceof Refusal && $download->code === RefusalCode::NotFound) {
            return RecordPermissions::notPermitted($request, VisibilityClass::Private);
        }

        return $download;
    }
}
