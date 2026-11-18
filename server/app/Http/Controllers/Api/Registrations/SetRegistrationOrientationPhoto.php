<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Registrations;

use App\Http\Requests\Registrations\SetRegistrationOrientationPhotoRequest;
use App\Models\Registrations\Registration;
use App\Services\People\PersonOrientationPhotos;
use App\Services\Registrations\RosterIdentityChecks;
use App\Services\Registrations\RosterReach;
use App\Support\Files\FileRefused;
use App\Support\Refusal;

/**
 * Keep at a class's roster the orientation photo of a person registered, in place of the one they had
 * (docs/design.md CERT-15, MEM-13, EVT-11): taken at the ID check step of a class whose course grants a
 * certification that requires an ID check, by an instructor of the class or an admin who takes attendance,
 * for a registration the roster holds.
 * It is kept exactly as an admin keeps one on the person's page, by every rule of that: nobody sets their
 * own, its type is read from its bytes whatever it is said to be, it is held to the same size, it is kept
 * encrypted as it was sent, and the change is audited. A registration of a class
 * with no such step, or of a person the roster does not give the caller, is answered as one that does not
 * exist.
 */
final readonly class SetRegistrationOrientationPhoto
{
    /**
     * @param  RosterIdentityChecks  $steps  Whether the registration's step may be taken.
     * @param  RosterReach  $reach  The person registered.
     * @param  PersonOrientationPhotos  $photos  Keeps the photo.
     */
    public function __construct(
        private RosterIdentityChecks $steps,
        private RosterReach $reach,
        private PersonOrientationPhotos $photos,
    ) {}

    /**
     * Keep it.
     *
     * @param  SetRegistrationOrientationPhotoRequest  $request  The picture.
     * @param  Registration  $eventRegistrationId  The registration the path names.
     * @return ?Refusal A refusal with code `notFound` for a registration not confirmed, a person the caller is not given, or a class whose
     *                  roster has no identity check step; `ownRecord` for the caller's own registration;
     *                  `fileRefused` for a picture of a type not taken, too large or empty;
     *                  `requestTooLarge` for a body past what one request may carry; `unavailable` when no
     *                  file can be kept now, or when fewer bytes arrived than the call stated.
     */
    public function __invoke(SetRegistrationOrientationPhotoRequest $request, Registration $eventRegistrationId): ?Refusal
    {
        $event = $this->steps->eventOf($request, $eventRegistrationId);
        if ($event instanceof Refusal) {
            return $event;
        }
        $own = $this->steps->ownRefusal($request, $eventRegistrationId);
        if ($own !== null) {
            return $own;
        }
        $person = $this->reach->personOf($eventRegistrationId);
        $sent = $request->sentFile($this->photos->largestBytes());
        if ($sent instanceof Refusal) {
            return $sent;
        }
        $kept = $this->photos->put($person, $sent);
        if ($kept instanceof FileRefused) {
            return $kept->refusal();
        }

        return $kept instanceof Refusal ? $kept : null;
    }
}
