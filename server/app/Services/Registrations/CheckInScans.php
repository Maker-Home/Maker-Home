<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\PermissionAnswer;
use App\Contracts\RateLimits\UnknownCodeLimit;
use App\Enums\Access\AccessCredentialType;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Events\EventSeatsStanding;
use App\Enums\Registrations\CredentialNotAcceptedReason;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Models\People\Person;
use App\Models\Registrations\EventWaitlistEntry;
use App\Models\Registrations\Registration;
use App\Services\Access\AccessDecision;
use App\Services\Access\CredentialScan;
use App\Services\Events\EventBook;
use App\Services\Events\EventDays;
use App\Services\Events\EventSeats;
use App\Support\Api\Caller;
use App\Support\Api\RefusalResponse;
use App\Support\Events\SeatsTaken;
use App\Support\Refusal;
use App\Support\Registrations\ScannedRegistration;
use Illuminate\Database\ConnectionInterface;

/**
 * Whose registration a code scanned at a class's check-in is (docs/design.md EVT-9, POR-12, ACC-4, ACC-5,
 * ACC-25, EVT-33, SEC-10): the teacher card scans the badge a member shows or the pass a nonmember shows,
 * and this finds the registration of this class to check in, or says why there is none.
 *
 * A scan takes a badge's code and a class pass, and nothing else: a credential of any other type is
 * answered as a code that belongs to nobody, and counted as one. A caller whose scans that found nobody
 * have reached the hour's or the day's cap is refused every scan, whoever's code it is, until the time is
 * up, before the code is looked at: a tap on a name is not counted, and still checks a person in.
 *
 * The text goes to {@see CredentialScan} alone, inside the caller's transaction, which claims a badge's
 * code, so the same code scanned twice at once is taken once. The claim stands only where the person is
 * checked in: any refusal rolls the caller's transaction back, and a code whose scan was refused is as it
 * was before it was shown. The scan keeps the notice of a new phone owed, for the member's next badge-in
 * at a reader. The one decider of entry ({@see AccessDecision}) is not asked, since a check-in asks
 * whether the person is registered and never whether they may come in. A badge names the person, whose
 * registration of this class is then the one checked in; a pass names its own registration.
 *
 * A person is named only where checking them in by hand would name them: a registration whose person the
 * caller is not given ({@see RosterReach::shown()}) is answered as a person not registered, and so is a
 * person on the waiting list whom the roster would not give the caller. A person not registered, and a
 * code not taken, name nobody, whoever calls. Nothing of the text is kept, logged or put in a refusal.
 */
