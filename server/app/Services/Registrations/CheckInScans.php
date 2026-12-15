<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\Authorizer;
use App\Enums\Access\AccessCredentialType;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Registrations\CredentialNotAcceptedReason;
use App\Enums\Sessions\SessionSeatsStatus;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Models\Registrations\SessionWaitlistEntry;
use App\Models\Sessions\Session;
use App\Services\Access\AccessDecision;
use App\Services\Access\CredentialScan;
use App\Services\Sessions\SessionDays;
use App\Services\Sessions\SessionRepository;
use App\Services\Sessions\SessionSeats;
use App\Support\Api\Caller;
use App\Support\Refusal;
use App\Support\Registrations\ScannedRegistration;
use App\Support\Sessions\SeatsTaken;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * Whose registration a code scanned at a session's check-in is (docs/design.md EVT-9, POR-12, ACC-4, ACC-5,
 * EVT-33, SEC-7, SEC-10): the teacher card scans the badge a member shows or the pass a nonmember shows,
 * and this finds the registration of this class to check in, or says why there is none.
 *
 * A scan takes a badge's code and a session pass, and nothing else: a credential of any other type is
 * answered as a code that belongs to nobody. Every refusal here is of a type that fails, so the check-in
 * class's failure limit counts it on the way out, and past its number every call of the caller, a scan or
 * a tap on a name, is refused until the minute ends, before the code is looked at.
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
 * caller is not given ({@see RosterAuthorization::shown()}) is answered as a person not registered, and so is a
 * person on the waiting list whom the roster would not give the caller. A person not registered, and a
 * code not taken, name nobody, whoever calls. Nothing of the text is kept, logged or put in a refusal.
 */
