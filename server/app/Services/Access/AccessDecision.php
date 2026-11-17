<?php

declare(strict_types=1);

namespace App\Services\Access;

use App\Contracts\Access\AccessDoors;
use App\Contracts\Access\AccessRegistrations;
use App\Contracts\Memberships\MembershipStandings;
use App\Enums\Access\AccessCredentialType;
use App\Enums\Access\AccessNotice;
use App\Enums\Access\AccessReason;
use App\Enums\EventGround\RegistrationState;
use App\Enums\Memberships\Standing;
use App\Models\Areas\Area;
use App\Models\People\Person;
use App\Models\Tools\Tool;
use App\Support\Access\AccessAnswer;
use App\Support\Access\AccessQuestion;
use App\Support\Access\RegistrationAccess;

/**
 * The one decider of access (docs/design.md ACC-1, ACC-2, EVT-34, EVT-35, EVT-36, P5): whether a person
 * may come in at a moment, with every reason it finds, in the order of ACC-2's steps. Nothing else
 * decides: not the check that asks it, not the resolver of a credential, not the words a reader shows,
 * not the record of a check. It reads and never writes.
 *
 * It takes these steps of ACC-2 now. Step 1: a credential that resolved to nobody on record is refused as
 * unknown, and one that is the person's and does not work now is refused for its own reason: a badge's
 * code too old or too far ahead, used already, or from a phone whose enrollment was revoked (ACC-5). Step 2: a suspended person is refused. Then a place that is out of service refuses everyone
 * (ACC-12); nobody passes a mark yet, since who may maintain a tool comes with certifications.
 *
 * Step 4, a reason to be there. For a class pass it reads that pass's registration and nothing else of the
 * person, so a fixed code never carries a membership's access (D303), through {@see AccessRegistrations},
 * which the registrations part implements. In this order: the registration is confirmed and not
 * canceled, and its class is not canceled, else `registrationCanceled`, saying whether it was the class;
 * the tool or the area the reader is located at is on the class's list, exactly, else `passNotValidHere`;
 * the moment is inside the window of one of the class's meetings, from so long before it starts up to,
 * but not including, so long after it ends, else `passNotValidNow`, with when the next window opens or
 * none; at an area, the address the confirmation went to is proven, else `addressNotConfirmed` (a tool
 * asks nothing of it); and where the place waits for an instructor, an instructor is there, else
 * `instructorNotPresent`. A tool waits where the class sets it to; an outside door, the way into the
 * outermost area that has a reader (D285), waits where the class sets its outside doors to (D122).
 * Whether an area is an outside door is asked of {@see AccessDoors} here, and only where the class sets
 * its outside doors to wait, so no asker can leave it out. Who is there is not recorded yet, so a place
 * that waits refuses every pass for now.
 *
 * For any other credential, step 4 asks the membership first: standing at the moment, worked out by
 * {@see MembershipStandings::personAt()} alone, where good standing allows, grace allows and says the
 * payment is overdue (MEM-6, PAY-23), pending and lapsed each refuse with their own reason, and none or
 * an ended membership refuses as no membership. Where that does not allow, it asks for the person's
 * confirmed registrations at the same reader (EVT-36): the same steps as a pass's but the address, which
 * a person who holds a badge has proven. One that holds allows. Otherwise the reason is the membership's,
 * or `instructorNotPresent` where a registration waits on that alone. A suspension is read through the
 * same standing, which answers suspended whatever covers the person, so a suspended person's one reason
 * is the suspension. An admin role lets nobody in yet. Confirmed, canceled and the window are read at the
 * moment from the registration's and the class's own moments (P6). The moment may be past or to come,
 * and is answered from what held on its day.
 *
 * Each later step of ACC-2 is one more step of this class, taken in its place in the order: never a
 * second path.
 */
