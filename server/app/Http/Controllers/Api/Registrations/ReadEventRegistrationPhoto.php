<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Registrations;

use App\Contracts\People\PersonPhotoFiles;
use App\Enums\EventGround\RegistrationState;
use App\Models\Registrations\Registration;
use App\Support\Api\AnswerWithheld;
use App\Support\Api\StandardRefusals;
use App\Support\Files\StoredFileDownload;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Read the photo of a person registered for an event, as the roster shows it (docs/design.md POR-12,
 * MEM-13, EVT-11): their orientation photo, or where there is none the one they gave, as an attachment
 * that nothing along the way may keep. It is given to a caller who reads the event's roster, an admin
 * who holds that over the event or an instructor of the event, and only for a registration that is
 * confirmed: one awaiting payment or canceled is not found. It is the one way an instructor is given a
 * person's photo. A person with no photo is not found too, the same in every case.
 */
final readonly class ReadEventRegistrationPhoto
{
    /**
     * @param  PersonPhotoFiles  $photos  Gives the photo.
     */
    public function __construct(private PersonPhotoFiles $photos) {}

    /**
     * The photo.
     *
     * @param  Request  $request  The request, marked where the photo is withheld.
     * @param  Registration  $eventRegistrationId  The registration the path names.
     * @return StoredFileDownload|Refusal A refusal with code `notFound` for a registration not confirmed
     *                                    or a person with no photo; `unavailable` when it cannot be given
     *                                    now.
     */
    public function __invoke(Request $request, Registration $eventRegistrationId): StoredFileDownload|Refusal
    {
        if ($eventRegistrationId->state() !== RegistrationState::Confirmed) {
            AnswerWithheld::mark($request);

            return StandardRefusals::notFound();
        }

        return $this->photos->rosterDownload($eventRegistrationId->person_id);
    }
}
