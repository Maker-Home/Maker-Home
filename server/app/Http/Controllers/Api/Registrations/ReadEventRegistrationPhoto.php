<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Registrations;

use App\Contracts\People\PersonPhotoFiles;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\EventGround\RegistrationState;
use App\Models\Registrations\Registration;
use App\Services\Audit\SensitiveReads;
use App\Services\Registrations\CheckIns;
use App\Services\Registrations\RosterReach;
use App\Support\Api\AnswerWithheld;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Files\StoredFileDownload;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Read the photo of a person registered for an event, as the roster shows it (docs/design.md POR-12,
 * MEM-13, EVT-11): their orientation photo, or where there is none the one they gave, as an attachment
 * that nothing along the way may keep. It is given to a caller who reads the event's roster, an admin
 * who holds that over the event or an instructor of the event, and only for a registration that is
 * confirmed: one awaiting payment or canceled is not found. An instructor is given every person on the
 * roster; anyone else only a person whose name they may see, as the roster gives them
 * ({@see RosterReach::shown()}). An instructor is given a student's photos by the person's own reads too
 * (EVT-1). A person with
 * no photo is not found too, the same in every case. Where it gives the orientation photo, the reading is
 * recorded as the orientation photo's own read records it (AUD-2).
 */
final readonly class ReadEventRegistrationPhoto
{
    /**
     * @param  PersonPhotoFiles  $photos  Gives the photo.
     * @param  CheckIns  $checkIns  The event of the registration.
     * @param  RosterReach  $reach  Whether the caller is given the person.
     * @param  SensitiveReads  $readings  Records the reading of an orientation photo.
     */
    public function __construct(
        private PersonPhotoFiles $photos,
        private CheckIns $checkIns,
        private RosterReach $reach,
        private SensitiveReads $readings,
    ) {}

    /**
     * The photo.
     *
     * @param  Request  $request  The request, marked where the photo is withheld.
     * @param  Registration  $eventRegistrationId  The registration the path names.
     * @return StoredFileDownload|Refusal A refusal with code `notFound` for a registration not confirmed,
     *                                    a person the caller is not given or a person with no photo;
     *                                    `unavailable` when it cannot be given now.
     */
    public function __invoke(Request $request, Registration $eventRegistrationId): StoredFileDownload|Refusal
    {
        if ($eventRegistrationId->state() !== RegistrationState::Confirmed) {
            AnswerWithheld::mark($request);

            return StandardRefusals::notFound();
        }
        $withheld = $this->reach->withheld($request, $this->checkIns->eventOfRegistration($eventRegistrationId), $eventRegistrationId);
        if ($withheld !== null) {
            return $withheld;
        }
        $key = $eventRegistrationId->person_id;
        $orientation = isset($this->photos->orientationHolders([$key])[$key]);
        $download = $this->photos->rosterDownload($key);
        if ($orientation && $download instanceof StoredFileDownload) {
            $this->readings->record(Caller::of($request), $this->reach->personOf($eventRegistrationId), [VisibilityClass::Admin]);
        }

        return $download;
    }
}
