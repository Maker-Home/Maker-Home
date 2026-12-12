<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Registrations;

use App\Contracts\People\PersonPhotoFiles;
use App\Enums\Events\RegistrationState;
use App\Models\Registrations\Registration;
use App\Services\Registrations\CheckIns;
use App\Services\Registrations\RosterAuthorization;
use App\Support\Api\Caller;
use App\Support\Api\ResponseWithheld;
use App\Support\Api\StandardRefusals;
use App\Support\Files\StoredFileDownload;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Read the photo of a person registered for an event, as the roster shows it (docs/design.md POR-12,
 * MEM-13, EVT-11): their private photo, or where there is none the one they gave, as an attachment
 * that nothing along the way may keep. It is given to a caller who reads the event's roster, an admin
 * who holds that over the event or an instructor of the event, and only for a registration that is
 * confirmed: one awaiting payment or canceled is not found. An instructor is given every person on the
 * roster, and so is anyone else who reads it, as the roster gives them ({@see RosterAuthorization::shown()}). An instructor is given a student's photos by the person's own reads too
 * (EVT-1). The private photo is given to an instructor of the event and to a caller who sees the
 * person's class `private` ({@see RosterAuthorization::privatePhotosGiven()}); any other reader is given the
 * photo the person gave. A person with
 * no photo given to the caller is not found too, the same in every case.
 */
final readonly class ReadEventRegistrationPhoto
{
    /**
     * @param  PersonPhotoFiles  $photos  Gives the photo.
     * @param  CheckIns  $checkIns  The event of the registration.
     * @param  RosterAuthorization  $authorization  Whether the caller is given the person.
     */
    public function __construct(
        private PersonPhotoFiles $photos,
        private CheckIns $checkIns,
        private RosterAuthorization $authorization,
    ) {}

    /**
     * The photo.
     *
     * @param  Request  $request  The request, marked where the photo is withheld.
     * @param  Registration  $eventRegistrationId  The registration the path names.
     * @return StoredFileDownload|Refusal A refusal with code `permissionMissing` for a person the caller is
     *                                    not given, asked first; `notFound` for a registration not confirmed
     *                                    or a person with no photo;
     *                                    `unavailable` when it cannot be given now.
     */
    public function __invoke(Request $request, Registration $eventRegistrationId): StoredFileDownload|Refusal
    {
        $event = $this->checkIns->eventOfRegistration($eventRegistrationId);
        $withheld = $this->authorization->withheld($request, $event, $eventRegistrationId);
        if ($withheld !== null) {
            return $withheld;
        }
        if ($eventRegistrationId->state() !== RegistrationState::Confirmed) {
            ResponseWithheld::mark($request);

            return StandardRefusals::notFound();
        }
        $caller = Caller::of($request);
        $key = $eventRegistrationId->person_id;
        $person = $this->authorization->personOf($eventRegistrationId);
        $privatePhoto = isset($this->photos->getPrivatePhotoHolders([$key])[$key]) && $this->authorization->privatePhotosGiven($caller, $event, [$person]) !== [];

        return $privatePhoto ? $this->photos->downloadRosterPhoto($key) : $this->photos->downloadGivenPhoto($person);
    }
}
