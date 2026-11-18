<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Registrations;

use App\Contracts\People\PersonPhotoFiles;
use App\Contracts\People\PersonRecords;
use App\Http\Requests\Registrations\RecordRegistrationIdentityCheckRequest;
use App\Http\Resources\Registrations\RegistrantIdentityCheck;
use App\Models\Registrations\Registration;
use App\Services\IdentityChecks\IdentityChecks;
use App\Services\Registrations\RosterIdentityChecks;
use App\Services\Registrations\RosterReach;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Record at a class's roster that a person's ID was checked (docs/design.md CERT-15, MEM-18, EVT-11): the
 * ID check step of a class whose course grants a certification that requires one, taken by a holder of
 * the permission to record an ID check: an instructor of the class through the relationship alone, or an
 * admin through a role, and never by taking attendance alone, once the person's identity document has been
 * looked at in person. It records the check exactly as an admin records one on the person's page: the type of document,
 * that the caller looked at it, and when; nothing the document says, and no image. A person whose check is
 * on record already is given another, as their own list allows several. Nobody records their own. A
 * registration the roster does not hold (awaiting payment or canceled), of a class with no such step, or of
 * a person the roster does not give the caller, is answered as one that does not exist. A
 * repeat sent with the same idempotency key answers the first and records one. The answer is the step of
 * that row of the roster, and nothing more.
 */
final readonly class RecordRegistrationIdentityCheck
{
    /**
     * @param  RosterIdentityChecks  $steps  Whether the registration's step may be taken, and what it says.
     * @param  RosterReach  $reach  The person registered.
     * @param  IdentityChecks  $checks  Records the check.
     * @param  PersonRecords  $people  The caller, who checked.
     * @param  PersonPhotoFiles  $photos  Whether the person has an orientation photo.
     */
    public function __construct(
        private RosterIdentityChecks $steps,
        private RosterReach $reach,
        private IdentityChecks $checks,
        private PersonRecords $people,
        private PersonPhotoFiles $photos,
    ) {}

    /**
     * Record it.
     *
     * @param  RecordRegistrationIdentityCheckRequest  $request  The type of document.
     * @param  Registration  $eventRegistrationId  The registration the path names.
     * @return RegistrantIdentityCheck|Refusal A refusal with code `notFound` for a registration not
     *                                         confirmed, a person the caller is not given, or a class whose
     *                                         roster has no identity check step; `ownRecord` for the caller's own.
     */
    public function __invoke(RecordRegistrationIdentityCheckRequest $request, Registration $eventRegistrationId): RegistrantIdentityCheck|Refusal
    {
        $callerId = Caller::of($request)->signedInPersonId();
        $checkedBy = $callerId === null ? null : $this->people->find($callerId->value);
        if ($checkedBy === null) {
            return StandardRefusals::noCredential();
        }
        $event = $this->steps->eventOf($request, $eventRegistrationId);
        if ($event instanceof Refusal) {
            return $event;
        }
        $own = $this->steps->ownRefusal($request, $eventRegistrationId);
        if ($own !== null) {
            return $own;
        }
        $person = $this->reach->personOf($eventRegistrationId);
        $this->checks->record($person, $request->documentType(), $checkedBy);

        return RegistrantIdentityCheck::of($this->steps->stepOf($event, $eventRegistrationId), isset($this->photos->orientationHolders([$person->id])[$person->id]));
    }
}
