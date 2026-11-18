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
use App\Models\Registrations\Registration;
use App\Services\Access\AccessDecision;
use App\Services\Access\CredentialScan;
use App\Services\Events\EventBook;
use App\Services\Events\EventDays;
use App\Services\Events\EventSeats;
use App\Support\Api\Caller;
use App\Support\Events\SeatsTaken;
use App\Support\Refusal;
use App\Support\Registrations\ScannedRegistration;
use Illuminate\Database\ConnectionInterface;

/**
 * Whose registration a code scanned at a class's check-in is (docs/design.md EVT-9, POR-12, ACC-4, ACC-5,
 * EVT-33, SEC-10): the teacher card scans the badge a member shows or the pass a nonmember shows, and this
 * finds the registration of this class to check in, or says why there is none.
 *
 * The text goes to {@see CredentialScan} alone, inside the caller's transaction, which uses a credential
 * that works once: a badge's code is claimed, so the same code scanned twice at once is taken once. The one
 * decider of entry ({@see AccessDecision}) is not asked, since a check-in asks whether the person is
 * registered and never whether they may come in. A badge, or any credential of a person, names the
 * person, whose registration of this class is then the one checked in; a pass names its own registration.
 *
 * A person is named only where checking them in by hand would name them: a registration whose person the
 * caller is not given ({@see RosterReach::shown()}) is answered as a person not registered. A person not
 * registered, and a code not taken, name nobody, whoever calls. A code that belongs to nobody is counted
 * against the caller, and past the caps is answered as over the limit (ACC-25). Nothing of the text is
 * kept, logged or put in a refusal.
 */
final readonly class CheckInScans
{
    /**
     * @param  ConnectionInterface  $database  The transaction the scan runs in.
     * @param  CredentialScan  $scan  Whose the text is, and its use.
     * @param  EventDays  $days  The moment now, and the organization's days.
     * @param  ClassPasses  $passes  The registration a pass is for.
     * @param  RosterReach  $reach  Whose people the caller is given.
     * @param  UnknownCodeLimit  $unknown  Counts the codes that belong to nobody.
     * @param  PermissionAnswer  $permissions  Whether the caller reads every event.
     * @param  EventBook  $events  An event's seats, as its rules read them.
     * @param  SeatsTaken  $taken  The seats taken.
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
    ) {}

    /**
     * The registration of a class a scanned code names, with the type of code it was.
     *
     * @param  Caller  $caller  Who scanned it, allowed to take the class's attendance.
     * @param  Event  $event  The class.
     * @param  string  $presented  The text as it was scanned, a secret.
     * @return ScannedRegistration|Refusal A refusal: `credentialNotAccepted` with its reason; `overLimit`
     *                                     past the caps on codes that belong to nobody; `notRegistered`
     *                                     with whether a seat is free; `registrationNotValid` for a pass
     *                                     of another class, naming it where the caller may read it.
     */
    public function registrationOf(Caller $caller, Event $event, #[\SensitiveParameter] string $presented): ScannedRegistration|Refusal
    {
        return $this->database->transaction(function () use ($caller, $event, $presented): ScannedRegistration|Refusal {
            $scanned = $this->scan->scan($presented, $this->days->now());
            if ($scanned->person === null || $scanned->type === null) {
                $over = $this->unknown->limitUnknownCode(RateLimitClass::CheckIn, $caller);

                return $over === null ? self::notAccepted(CredentialNotAcceptedReason::CredentialUnknown) : $over->refusal;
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
            }
            if ($registration === null || $this->reach->shown($caller, $event, [$registration]) === []) {
                return $this->notRegistered($event);
            }

            return new ScannedRegistration($registration, $scanned->type);
        });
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
     * The refusal of a person not registered for the class, which names nobody and says whether a seat is
     * free for them to register themselves.
     *
     * @param  Event  $event  The class.
     */
    private function notRegistered(Event $event): Refusal
    {
        $standing = EventSeats::standing($event, $this->events->rulesOf($event)->seats, $this->taken->of([$event->id])[$event->id] ?? 0, 1)->standing;
        $free = $event->canceled_at === null && ! in_array($standing, [EventSeatsStanding::Full, EventSeatsStanding::NotNeeded], true);

        return new Refusal(
            RefusalCode::NotRegistered,
            $free ? 'This person is not registered for this class. A seat is free: they can register on their own phone.' : 'This person is not registered for this class, and no seat is free.',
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
