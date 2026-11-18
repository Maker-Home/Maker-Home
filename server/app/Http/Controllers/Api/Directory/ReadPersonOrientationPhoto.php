<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Directory;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\VisibilityClass;
use App\Models\People\Person;
use App\Services\Audit\SensitiveReads;
use App\Services\People\PersonOrientationPhotos;
use App\Support\Api\Caller;
use App\Support\Files\StoredFileDownload;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Read a person's orientation photo, as the file (docs/design.md MEM-13, MEM-18, SEC-17, SEC-62): an
 * attachment that nothing along the way may keep. It is given to the person themselves, and to a caller
 * who sees what admins record of the person, the roles that look people up. A household's payer, another
 * adult on the account and a guardian are not given it, nor is an instructor by teaching: each is
 * answered not found, exactly as a person the caller may not see and a photo that is not there; the API
 * layer decides it from what the photo's purpose declares. A key's pull of one is recorded as an export
 * of one person, and a role's read of another person's as a sensitive read (AUD-2).
 */
final readonly class ReadPersonOrientationPhoto
{
    /**
     * @param  PersonOrientationPhotos  $photos  Gives the photo.
     * @param  SensitiveReads  $readings  Whether the reading is recorded, and records it.
     * @param  PermissionAnswer  $permissions  Which of the person's classes the caller sees.
     */
    public function __construct(
        private PersonOrientationPhotos $photos,
        private SensitiveReads $readings,
        private PermissionAnswer $permissions,
    ) {}

    /**
     * The photo.
     *
     * @param  Request  $request  The request, which carries the caller.
     * @param  Person  $personId  The person the path names.
     * @return StoredFileDownload|Refusal A refusal with code `notFound` where the person has no orientation
     *                                    photo, or the caller is neither the person nor an admin who sees
     *                                    their record; `unavailable` when it cannot be given now.
     */
    public function __invoke(Request $request, Person $personId): StoredFileDownload|Refusal
    {
        $caller = Caller::of($request);
        if ($caller->signedInPersonId()?->equals($personId->publicId()) === true) {
            return $this->photos->shownDownload($personId);
        }
        $download = $this->photos->download($personId);
        if ($download instanceof StoredFileDownload) {
            $shown = in_array(VisibilityClass::Admin, $this->permissions->visibleClasses($caller, $personId->publicId()), true) ? [VisibilityClass::Admin] : [];
            $this->readings->record($caller, $personId, $shown);
        }

        return $download;
    }
}