final readonly class AccessDecision
{
    /**
     * @param  MembershipStandings  $standings  Where a person stands at a moment.
     * @param  AccessRegistrations  $registrations  A class pass's registration, and a person's registrations near a moment.
     * @param  AccessDoors  $doors  Whether an area a reader is located at is an outside door.
     */
    public function __construct(
        private MembershipStandings $standings,
        private AccessRegistrations $registrations,
        private AccessDoors $doors,
    ) {}

    /**
     * Decide.
     *
     * @param  AccessQuestion  $question  Who, when, where, on what, and whether the place is in service.
     */
    public function decide(AccessQuestion $question): AccessAnswer
    {
        if ($question->person === null) {
            return AccessAnswer::refused(AccessReason::CredentialUnknown);
        }
        if ($question->credentialRefusal !== null) {
            return AccessAnswer::refused($question->credentialRefusal);
        }
        $standing = $this->standings->personAt($question->person, $question->at)->standing;
        if ($standing === Standing::Suspended) {
            return AccessAnswer::refused(AccessReason::Suspended);
        }
        if (! $question->inService) {
            return AccessAnswer::refused(AccessReason::OutOfService);
        }
        if ($question->credentialType === AccessCredentialType::ClassPass && $question->credentialKey !== null) {
            return $this->byPass($question->credentialKey, $question);
        }

        $membership = match ($standing) {
            Standing::Good => AccessAnswer::allowed(),
            Standing::Grace => AccessAnswer::allowed(AccessNotice::PaymentOverdue),
            Standing::Pending => AccessAnswer::refused(AccessReason::MembershipPending),
            Standing::Lapsed => AccessAnswer::refused(AccessReason::MembershipLapsed),
            Standing::Ended, null => AccessAnswer::refused(AccessReason::NoMembership),
        };

        return $membership->allowed ? $membership : $this->byRegistration($question->person, $question, $membership);
    }

    /**
     * Step 4 for a class pass: its registration, the class's places, its window, the address and the instructor.
     *
     * @param  int  $classPassKey  The pass's row key.
     * @param  AccessQuestion  $question  The question.
     */
    private function byPass(int $classPassKey, AccessQuestion $question): AccessAnswer
    {
        $registration = $this->registrations->ofClassPass($classPassKey);
        if ($registration === null) {
            return AccessAnswer::refused(AccessReason::CredentialUnknown);
        }
        if ($registration->eventCanceled || $registration->state !== RegistrationState::Confirmed) {
            return AccessAnswer::registrationCanceled($registration->eventCanceled);
        }
        if (! self::names($registration, $question->place)) {
            return AccessAnswer::refused(AccessReason::PassNotValidHere);
        }
        if (! self::inWindow($registration, $question->at)) {
            return AccessAnswer::passNotValidNow(self::nextOpening($registration, $question->at));
        }
        if ($question->place instanceof Area && ! $registration->addressProven) {
            return AccessAnswer::refused(AccessReason::AddressNotConfirmed);
        }
        if ($this->waitsForInstructor($registration, $question)) {
            return AccessAnswer::refused(AccessReason::InstructorNotPresent);
        }

        return AccessAnswer::allowed();
    }

    /**
     * Step 4 for any other credential, where the membership does not allow: a confirmed registration of the
     * person for a class at this place and in its window.
     *
     * @param  Person  $person  The person.
     * @param  AccessQuestion  $question  The question.
     * @param  AccessAnswer  $membership  The membership's refusal.
     */
    private function byRegistration(Person $person, AccessQuestion $question, AccessAnswer $membership): AccessAnswer
    {
        $waits = false;
        foreach ($this->registrations->confirmedAround($person, $question->at) as $registration) {
            if ($registration->eventCanceled || $registration->state !== RegistrationState::Confirmed
                || ! self::names($registration, $question->place) || ! self::inWindow($registration, $question->at)) {
                continue;
            }
            if ($this->waitsForInstructor($registration, $question)) {
                $waits = true;

                continue;
            }

            return AccessAnswer::allowed();
        }

        return $waits ? AccessAnswer::refused(AccessReason::InstructorNotPresent) : $membership;
    }

    /**
     * Whether a registration's class names the place, exactly: a tool on its list of tools, an area on its
     * list of areas. Nowhere is named by none.
     *
     * @param  RegistrationAccess  $registration  The registration.
     * @param  Tool|Area|null  $place  Where the reader is located.
     */
    private static function names(RegistrationAccess $registration, Tool|Area|null $place): bool
    {
        return match (true) {
            $place instanceof Tool => array_key_exists($place->id, $registration->access->tools),
            $place instanceof Area => in_array($place->id, $registration->access->areaKeys, true),
            default => false,
        };
    }

    /**
     * Whether a moment is inside the window of one of a registration's meetings: from so long before it
     * starts up to, but not including, so long after it ends.
     *
     * @param  RegistrationAccess  $registration  The registration.
     * @param  \DateTimeImmutable  $at  The moment.
     */
    private static function inWindow(RegistrationAccess $registration, \DateTimeImmutable $at): bool
    {
        foreach ($registration->meetings as $meeting) {
            if (self::opens($registration, $meeting->start) <= $at && $at < $meeting->end->modify('+'.$registration->access->endsAfterSeconds.' seconds')) {
                return true;
            }
        }

        return false;
    }

    /**
     * When the first window after a moment opens.
     *
     * @param  RegistrationAccess  $registration  The registration.
     * @param  \DateTimeImmutable  $at  The moment, in no window.
     * @return ?\DateTimeImmutable Null where every window has closed.
     */
    private static function nextOpening(RegistrationAccess $registration, \DateTimeImmutable $at): ?\DateTimeImmutable
    {
        $next = null;
        foreach ($registration->meetings as $meeting) {
            $opens = self::opens($registration, $meeting->start);
            if ($opens > $at && ($next === null || $opens < $next)) {
                $next = $opens;
            }
        }

        return $next;
    }

    /**
     * When the window of a meeting opens.
     *
     * @param  RegistrationAccess  $registration  The registration.
     * @param  \DateTimeImmutable  $start  The meeting's start.
     */
    private static function opens(RegistrationAccess $registration, \DateTimeImmutable $start): \DateTimeImmutable
    {
        return $start->modify('-'.$registration->access->startsBeforeSeconds.' seconds');
    }

    /**
     * Whether the place waits for an instructor before a registration opens it: a tool the class sets so,
     * or an outside door where the class sets its outside doors so. Whether the area is an outside door is
     * asked only then.
     *
     * @param  RegistrationAccess  $registration  The registration.
     * @param  AccessQuestion  $question  Where the reader is located, and when.
     */
    private function waitsForInstructor(RegistrationAccess $registration, AccessQuestion $question): bool
    {
        $place = $question->place;

        return match (true) {
            $place instanceof Tool => $registration->access->tools[$place->id] ?? false,
            $place instanceof Area => $registration->access->instructorFirstAtOutsideDoors && $this->doors->isOutsideDoor($place, $question->at),
            default => false,
        };
    }
}