final readonly class CheckInScans
{
    /** The types of credential a scan takes. */
    private const array TAKEN = [AccessCredentialType::Badge, AccessCredentialType::ClassPass];

    /** The words of a scan refused past a cap on codes that belong to nobody. */
    private const string PAUSED = 'Scanning is paused for a while, since too many codes scanned were not known. Tap the person\'s name to check them in.';

    /**
     * @param  ConnectionInterface  $database  The transaction the scan runs in.
     * @param  CredentialScan  $scan  Whose the text is, and its use.
     * @param  EventDays  $days  The moment now, and the organization's days.
     * @param  ClassPasses  $passes  The registration a pass is for.
     * @param  RosterReach  $reach  Whose people the caller is given.
     * @param  UnknownCodeLimit  $unknown  Caps and counts the codes that belong to nobody.
     * @param  PermissionAnswer  $permissions  Whether the caller reads every event.
     * @param  EventBook  $events  An event's seats, as its rules read them.
     * @param  SeatsTaken  $taken  The seats taken.
     * @param  RegistrationChecks  $checks  Whether registering for the class is open now.
     */
    public function __construct(
        private ConnectionInterface $database,
        private CredentialScan $scan,
        private EventDays $days,
        private ClassPasses $passes,
        private RosterReach $reach,
        private UnknownCodeLimit $unknown,
        private PermissionAnswer $permissions,
        private EventBook $events,
        private SeatsTaken $taken,
        private RegistrationChecks $checks,
    ) {}

    /**
     * The registration of a class a scanned code names, with the type of code it was.
     *
     * @param  Caller  $caller  Who scanned it, allowed to take the class's attendance.
     * @param  Event  $event  The class.
     * @param  string  $presented  The text as it was scanned, a secret.
     * @return ScannedRegistration|Refusal|RefusalResponse A refusal: `credentialNotAccepted` with its
     *                                                     reason; `notRegistered` with whether a seat is
     *                                                     free; `registrationNotValid` for a pass of another
     *                                                     class, naming it where the caller may read it, and
     *                                                     for a person on the waiting list; or the limiter's
     *                                                     `overLimit` with `Retry-After`, past a cap.
     */
    public function registrationOf(Caller $caller, Event $event, #[\SensitiveParameter] string $presented): ScannedRegistration|Refusal|RefusalResponse
    {
        $paused = $this->unknown->limitUnknownCode(RateLimitClass::CheckIn, $caller, self::PAUSED);
        if ($paused !== null) {
            return $paused;
        }

        return $this->database->transaction(function () use ($caller, $event, $presented): ScannedRegistration|Refusal {
            $scanned = $this->scan->scan($presented, $this->days->now(), false, self::TAKEN);
            if ($scanned->person === null || ! in_array($scanned->type, self::TAKEN, true)) {
                $this->unknown->countUnknownCode(RateLimitClass::CheckIn, $caller);

                return self::notAccepted(CredentialNotAcceptedReason::CredentialUnknown);
            }
            if ($scanned->refusal !== null) {
                return self::notAccepted(CredentialNotAcceptedReason::of($scanned->refusal));
            }
            if ($scanned->type === AccessCredentialType::ClassPass) {
                $registration = $scanned->credentialKey === null ? null : $this->passes->registrationOf($scanned->credentialKey);
                if ($registration === null) {
                    throw new \LogicException('A class pass found names a registration on record.');
                }
                if ($registration->event_id !== $event->id) {
                    return $this->otherClass($caller, $registration);
                }
            } else {
                $registration = Registration::query()->where('event_id', $event->id)->where('person_id', $scanned->person->id)
                    ->orderByRaw('canceled_at IS NULL DESC')->orderByDesc('id')->first();
                if (($registration === null || $registration->canceled_at !== null) && $this->waiting($caller, $event, $scanned->person)) {
                    return CheckIns::notValid('This person is on the waiting list for this class and holds no seat.');
                }
            }
            if ($registration === null || $this->reach->shown($caller, $event, [$registration]) === []) {
                return $this->notRegistered($event);
            }

            return new ScannedRegistration($registration, $scanned->type);
        });
    }

    /**
     * Whether a person holds a place on the class's waiting list that stands, and the caller would be
     * named them on the roster's own terms.
     *
     * @param  Caller  $caller  Who scanned.
     * @param  Event  $event  The class.
     * @param  Person  $person  Whose badge it was.
     */
    private function waiting(Caller $caller, Event $event, Person $person): bool
    {
        return EventWaitlistEntry::query()->where('event_id', $event->id)->where('person_id', $person->id)->whereNull('ended_at')->exists()
            && $this->reach->givesPerson($caller, $event, $person);
    }

    /**
     * The refusal of a code not taken as anyone's, which names nobody.
     *
     * @param  CredentialNotAcceptedReason  $reason  Why.
     */
    private static function notAccepted(CredentialNotAcceptedReason $reason): Refusal
    {
        return new Refusal(RefusalCode::CredentialNotAccepted, $reason->words(), 'The scanned code was not accepted; reason says why.', reason: $reason);
    }

    /**
     * The refusal of a person not registered for the class, which names nobody and says whether they could
     * register now: registering for the class is open now, by the registrations' own rule, and a seat is
     * free for them.
     *
     * @param  Event  $event  The class.
     */
    private function notRegistered(Event $event): Refusal
    {
        $standing = EventSeats::standing($event, $this->events->rulesOf($event)->seats, $this->taken->of([$event->id])[$event->id] ?? 0, 1)->standing;
        $free = $this->checks->openRefusal($event) === null && ! in_array($standing, [EventSeatsStanding::Full, EventSeatsStanding::NotNeeded], true);

        return new Refusal(
            RefusalCode::NotRegistered,
            $free ? 'This person is not registered for this class. A seat is free: they can register on their own phone.' : 'This person is not registered for this class.',
            'The person scanned holds no registration of this class.',
            seatFree: $free,
        );
    }

    /**
     * The refusal of a pass of another class, which names that class and its day where the caller may read
     * it: a published event that is not private, or any where they read every event.
     *
     * @param  Caller  $caller  Who scanned it.
     * @param  Registration  $registration  The pass's registration, of another class.
     */
    private function otherClass(Caller $caller, Registration $registration): Refusal
    {
        $other = Event::query()->whereKey($registration->event_id)->firstOrFail();
        $readable = ($other->published_at !== null && ! $other->private) || $this->permissions->holdsForEveryRecord($caller, Permission::EventsEventViewAll) === true;
        if (! $readable) {
            return CheckIns::notValid('This pass is for another class.');
        }
        $today = $this->days->dayOf($this->days->now());
        $meetings = array_values(EventMeeting::query()->where('event_id', $other->id)->orderBy('starts_at')->get()->all());
        $next = null;
        foreach ($meetings as $meeting) {
            if ($this->days->dayOf($meeting->starts_at) >= $today) {
                $next = $meeting;

                break;
            }
        }
        $shown = $next ?? ($meetings === [] ? null : $meetings[count($meetings) - 1]);
        $title = $this->events->rulesOf($other)->title;

        return CheckIns::notValid($shown === null
            ? "This pass is for another class, {$title}."
            : "This pass is for another class, {$title}, on ".$this->days->local($shown->starts_at)->format('l, F j').'.');
    }
}