final readonly class CheckInScans
{
    /** The types of credential a scan takes. */
    private const array TAKEN = [AccessCredentialType::Badge, AccessCredentialType::SessionPass];

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction the scan runs in. Its default connection is asked at each call.
     * @param  CredentialScan  $scan  Whose the text is, and its use.
     * @param  SessionDays  $days  The moment now, and the organization's days.
     * @param  SessionPasses  $passes  The registration a pass is for.
     * @param  RosterAuthorization  $authorization  Whose people the caller is given.
     * @param  Authorizer  $permissions  Whether the caller reads every session.
     * @param  SessionRepository  $sessions  A session's seats, as its rules read them.
     * @param  SeatsTaken  $taken  The seats taken.
     * @param  RegistrationChecks  $checks  Whether registering for the class is open now.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private CredentialScan $scan,
        private SessionDays $days,
        private SessionPasses $passes,
        private RosterAuthorization $authorization,
        private Authorizer $permissions,
        private SessionRepository $sessions,
        private SeatsTaken $taken,
        private RegistrationChecks $checks,
    ) {}

    /**
     * The registration of a class a scanned code names, with the type of code it was.
     *
     * @param  Caller  $caller  Who scanned it, allowed to take the session's attendance.
     * @param  Session  $session  The class.
     * @param  string  $presented  The text as it was scanned, a secret.
     * @return ScannedRegistration|Refusal A refusal: `credentialNotAccepted` with its reason;
     *                                     `notRegistered` with whether a seat is free; or
     *                                     `registrationNotValid` for a pass of another class, naming it
     *                                     where the caller may read it, and for a person on the waiting list.
     */
    public function registrationOf(Caller $caller, Session $session, #[\SensitiveParameter] string $presented): ScannedRegistration|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($caller, $session, $presented): ScannedRegistration|Refusal {
            $scanned = $this->scan->scan($presented, $this->days->now(), false, self::TAKEN);
            if ($scanned->person === null || ! in_array($scanned->type, self::TAKEN, true)) {
                return self::notAccepted(CredentialNotAcceptedReason::CredentialUnknown);
            }
            if ($scanned->refusal !== null) {
                return self::notAccepted(CredentialNotAcceptedReason::of($scanned->refusal));
            }
            if ($scanned->type === AccessCredentialType::SessionPass) {
                $registration = $scanned->credentialKey === null ? null : $this->passes->registrationOf($scanned->credentialKey);
                if ($registration === null) {
                    throw new \LogicException('A session pass found names a registration on record.');
                }
                if ($registration->session_id !== $session->id) {
                    return $this->otherClass($caller, $registration);
                }
            } else {
                $registration = Registration::query()->where('session_id', $session->id)->where('person_id', $scanned->person->id)
                    ->orderByRaw('canceled_at IS NULL DESC')->orderByDesc('id')->first();
                if (($registration === null || $registration->canceled_at !== null) && $this->waiting($caller, $session, $scanned->person)) {
                    return CheckIns::notValid('This person is on the waiting list for this class and holds no seat.');
                }
            }
            if ($registration === null || $this->authorization->shown($caller, $session, [$registration]) === []) {
                return $this->notRegistered($session);
            }

            return new ScannedRegistration($registration, $scanned->type);
        });
    }

    /**
     * Whether a person holds a place on the session's waiting list that stands, and the caller would be
     * named them on the roster's own terms.
     *
     * @param  Caller  $caller  Who scanned.
     * @param  Session  $session  The class.
     * @param  Person  $person  Whose badge it was.
     */
    private function waiting(Caller $caller, Session $session, Person $person): bool
    {
        return SessionWaitlistEntry::query()->where('session_id', $session->id)->where('person_id', $person->id)->whereNull('ended_at')->exists()
            && $this->authorization->givesPerson($caller, $session, $person);
    }

    /**
     * The refusal of a code not taken as anyone's, which names nobody.
     *
     * @param  CredentialNotAcceptedReason  $reason  Why.
     */
    public static function notAccepted(CredentialNotAcceptedReason $reason): Refusal
    {
        return new Refusal(RefusalCode::CredentialNotAccepted, $reason->words(), 'The scanned code was not accepted; reason says why.', reason: $reason);
    }

    /**
     * The refusal of a person not registered for the class, which names nobody and says whether they could
     * register now: registering for the class is open now, by the registrations' own rule, and a seat is
     * free for them.
     *
     * @param  Session  $session  The class.
     */
    private function notRegistered(Session $session): Refusal
    {
        $standing = SessionSeats::standing($session, $this->sessions->rulesOf($session)->seats, $this->taken->of([$session->id])[$session->id] ?? 0, 1)->status;
        $free = $this->checks->openRefusal($session) === null && ! in_array($standing, [SessionSeatsStatus::Full, SessionSeatsStatus::NotNeeded], true);

        return self::notRegisteredRefusal($free);
    }

    /**
     * The refusal of a person not registered for the class, which names nobody, by whether a seat is free for them
     * now: the one sentence, which the practice session answers too (docs/design.md EVT-48).
     *
     * @param  bool  $free  Whether registering is open now and a seat is free for them.
     */
    public static function notRegisteredRefusal(bool $free): Refusal
    {
        return new Refusal(
            RefusalCode::NotRegistered,
            $free ? 'This person is not registered for this class. A seat is free: they can register on their own phone.' : 'This person is not registered for this class.',
            'The person scanned holds no registration of this class.',
            seatFree: $free,
        );
    }

    /**
     * The refusal of a pass of another class, which names that class and its day where the caller may read
     * it: a published session that is not private, or any where they read every session.
     *
     * @param  Caller  $caller  Who scanned it.
     * @param  Registration  $registration  The pass's registration, of another class.
     */
    private function otherClass(Caller $caller, Registration $registration): Refusal
    {
        $other = Session::query()->whereKey($registration->session_id)->firstOrFail();
        $readable = ($other->published_at !== null && ! $other->private) || $this->permissions->checkAllRecords($caller, Permission::EventsSessionView) === true;
        if (! $readable) {
            return CheckIns::notValid('This pass is for another class.');
        }
        $title = $this->sessions->rulesOf($other)->title;

        return self::otherClassRefusal($title, $this->days->local($other->starts_at));
    }

    /**
     * The refusal of a pass of another class that the caller may read, naming it and its day: the one
     * sentence, which the practice session answers too (docs/design.md EVT-48).
     *
     * @param  string  $title  The other session's title.
     * @param  \DateTimeImmutable  $day  When it starts, where the organization is.
     */
    public static function otherClassRefusal(string $title, \DateTimeImmutable $day): Refusal
    {
        return CheckIns::notValid("This pass is for another class, {$title}, on ".$day->format('l, F j').'.');
    }
}
