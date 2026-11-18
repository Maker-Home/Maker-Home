<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\Certifications\ClassCertifications;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\EventGround\RegistrationState;
use App\Models\Events\Event;
use App\Models\Registrations\Registration;
use App\Support\Api\AnswerWithheld;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Certifications\IdentityCheckStep;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * The identity check step of a class's roster (docs/design.md CERT-15, MEM-18, EVT-11): which
 * registrations it is taken for, and what it says of one. It is taken only for a registration of a class
 * whose course grants a certification that requires an identity check, that the roster holds (confirmed,
 * not awaiting payment and not canceled), and only for a person the roster gives the caller
 * ({@see RosterReach::shown()}): any other is answered not found, exactly as an id that names nothing. The
 * step for records has asked the same before the body was read, since each operation of the step names its
 * path's person. Each operation asks the permission of its own, which an instructor of the class holds
 * through the relationship `instructor` and an admin through a role.
 */
final readonly class RosterIdentityChecks
{
    /**
     * @param  CheckIns  $checkIns  The event of a registration.
     * @param  RosterReach  $reach  Whether the caller is given the person.
     * @param  ClassCertifications  $certifications  The step of each person.
     */
    public function __construct(
        private CheckIns $checkIns,
        private RosterReach $reach,
        private ClassCertifications $certifications,
    ) {}

    /**
     * The event of a registration whose step the caller may take, or the refusal of one they may not.
     *
     * @param  Request  $request  The request, which names the caller, marked where the step is withheld.
     * @param  Registration  $registration  The registration the path names.
     * @return Event|Refusal A refusal with code `notFound` for a registration not confirmed, a person the
     *                       caller is not given, or a class whose roster has no identity check step.
     */
    public function eventOf(Request $request, Registration $registration): Event|Refusal
    {
        if ($registration->state() !== RegistrationState::Confirmed) {
            AnswerWithheld::mark($request);

            return StandardRefusals::notFound();
        }
        $event = $this->checkIns->eventOfRegistration($registration);
        $withheld = $this->reach->withheld($request, $event, $registration);
        if ($withheld !== null) {
            return $withheld;
        }
        if ($event->course_id === null || $this->certifications->identityCheckSteps($event->course_id, [$registration->person_id]) === null) {
            AnswerWithheld::mark($request);

            return StandardRefusals::notFound();
        }

        return $event;
    }

    /**
     * The refusal of the step of the caller's own registration: nobody records their own ID check or keeps
     * their own orientation photo (CERT-15, MEM-13). Null for anyone else's.
     *
     * @param  Request  $request  The request, which names the caller.
     * @param  Registration  $registration  The registration.
     */
    public function ownRefusal(Request $request, Registration $registration): ?Refusal
    {
        $person = $this->reach->personOf($registration);

        return Caller::of($request)->personId?->equals($person->publicId()) === true
            ? new Refusal(RefusalCode::OwnRecord, 'You cannot record your own ID check or set your own orientation photo. Another admin or instructor does.', 'The registration is the caller\'s own, and nobody records their own ID check or orientation photo (CERT-15, MEM-13).')
            : null;
    }

    /**
     * What a registration's step says now.
     *
     * @param  Event  $event  Its event, a class whose roster has the step.
     * @param  Registration  $registration  The registration.
     *
     * @throws \LogicException When the class's roster has no step, which {@see eventOf()} answered already.
     */
    public function stepOf(Event $event, Registration $registration): IdentityCheckStep
    {
        $steps = $event->course_id === null ? null : $this->certifications->identityCheckSteps($event->course_id, [$registration->person_id]);

        return $steps[$registration->person_id] ?? throw new \LogicException('The class\'s roster has an identity check step.');
    }
}
