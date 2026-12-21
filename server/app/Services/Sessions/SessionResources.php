<?php

declare(strict_types=1);

namespace App\Services\Sessions;

use App\Contracts\People\PersonPhotoFiles;
use App\Contracts\Permissions\BatchVisibility;
use App\Contracts\Permissions\TaughtRecords;
use App\Contracts\Sessions\AreaRepository;
use App\Contracts\Sessions\CategoryRepository;
use App\Contracts\Sessions\ProgramRepository;
use App\Contracts\Sessions\RegistrationDetails;
use App\Contracts\Sessions\RosterCounts;
use App\Enums\Catalogue\Permission;
use App\Enums\Payments\PaymentPluginUse;
use App\Enums\Sessions\ProgramAudience;
use App\Enums\Sessions\SessionAskType;
use App\Enums\Sessions\SessionPlaceType;
use App\Enums\Sessions\SessionRegistration;
use App\Enums\Sessions\SessionState;
use App\Http\Resources\Calendar\CalendarArea;
use App\Http\Resources\Calendar\Session as SessionResource;
use App\Http\Resources\Calendar\SessionAsk;
use App\Http\Resources\Calendar\SessionCancellation;
use App\Http\Resources\Calendar\SessionInstructor;
use App\Http\Resources\Calendar\SessionMissing;
use App\Http\Resources\Calendar\SessionMove;
use App\Http\Resources\Calendar\SessionNamed;
use App\Http\Resources\Calendar\SessionOther;
use App\Http\Resources\Calendar\SessionPlace;
use App\Http\Resources\Calendar\SessionToSign;
use App\Http\Resources\Calendar\SessionYours;
use App\Http\Resources\Memberships\Money;
use App\Http\Resources\People\PostalAddress;
use App\Http\Resources\Programs\ProgramPicture;
use App\Http\Resources\Programs\WhoCanCome;
use App\Http\Resources\Programs\WhoCanComeLine;
use App\Http\Resources\Reference;
use App\Http\Resources\SessionChangeRequests\PendingChangeRequest;
use App\Http\Resources\Sessions\EffectiveTerms;
use App\Http\Resources\Sessions\PricingLevel;
use App\Http\Resources\Sessions\SessionRecurrence;
use App\Models\People\Person;
use App\Models\Sessions\Session;
use App\Services\Documents\AttachedDocumentResources;
use App\Services\InstructorPay\PayArrangementReader;
use App\Services\Items\ListedItems;
use App\Services\Programs\ProgramCertifications;
use App\Services\Programs\ProgramLinks;
use App\Services\Programs\ProgramPictures;
use App\Services\Registrations\SessionPurchases;
use App\Services\SessionChangeRequests\SessionChangeRequestReader;
use App\Services\SessionChangeRequests\SessionSignUps;
use App\Services\SessionListings\SessionListingResources;
use App\Support\Api\Caller;
use App\Support\Documents\MarkdownText;
use App\Support\Files\PictureUrls;
use App\Support\PublicId;
use App\Support\Sessions\AgeWords;
use App\Support\Sessions\AreaDetails;
use App\Support\Sessions\BookedArea;
use App\Support\Sessions\CalendarViewer;
use App\Support\Sessions\GuestRule;
use App\Support\Sessions\ManagedSessionDetails;
use App\Support\Sessions\PricingLevelDetails;
use App\Support\Sessions\RegistrationDetail;
use App\Support\Sessions\RegistrationOther;
use App\Support\Sessions\RosterTypes;
use App\Support\Sessions\SessionAccess;
use App\Support\Sessions\SessionRuleSet;
use App\Support\Sessions\TermsInForce;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * The answers of the tags sessions and calendar (docs/design.md EVT-1, EVT-2, EVT-6, EVT-12, EVT-29), built
 * in one place from the records and what the areas, categories and programs parts answer. The calendar's
 * answer names no person but those who teach each session, and carries an online link, and the other facts
 * that manage a session, only to a caller who reads every session. A caller who may read a session's roster is also told how many are registered, when its
 * attendance was submitted, and how many are checked in and marked no-shows, each a count
 * of people registered by name, with the guests among those registered and those checked in, and its
 * roster type in force; the counts are read only for those sessions. The caller who has just submitted a session's attendance is told when.
 */
final readonly class SessionResources
{
    /** Why a draft is closed to its instructors, as its named instructor is told it. */
    public const string DRAFT_CLOSED = 'This session is a draft. Ask an admin to publish it or to take attendance.';

    /**
     * @param  SessionRepository  $repository  The sessions, their areas, categories and age lines.
     * @param  SessionSeats  $seats  How the seats stand.
     * @param  AgeLineCheck  $ageLines  A line for every band.
     * @param  SessionDays  $days  The day a session starts on, and whether it is over.
     * @param  AreaRepository  $areas  The areas' names and addresses.
     * @param  CategoryRepository  $categories  The categories' names.
     * @param  ProgramRepository  $programs  The programs' names.
     * @param  ConnectionResolverInterface  $connections  Reads the last session of each run. Its default connection is asked at each call.
     * @param  SessionTermsReader  $terms  Each session's terms.
     * @param  RegistrationDetails  $registrations  What each session is to the caller, as the registrations part answers it.
     * @param  SessionRules  $rules  What each event is and who can come, a class's from its program.
     * @param  SessionAccessPlaces  $places  What each session's registrations open, each place by its summary.
     * @param  ProgramCertifications  $certifications  What each class's program requires before registering.
     * @param  WaitlistModes  $modes  The way each session's waiting list works.
     * @param  SessionInstructors  $instructors  Who teaches each session.
     * @param  TaughtRecords  $permissions  Whether the caller may take each session's attendance, and read its roster.
     * @param  PersonPhotoFiles  $photos  Which instructors gave a photo.
     * @param  RosterCounts  $counts  How each roster stands, for a caller who may read it.
     * @param  SessionChangeRequestReader  $changeRequests  The request each class has waiting, for a caller who may read it.
     * @param  SessionSignUps  $signUps  Which classes anybody is signed up for, for an instructor who may ask to move or cancel them.
     * @param  PayArrangementReader  $pay  How each session's instructors are paid, for a caller who sees money.
     * @param  RosterTypes  $rosterTypes  Each session's roster type in force, from its program's.
     * @param  SessionListingResources  $listings  Where each session is posted, for an admin's read.
     * @param  ProgramPictures  $pictures  Each session's picture: its program's.
     * @param  AttachedDocumentResources  $documents  The documents each class's program carries, those the caller may read.
     * @param  SessionRanges  $ranges  What a cancel or a move of each session would change, for an admin's read.
     * @param  SessionLinks  $links  The links each session lists of its own, and who is given them.
     * @param  ProgramLinks  $programLinks  The links each session's program lists of its own.
     * @param  SessionAgreements  $agreements  What each session asks to be signed.
     * @param  BatchVisibility  $visible  What the caller sees of the names of the other people they may register, read for them all at once.
     * @param  ListedItems  $items  The Store items each lists.
     * @param  PictureUrls  $addresses  The URL of each instructor's photo and of each session's picture.
     * @param  EarlyStarts  $early  When check-in at each session opens.
     */
    public function __construct(
        private SessionRepository $repository,
        private SessionSeats $seats,
        private AgeLineCheck $ageLines,
        private SessionDays $days,
        private AreaRepository $areas,
        private CategoryRepository $categories,
        private ProgramRepository $programs,
        private ConnectionResolverInterface $connections,
        private SessionTermsReader $terms,
        private RegistrationDetails $registrations,
        private SessionRules $rules,
        private SessionAccessPlaces $places,
        private ProgramCertifications $certifications,
        private WaitlistModes $modes,
        private SessionInstructors $instructors,
        private TaughtRecords $permissions,
        private PersonPhotoFiles $photos,
        private RosterCounts $counts,
        private SessionChangeRequestReader $changeRequests,
        private SessionSignUps $signUps,
        private PayArrangementReader $pay,
        private RosterTypes $rosterTypes,
        private SessionListingResources $listings,
        private ProgramPictures $pictures,
        private AttachedDocumentResources $documents,
        private SessionRanges $ranges,
        private SessionLinks $links,
        private ProgramLinks $programLinks,
        private SessionAgreements $agreements,
        private BatchVisibility $visible,
        private ListedItems $items,
        private PictureUrls $addresses,
        private EarlyStarts $early,
    ) {}

    /**
     * Sessions as the calendar answers them: whole, but for an event for members to a caller outside its
     * audience who does not teach it, which is answered short (docs/design.md EVT-2, EVT-11, R402): its id, title, who can come, its start and end, canceling,
     * whether it is over and its last move without its reason, a class's program, which anyone reads (EVT-17),
     * and, read by its id, the words that say who it is for. The short answer gives nothing of where it is held.
     *
     * @param  list<Session>  $sessions  The sessions.
     * @param  CalendarViewer  $viewer  Who reads them, for the price they would pay and whether they are in the audience of the sessions for members.
     * @param  ?Person  $caller  The person signed in, who is told what each session is to them; null for none.
     * @param  bool  $byId  Whether the session was read by its id, so a short answer also says who it is for.
     * @param  ?Caller  $asking  The call, which says whether the person may take each session's attendance; null to answer that they may not.
     * @param  bool  $submitted  Whether the caller has just submitted the events' attendance, and so is told when, even where their right over the session ended with it.
     * @param  bool  $audienceLifted  Whether a walk-in code lifts the audience for this read (EVT-40), so a session for members is answered whole to a caller outside it, at the price they would pay, and with no picture, whose bytes such a reader is not given.
     * @param  bool  $everySession  Whether the caller reads every session ({@see ProgramAudiences::readsEverySession()}), and so is answered each session whole, whatever its audience, with the facts that manage it (ADM-1, EVT-26): where each is posted where it was read by its id.
     * @param  bool  $withOthers  Whether what each session answered whole is to the caller also names the other people they may register (EVT-3): for the read of one session alone.
     * @param  bool  $withItems  Whether each session answered whole gives the Store items it lists (EVT-45), as the list kept to the caller's own sessions gives them; a read by id gives them either way.
     * @return list<SessionResource> In the order given.
     */
    public function calendar(array $sessions, CalendarViewer $viewer, ?Person $caller = null, bool $byId = false, ?Caller $asking = null, bool $submitted = false, bool $audienceLifted = false, bool $everySession = false, bool $withOthers = false, bool $withItems = false): array
    {
        $outside = $audienceLifted || $everySession ? null : $viewer->excluded;
        $audiences = [];
        $rules = $this->rules->of($sessions);
        foreach ($rules as $key => $set) {
            $audiences[$key] = $set->whoCanCome->audience;
        }
        // A person who teaches a session for members is answered it whole, wherever they stand (EVT-11).
        $taught = $outside === null || $caller === null ? [] : $this->instructors->taughtBy($caller, array_values(array_filter($sessions, static fn (Session $session): bool => $audiences[$session->id] === ProgramAudience::Members)));
        $shown = $outside === null ? $sessions : array_values(array_filter($sessions, static fn (Session $session): bool => $audiences[$session->id] !== ProgramAudience::Members || in_array($session->id, $taught, true)));
        $whole = [];
        $rights = $asking === null || $shown === [] ? [[], [], [], [], [], [], []] : $this->rosterRights($asking, $shown, $caller !== null);
        $managed = $everySession ? $this->getManagedDetails($shown, $rules, $rights, rows: ! $byId) : [];
        // A walk-in code's answer carries no picture: its reader is not given the bytes (EVT-40, EVT-38).
        foreach ($this->whole($shown, $viewer, $caller, rules: $everySession ? $rules : null, rights: $rights, submitted: $submitted ? array_map(static fn (Session $session): int => $session->id, $shown) : [], withPictures: ! $audienceLifted, presentedTo: $asking ?? Caller::nobody(), managed: $managed, everySession: $everySession, withOthers: $withOthers && $caller !== null, withItems: $byId || $withItems) as $index => $answer) {
            $whole[$shown[$index]->id] = $answer;
        }
        if ($outside === null) {
            return array_values($whole);
        }
        $short = array_values(array_filter($sessions, static fn (Session $session): bool => ! isset($whole[$session->id])));
        $rules = $this->rules->of($short);
        $teaching = $this->teachingYours($short, $caller, $asking);
        $shortTaught = $caller === null ? [] : $this->instructors->of($short);
        $closed = $this->teachingClosed($short, $caller, $shortTaught, $rules);
        $reasons = $this->teachingClosedReasons($short, $caller, $shortTaught, $rules, $closed, array_keys(array_filter($teaching, static fn (SessionYours $one): bool => $one->mayTakeAttendance)));
        // A class's program is read by anyone, so the short answer names it (EVT-2, EVT-17).
        $programs = $this->programs->getByKeys(array_values(array_unique(array_map(static fn (Session $session): int => $session->program_id, $short))));

        return array_map(fn (Session $session): SessionResource => $whole[$session->id] ?? new SessionResource(
            $session->publicId(),
            $rules[$session->id]->title,
            $this->whoCanCome($rules[$session->id]),
            $session->starts_at,
            $session->ends_at,
            $this->days->dayOf($session->starts_at),
            false,
            type: ($programs[$session->program_id] ?? throw new \LogicException('A session names a program that is on record.'))->type,
            program: new SessionNamed($programs[$session->program_id]->id, $programs[$session->program_id]->name),
            cancellation: self::cancellation($session),
            forWhom: $byId ? $outside->message : null,
            over: $this->repository->isOver($session),
            move: self::move($session, false),
            yours: $teaching[$session->id] ?? null,
            teachingClosedAt: $closed[$session->id] ?? null,
            teachingClosedReason: $reasons[$session->id] ?? null,
            inRun: ($teaching[$session->id] ?? null)?->maySetLinks === true ? self::inRun($session) : null,
        ), $sessions);
    }

    /**
     * What each session answered short is to a caller who teaches it (EVT-11): what concerns teaching it,
     * whether they may take its attendance and whether a move or a cancel of theirs would be made at once,
     * and of registering what is so for them as for any person outside its audience. Nothing for a session
     * they do not teach, and nothing asked at all where they teach none.
     *
     * @param  list<Session>  $sessions  The sessions answered short.
     * @param  ?Person  $caller  The person signed in; null for none.
     * @param  ?Caller  $asking  The call; null to tell nothing.
     * @return array<int, SessionYours> By the sessions' row keys.
     */
    private function teachingYours(array $sessions, ?Person $caller, ?Caller $asking): array
    {
        if ($caller === null || $asking === null || $sessions === []) {
            return [];
        }
        $keys = $this->instructors->taughtBy($caller, $sessions);
        $taught = array_values(array_filter($sessions, static fn (Session $session): bool => in_array($session->id, $keys, true)));
        if ($taught === []) {
            return [];
        }
        $details = $this->registrations->listForPerson($caller, $taught, $asking);
        [$takers, , , $askers, $messagers, $setters, $submitters] = $this->rosterRights($asking, $taught, true);
        $movable = $this->movable($taught, $askers);
        $resources = [];
        foreach ($taught as $session) {
            if (isset($details[$session->id])) {
                $resources[$session->id] = self::getYoursResource($details[$session->id], in_array($session->id, $takers, true), in_array($session->id, $submitters, true), in_array($session->id, $movable, true), self::mayMessage($session, $messagers), self::mayMessage($session, $setters));
            }
        }

        return $resources;
    }

    /**
     * When each of some sessions closed to its instructors, for a caller named as one of them (EVT-11): an
     * session that would count for them, published or private, not canceled and registered for here, that
     * has ended and whose attendance is not submitted, and whose relationship `instructor` no longer holds
     * for them, which is then because the organization's days have passed since it ended
     * ({@see SessionInstructors::getAuthorizationEndsAt()}). Nothing asked where they are named on none.
     *
     * @param  list<Session>  $sessions  The sessions.
     * @param  ?Person  $caller  The person signed in; null for none.
     * @param  array<int, list<Person>>  $taught  Who is named on each, by their row keys.
     * @param  array<int, SessionRuleSet>  $rules  What each is, by their row keys, with its program's registration.
     * @return array<int, \DateTimeImmutable> By the sessions' row keys.
     */
    private function teachingClosed(array $sessions, ?Person $caller, array $taught, array $rules): array
    {
        if ($caller === null) {
            return [];
        }
        $now = $this->days->now();
        $ends = [];
        foreach ($sessions as $session) {
            $named = in_array($caller->id, array_map(static fn (Person $person): int => $person->id, $taught[$session->id] ?? []), true);
            if (! $named || $session->attendance_submitted_at !== null || $session->canceled_at !== null
                || $rules[$session->id]->program->registration !== SessionRegistration::Here || ($session->published_at === null && ! $session->private)) {
                continue;
            }
            $last = $session->ends_at->toDateTimeImmutable();
            if ($last <= $now) {
                $ends[$session->id] = $last;
            }
        }
        if ($ends === []) {
            return [];
        }
        $still = $this->instructors->taughtBy($caller, array_values(array_filter($sessions, static fn (Session $session): bool => isset($ends[$session->id]))));
        $closed = [];
        foreach ($ends as $key => $last) {
            if (! in_array($key, $still, true)) {
                $closed[$key] = $this->instructors->getAuthorizationEndsAt($last);
            }
        }

        return $closed;
    }

    /**
     * Why each of some sessions is closed to its instructors, for a caller named as one of them who may not
     * take its attendance (EVT-11), in the one sentence a page shows in place of the controls of taking it: a
     * draft, which no instructor reaches until it is published, or one closed since the organization's days
     * after it ended passed ({@see self::teachingClosed()}). Nothing for a session canceled, one not
     * registered for here, or one whose attendance is submitted, nor for a session the caller may take the
     * attendance of by a role.
     *
     * @param  list<Session>  $sessions  The sessions.
     * @param  ?Person  $caller  The person signed in; null for none.
     * @param  array<int, list<Person>>  $taught  Who is named on each, by their row keys.
     * @param  array<int, SessionRuleSet>  $rules  What each is, by their row keys, with its program's registration.
     * @param  array<int, \DateTimeImmutable>  $closed  When each closed to its instructors, as {@see self::teachingClosed()} answers it.
     * @param  list<int>  $takers  The row keys of the sessions whose attendance the caller may take.
     * @return array<int, string> By the sessions' row keys.
     */
    private function teachingClosedReasons(array $sessions, ?Person $caller, array $taught, array $rules, array $closed, array $takers): array
    {
        if ($caller === null) {
            return [];
        }
        $reasons = [];
        foreach ($sessions as $session) {
            $named = in_array($caller->id, array_map(static fn (Person $person): int => $person->id, $taught[$session->id] ?? []), true);
            if (! $named || in_array($session->id, $takers, true) || $session->attendance_submitted_at !== null || $session->canceled_at !== null
                || $rules[$session->id]->program->registration !== SessionRegistration::Here) {
                continue;
            }
            if ($session->published_at === null && ! $session->private) {
                $reasons[$session->id] = self::DRAFT_CLOSED;
            } elseif (isset($closed[$session->id])) {
                $days = $this->instructors->getDaysAfterEnd();
                $reasons[$session->id] = 'This session ended more than '.$days.' '.($days === 1 ? 'day' : 'days').' ago. An admin takes its attendance now.';
            }
        }

        return $reasons;
    }

    /**
     * Sessions answered whole, as a caller in their audience and the admins read them.
     *
     * @param  list<Session>  $sessions  The sessions.
     * @param  CalendarViewer  $viewer  Who reads them, for the price they would pay.
     * @param  ?Person  $caller  The person signed in, who is told what each session is to them; null for none.
     * @param  ?array<int, SessionRuleSet>  $rules  What each is, as read already; null to read it here.
     * @param  array{0: list<int>, 1: list<int>, 2: list<int>, 3: list<int>, 4: list<int>, 5: list<int>, 6: list<int>}  $rights  The row keys of the sessions whose attendance the caller may take, then of those whose roster they may read, then of those whose waiting request to move or cancel them they are told of, then of those they may ask to move or cancel, then of those whose people registered they may message, then of those whose links they may set, then of those whose attendance they may submit, as {@see rosterRights()} answers them.
     * @param  list<int>  $submitted  The row keys of the sessions whose attendance the caller has just submitted, who is told when whatever their right now.
     * @param  bool  $withPictures  Whether each session's picture is given; false for a read whose reader is not given its bytes.
     * @param  ?Caller  $presentedTo  Who is calling, who is presented the documents of each class's program they may read; null for none.
     * @param  array<int, ManagedSessionDetails>  $managed  The facts that manage each session, by its row key, for a caller who reads every session; none for any other.
     * @param  ?bool  $everySession  Whether the caller reads every session, where it was asked already; null to ask it where the links need it.
     * @param  bool  $withOthers  Whether each names the other people the caller may register.
     * @param  bool  $withItems  Whether each gives the Store items it lists, read for the page at once; left out otherwise.
     * @return list<SessionResource> In the order given.
     */
    private function whole(array $sessions, CalendarViewer $viewer, ?Person $caller, ?array $rules = null, array $rights = [[], [], [], [], [], [], []], array $submitted = [], bool $withPictures = true, ?Caller $presentedTo = null, array $managed = [], ?bool $everySession = null, bool $withOthers = false, bool $withItems = false): array
    {
        if ($sessions === []) {
            return [];
        }
        $rules ??= $this->rules->of($sessions);
        $seats = $this->seats->of($sessions, $rules);
        $soldOut = $this->seats->soldOutLevels($sessions, $rules);
        // The areas each session books, the first its place on the calendar, read for the page at once (EVT-25).
        $booked = $this->repository->areasOf($sessions);
        $areas = $this->areas->getByKeys(array_values(array_unique(array_map(static fn (BookedArea $area): int => $area->areaKey, array_merge([], ...array_values($booked))))));
        $programs = $this->programs->getByKeys(array_values(array_unique(array_map(static fn (Session $session): int => $session->program_id, $sessions))));
        $categories = $this->categories->getByKeys(array_values(array_unique(array_merge([], ...array_values(array_map(static fn (SessionRuleSet $set): array => $set->categoryKeys, $rules))))));
        $yours = $caller === null ? [] : $this->registrations->listForPerson($caller, $sessions, $presentedTo ?? Caller::nobody());
        // The other people the caller may register are named on the read of one session alone (EVT-3).
        $others = [];
        if ($withOthers && $caller !== null) {
            $found = [];
            foreach ($sessions as $session) {
                $found[$session->id] = $this->registrations->listOthers($caller, $session);
            }
            // What the caller sees of each one's name is read for them all at once.
            $people = [];
            foreach (array_merge([], ...array_values($found)) as $other) {
                $people[$other->person->id] = $other->person;
            }
            $seen = $people === [] ? [] : $this->visible->listVisibleClasses($presentedTo ?? Caller::nobody(), array_values($people));
            foreach ($found as $key => $named) {
                $others[$key] = array_map(static fn (RegistrationOther $other): SessionOther => SessionOther::of($other, $seen[$other->person->public_id] ?? []), $named);
            }
        }
        $programKeys = array_map(static fn (Session $session): int => $session->program_id, $sessions);
        $required = $this->certifications->requiredOf($programKeys);
        $granted = $this->certifications->grantedOf($programKeys);
        $reserved = $this->registrations->getWaitlistReservedUntilBySession($sessions);
        $taught = $this->instructors->of($sessions);
        $withPhoto = $this->photos->getGivenPhotos(array_values(array_unique(array_map(static fn (Person $person): int => $person->id, array_merge([], ...array_values($taught))))));
        [$takers, $readers, $changeReaders, $askers, $messagers, $setters, $submitters] = $rights;
        // Counted only for the sessions whose roster the caller may read, and not at all where there is none.
        $readable = array_values(array_filter($sessions, static fn (Session $session): bool => in_array($session->id, $readers, true)));
        $counts = $readable === [] ? [] : $this->counts->getCountsBySession($readable);
        $pending = $this->pendingChangeRequests($changeReaders);
        $movable = $yours === [] ? [] : $this->movable($sessions, $askers);
        $closed = $this->teachingClosed($sessions, $caller, $taught, $rules);
        $reasons = $this->teachingClosedReasons($sessions, $caller, $taught, $rules, $closed, $takers);
        // A session's picture is its program's, read for them all however many there are.
        $pictures = $withPictures ? $this->pictures->of(array_values(array_unique(array_map(static fn (Session $session): int => $session->program_id, $sessions)))) : [];
        // A class's documents are its program's, read for the page at once and kept to those the caller may read (CNT-7).
        $documents = $presentedTo === null ? [] : $this->documents->ofPrograms(array_values(array_unique($programKeys)), $presentedTo);
        // The Store items each lists, a class's its program's, read for the page at once, and only where the answer gives them (EVT-45).
        $items = $withItems ? $this->items->idsOfEach($sessions) : [];
        // The links each session lists of its own, read for the page at once, and given only to those its rule gives them (EVT-11).
        $linked = $presentedTo === null ? [] : $this->links->givenTo($presentedTo, $sessions, $everySession, $caller);
        $links = $this->links->of($linked);
        // Their programs' links are given by the same rule, read through each program for the page at once.
        $programLinks = $linked === [] ? [] : $this->programLinks->of(array_values(array_unique(array_map(static fn (Session $session): int => $session->program_id, array_filter($sessions, static fn (Session $session): bool => in_array($session->id, $linked, true))))));
        // What each session asks to be signed, read for the page at once by the one function that decides it.
        $agreements = array_map(static fn (array $asked): array => array_map(static fn (array $one): SessionToSign => SessionToSign::of(['documentId' => $one['document']->public_id, 'versionNumber' => $one['version']->number, 'title' => $one['version']->title]), $asked), $this->agreements->ofEach($sessions, $rules));

        return array_map(function (Session $session) use ($agreements, $booked, $rules, $seats, $soldOut, $areas, $programs, $categories, $viewer, $yours, $required, $reserved, $taught, $withPhoto, $takers, $messagers, $counts, $submitted, $granted, $pending, $movable, $closed, $reasons, $pictures, $documents, $presentedTo, $managed, $setters, $linked, $links, $programLinks, $submitters, $others, $items, $withItems): SessionResource {
            $details = $managed[$session->id] ?? null;
            $set = $rules[$session->id];
            $program = $programs[$session->program_id] ?? throw new \LogicException('A session names a program that is on record.');
            $firstArea = ($booked[$session->id] ?? [])[0] ?? null;
            $area = $firstArea === null || $session->place_type !== SessionPlaceType::Area ? null : ($areas[$firstArea->areaKey] ?? null);
            // What the checkout of its seats asks, for anyone, given only where a seat at it can cost anything (PAY-4).
            $pays = self::seatCanCost($set);
            // A retired level is shown to whoever manages the session alone (EVT-43).
            $shownLevels = $details !== null ? $set->pricingLevels : $set->offered();
            $lowest = $set->lowest($viewer->priceFor(), $soldOut[$session->id])?->totalMoney($viewer->priceFor());
            $named = [];
            foreach ($set->categoryKeys as $key) {
                if (isset($categories[$key])) {
                    $named[] = new SessionNamed($categories[$key]->id, $categories[$key]->name);
                }
            }

            return new SessionResource(
                $session->publicId(),
                $set->title,
                $this->whoCanCome($set),
                $session->starts_at,
                $session->ends_at,
                $this->days->dayOf($session->starts_at),
                true,
                type: $set->program->type,
                program: new SessionNamed($program->id, $program->name),
                cancellation: self::cancellation($session),
                description: $set->description,
                descriptionText: MarkdownText::plain($set->description),
                categories: $named,
                place: self::placeOf($session, $area),
                areas: self::areasOf($booked[$session->id] ?? [], $areas),
                registration: $set->program->registration,
                seats: $seats[$session->id]->withWaitlist($this->takesRegistrations($session, $set), $reserved[$session->id] ?? null),
                pricingLevels: array_map(static fn (PricingLevelDetails $level): PricingLevel => PricingLevel::of($level, in_array($level->key, $soldOut[$session->id], true)), $shownLevels),
                priceFor: $viewer->priceFor(),
                lowestPrice: $lowest === null ? null : Money::of($lowest),
                severalPricingLevels: $set->several(),
                checkoutUse: $pays ? PaymentPluginUse::forCheckout(false, SessionPurchases::SAVES_METHOD, []) : null,
                savesMethod: $pays ? SessionPurchases::SAVES_METHOD : null,
                asks: $this->asks($set, $agreements[$session->id] ?? []),
                agreementsAsked: $set->agreementsAsked,
                pricingLevelChangeHoursBefore: $set->program->pricingLevelChangeHoursBefore,
                pricingLevelChangeAllowed: $set->program->pricingLevelChangeAllowed,
                registrationClosesHoursBefore: $session->registration_closes_hours_before,
                cancelHoursBefore: $session->cancel_hours_before,
                cancellationFeePercent: $session->cancellation_fee_percent,
                keepsMaterialsFee: $set->keepsMaterialsFee,
                itemIds: $withItems ? $items[$session->id] ?? [] : null,
                agreements: $agreements[$session->id] ?? [],
                dateOfBirthAsked: $this->ageLines->asksAge($set->whoCanCome->ageLines),
                over: $this->repository->isOver($session),
                started: $this->repository->hasStarted($session),
                move: self::move($session, true),
                effectiveTerms: $this->effectiveTerms($session, $set),
                effectiveReviewsAsked: $set->program->isClass() ? $set->program->reviewsAsked : null,
                yours: isset($yours[$session->id]) ? self::getYoursResource($yours[$session->id], in_array($session->id, $takers, true), in_array($session->id, $submitters, true), in_array($session->id, $movable, true), self::mayMessage($session, $messagers), self::mayMessage($session, $setters), $others[$session->id] ?? null) : null,
                note: $session->note,
                guestLimit: GuestRule::limitOf($session, $set, isset($required[$session->program_id])),
                requiredCertifications: array_map(Reference::of(...), $required[$session->program_id] ?? []),
                grantedCertifications: array_map(Reference::of(...), $granted[$session->program_id] ?? []),
                waitlistMode: $this->modes->of($session),
                instructors: array_map(fn (Person $person): SessionInstructor => SessionInstructor::of($person, isset($withPhoto[$person->id]) ? $this->addresses->ofSessionInstructor($session->publicId(), $person->publicId(), $withPhoto[$person->id]->keptAt) : null), $taught[$session->id] ?? []),
                registeredCount: isset($counts[$session->id]) ? $counts[$session->id]->registered : null,
                registeredGuestCount: isset($counts[$session->id]) ? $counts[$session->id]->registeredGuests : null,
                checkedInCount: isset($counts[$session->id]) ? $counts[$session->id]->checkedIn : null,
                completedCount: isset($counts[$session->id]) ? $counts[$session->id]->completed : null,
                noShowCount: isset($counts[$session->id]) ? $counts[$session->id]->noShows : null,
                guestsCheckedInCount: isset($counts[$session->id]) ? $counts[$session->id]->guestsCheckedIn : null,
                rosterType: isset($counts[$session->id]) ? $this->rosterTypes->inForce($program->rosterType) : null,
                attendanceSubmittedAt: isset($counts[$session->id]) || in_array($session->id, $submitted, true) ? $session->attendance_submitted_at : null,
                teachingClosedAt: $closed[$session->id] ?? null,
                teachingClosedReason: $reasons[$session->id] ?? null,
                pendingChangeRequest: $pending[$session->id] ?? null,
                picture: isset($pictures[$session->program_id]) ? ProgramPicture::of($pictures[$session->program_id][0], $this->addresses->ofProgramPicture($program->id, $pictures[$session->program_id][0]->publicId())) : null,
                documents: $presentedTo === null ? null : $documents[$session->program_id] ?? [],
                links: in_array($session->id, $linked, true) ? $links[$session->id] ?? [] : null,
                programLinks: in_array($session->id, $linked, true) ? $programLinks[$session->program_id] ?? [] : null,
                // Told to whoever may set its links, who chooses how far a change reaches, and to the admins (EVT-11, EVT-15).
                inRun: ($details !== null || (isset($yours[$session->id]) && self::mayMessage($session, $setters))) ? self::inRun($session) : null,
                state: $details?->state,
                private: $details?->private,
                onlineLink: $details?->onlineLink,
                recordedAt: $details?->recordedAt,
                createdAt: $details?->createdAt,
                publishedAt: $details?->publishedAt,
                firstOfRunId: $details?->firstOfRunId,
                runEndsOn: $details?->runEndsOn,
                recurrence: $details?->recurrence,
                access: $details?->access,
                waitlistModeOwn: $details?->waitlistModeOwn,
                instructorsNotCertified: $details?->instructorsNotCertified,
                mayTakeAttendance: $details?->mayTakeAttendance,
                maySubmitAttendance: $details?->maySubmitAttendance,
                payArrangement: $details?->payArrangement,
                listings: $details?->listings,
                ranges: $details?->ranges,
                checkInOpensAt: $this->early->opensAt($session->starts_at),
            );
        }, $sessions);
    }

    /**
     * Whether a seat at a session can cost anything, whoever buys it: it is registered for here, and a
     * member's price, a nonmember's price or a materials fee of a level it offers is above zero. It does not depend on who
     * reads it, so no rule of who pays which price is repeated here. A price or a fee that is not set is
     * nothing to pay.
     *
     * @param  SessionRuleSet  $set  What it is, with its prices and its program's registration.
     */
    private static function seatCanCost(SessionRuleSet $set): bool
    {
        if ($set->program->registration !== SessionRegistration::Here) {
            return false;
        }
        foreach ($set->offered() as $level) {
            foreach ([$level->memberPrice, $level->nonmemberPrice, $level->materialsFee] as $amount) {
                if ($amount !== null && $amount->amount > 0) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * What the admins who run sessions are told of each session beside what the calendar answers (docs/design.md
     * ADM-1, EVT-26, EVT-29, CERT-11, INS-3, PAY-67), read for the page at once, in a number of statements
     * that does not grow with it.
     *
     * @param  list<Session>  $sessions  The sessions.
     * @param  array<int, SessionRuleSet>  $rules  What each is, as read already.
     * @param  array{0: list<int>, 1: list<int>, 2: list<int>, 3: list<int>, 4: list<int>, 5: list<int>, 6: list<int>}  $rights  The caller's rights over each session's roster, as {@see rosterRights()} answers them.
     * @param  bool  $rows  Whether they are the rows of a list, built without where each is posted.
     * @return array<int, ManagedSessionDetails> By the sessions' row keys.
     */
    private function getManagedDetails(array $sessions, array $rules, array $rights, bool $rows): array
    {
        if ($sessions === []) {
            return [];
        }
        [$takers, $readers, , , , , $submitters] = $rights;
        $runEnds = $this->runEnds($sessions);
        $firsts = [];
        // A run's rule is kept on its first session, read in the same statement as the first session's id.
        $runRules = [];
        $firstKeys = array_values(array_unique(array_filter(array_map(static fn (Session $session): ?int => $session->first_of_run_session_id, $sessions), static fn (?int $key): bool => $key !== null)));
        foreach ($this->repository->byKeys($firstKeys) as $first) {
            $firsts[$first->id] = $first->publicId();
            $runRules[$first->id] = $first->recurrence;
        }
        $stored = $this->repository->accessOf($sessions);
        $access = $this->places->getResources(array_map(static fn (Session $session): SessionAccess => $stored[$session->id], $sessions));
        // Read for every caller, in a few statements for the page: the answer writer gives it only to one who sees money.
        $pay = $this->pay->ofSessions($sessions);
        $listings = $rows ? [] : $this->listings->ofSessions($sessions);
        $ranges = $rows ? [] : $this->ranges->countsOf($sessions);
        // Who teaches a class without holding its program's instructor certification now: the class keeps them (CERT-11).
        $classes = [];
        foreach ($sessions as $session) {
            $classes[$session->id] = $session->program_id;
        }
        $notCertified = $this->certifications->notCertifiedToTeach($classes, $this->instructors->of($sessions));
        $details = [];
        foreach ($sessions as $index => $session) {
            $details[$session->id] = new ManagedSessionDetails(
                $session->state(),
                $session->private,
                $session->online_link,
                $session->recorded_at,
                $session->created_at,
                $session->published_at,
                $session->first_of_run_session_id === null ? null : ($firsts[$session->first_of_run_session_id] ?? null),
                $runEnds[$session->first_of_run_session_id ?? $session->id] ?? null,
                SessionRecurrence::ofText($session->first_of_run_session_id === null ? $session->recurrence : ($runRules[$session->first_of_run_session_id] ?? null)),
                $access[$index],
                $session->waitlist_mode !== null,
                $notCertified[$session->id] ?? [],
                in_array($session->id, $readers, true) ? in_array($session->id, $takers, true) : null,
                in_array($session->id, $readers, true) ? in_array($session->id, $submitters, true) : null,
                $pay[$session->id] ?? null,
                $rows ? null : ($listings[$session->id] ?? null),
                $rows ? null : ($ranges[$session->id] ?? null),
            );
        }

        return $details;
    }

    /**
     * Who can come, as the API gives it: who it is for and the line for every age band as the bands are set
     * now.
     *
     * @param  SessionRuleSet  $set  What the session is and who can come.
     */
    private function whoCanCome(SessionRuleSet $set): WhoCanCome
    {
        return new WhoCanCome($set->whoCanCome->audience, array_map(static fn (array $band): WhoCanComeLine => WhoCanComeLine::of($band['band'], $band['line']), $this->ageLines->forEveryBand($set->whoCanCome->ageLines)));
    }

    /**
     * The summary of the area a session is held in; null for none.
     *
     * @param  ?AreaDetails  $area  The area; null where the session names none.
     */
    private static function summary(?AreaDetails $area): ?Reference
    {
        if ($area === null) {
            return null;
        }
        $id = PublicId::fromText($area->id);

        return $id instanceof PublicId ? Reference::byId($id, $area->name) : null;
    }

    /**
     * Where a session is held, as its whole answer gives it: the area with its address, online, or the words
     * of a place elsewhere; null for a draft with no place yet. The short answer, which {@see calendar()}
     * gives a caller outside the audience of a session for members, gives no place at all (EVT-2).
     *
     * @param  Session  $session  The session.
     * @param  ?AreaDetails  $area  The area it is held in; null where it names none.
     */
    private static function placeOf(Session $session, ?AreaDetails $area): ?SessionPlace
    {
        return match ($session->place_type) {
            null => null,
            SessionPlaceType::Area => new SessionPlace(SessionPlaceType::Area, self::summary($area), PostalAddress::of($area?->address), null),
            SessionPlaceType::Online => new SessionPlace(SessionPlaceType::Online, null, null, null),
            SessionPlaceType::Elsewhere => new SessionPlace(SessionPlaceType::Elsewhere, null, null, $session->place_words),
        };
    }

    /**
     * A session's last move after it was published, as the calendar gives it; null for none. Its reason is
     * given only with the whole answer, which {@see calendar()} gives a caller in the session's audience
     * (EVT-2); the short answer says when it moved.
     *
     * @param  Session  $session  The session.
     * @param  bool  $whole  Whether the session is answered whole to this caller.
     */
    private static function move(Session $session, bool $whole): ?SessionMove
    {
        return $session->moved_at === null || $session->move_reason === null ? null : new SessionMove($session->moved_at, $whole ? $session->move_reason : null);
    }

    /**
     * A session's canceling as the calendar gives it; null while it is not canceled.
     *
     * @param  Session  $session  The session.
     */
    private static function cancellation(Session $session): ?SessionCancellation
    {
        return $session->canceled_at === null || $session->cancel_reason === null ? null : new SessionCancellation($session->canceled_at, $session->cancel_reason);
    }

    /**
     * The areas a session books as the calendar gives them, each with its part.
     *
     * @param  list<BookedArea>  $booked  The areas it books, in order.
     * @param  array<int, AreaDetails>  $areas  Those areas, by their row keys.
     * @return list<CalendarArea>
     */
    private static function areasOf(array $booked, array $areas): array
    {
        return array_values(array_filter(array_map(static function (BookedArea $area) use ($areas): ?CalendarArea {
            $reference = self::summary($areas[$area->areaKey] ?? null);

            return $reference === null ? null : new CalendarArea($reference, $area->startsAt, $area->endsAt);
        }, $booked)));
    }

    /**
     * A session's terms in force as its whole answer gives them (EVT-7, EVT-44): its own deadlines and fee with
     * the moments they fall on, and its program's change of pricing level and materials fee, each the setting's
     * where it states none, as the one reader of the terms and the session's rules work them out.
     *
     * @param  Session  $session  The session.
     * @param  SessionRuleSet  $set  What it is, its program's terms in force among it.
     */
    private function effectiveTerms(Session $session, SessionRuleSet $set): EffectiveTerms
    {
        $terms = $this->terms->termsOf($session);

        return EffectiveTerms::of(new TermsInForce($terms->closesHoursBefore, $set->pricingLevelChangeHoursBefore, $terms->cancelHoursBefore, $terms->cancellationFeePercent, $set->keepsMaterialsFee), $terms->fullRefundUntil, $terms->closesAt);
    }

    /**
     * Whether a session takes registrations now: published and not canceled, registered for here, not over,
     * and before registration closes.
     *
     * @param  Session  $session  The session.
     * @param  SessionRuleSet  $set  What it is, with its program's registration.
     */
    private function takesRegistrations(Session $session, SessionRuleSet $set): bool
    {
        if ($session->state() !== SessionState::Published || $set->program->registration !== SessionRegistration::Here || $this->repository->isOver($session)) {
            return false;
        }

        return $this->days->now() < $this->terms->termsOf($session)->closesAt;
    }

    /**
     * The request each class has waiting, for the classes whose requests the caller may read, as
     * {@see rosterRights()} found them: every one for a role that runs events, and their own classes for an
     * instructor (EVT-11). Read in one statement whatever their number, so a page costs the same.
     *
     * @param  list<int>  $sessionKeys  The row keys of the classes the caller is told of.
     * @return array<int, PendingChangeRequest> By the sessions' row keys; none for a session with none waiting.
     */
    private function pendingChangeRequests(array $sessionKeys): array
    {
        $pending = [];
        foreach ($this->changeRequests->pendingOf($sessionKeys) as $key => $request) {
            $pending[$key] = new PendingChangeRequest($request->publicId(), $request->type);
        }

        return $pending;
    }

    /**
     * Of the sessions a caller may ask to move or cancel, those a request would be made at once for now
     * (EVT-11): not canceled, not started, and with nobody signed up. Asked of those alone, so it is never
     * worked out for a session the caller may make no request for, and in a fixed number of statements for
     * a page however long.
     *
     * @param  list<Session>  $sessions  The sessions.
     * @param  list<int>  $askers  The row keys of those the caller may ask to move or cancel.
     * @return list<int> The row keys of those a request would be made at once for.
     */
    private function movable(array $sessions, array $askers): array
    {
        $open = [];
        foreach ($sessions as $session) {
            if (in_array($session->id, $askers, true) && $session->canceled_at === null && ! $this->repository->hasStarted($session)) {
                $open[] = $session->id;
            }
        }

        return array_values(array_diff($open, $this->signUps->signedUpAt($open)));
    }

    /**
     * The sessions whose attendance the caller may take, those whose roster they may read, those whose
     * waiting request to move or cancel them they are told of, those they may ask to move or cancel, and
     * those whose people registered they may message, and those whose links they may set (EVT-11), as the permission function answers each: every one for a caller who holds the permission
     * for every session, and otherwise those they teach that the relationship `instructor` reaches now.
     * Asking shows a button and stamps no role as used, and who teaches is found once for all the sessions
     * and every permission.
     *
     * @param  Caller  $asking  The call.
     * @param  list<Session>  $sessions  The sessions.
     * @param  bool  $takers  Whether to ask who may take attendance, who may ask for a change, who may message the people registered and who may set the links, which only a person signed in is told.
     * @return array{0: list<int>, 1: list<int>, 2: list<int>, 3: list<int>, 4: list<int>, 5: list<int>, 6: list<int>} The row keys of those whose attendance they may take, then of those whose roster they may read, then of those whose waiting request they are told of, then of those they may ask to move or cancel, then of those whose people registered they may message, then of those whose links they may set, then of those whose attendance they may submit.
     */
    private function rosterRights(Caller $asking, array $sessions, bool $takers): array
    {
        $permissions = $takers
            ? [Permission::EventsAttendanceEdit, Permission::EventsAttendanceMineEdit, Permission::EventsSessionSubmitAttendance, Permission::EventsSessionMineSubmitAttendance, Permission::EventsRosterView, Permission::EventsRosterMineView,
                Permission::EventsSessionChangeRequestView, Permission::EventsSessionChangeRequestMineView, Permission::EventsSessionChangeRequestMineCreate,
                Permission::EventsSessionMessage, Permission::EventsSessionMineMessage, Permission::EventsSessionLinkEdit, Permission::EventsSessionLinkMineEdit]
            : [Permission::EventsRosterView, Permission::EventsRosterMineView, Permission::EventsSessionChangeRequestView, Permission::EventsSessionChangeRequestMineView];
        $offered = $this->permissions->listGrantedByPermission($asking, $permissions, $sessions);
        // The sessions offered by any one of the permissions named: an every-record key or its mine twin.
        $keys = static function (Permission ...$either) use ($offered): array {
            $ids = [];
            foreach ($either as $permission) {
                foreach ($offered[$permission->value] ?? [] as $session) {
                    $ids[$session->id] = $session->id;
                }
            }
            sort($ids);

            return $ids;
        };

        return [
            $takers ? $keys(Permission::EventsAttendanceEdit, Permission::EventsAttendanceMineEdit) : [],
            $keys(Permission::EventsRosterView, Permission::EventsRosterMineView),
            $keys(Permission::EventsSessionChangeRequestView, Permission::EventsSessionChangeRequestMineView),
            $takers ? $keys(Permission::EventsSessionChangeRequestMineCreate) : [],
            $takers ? $keys(Permission::EventsSessionMessage, Permission::EventsSessionMineMessage) : [],
            $takers ? $keys(Permission::EventsSessionLinkEdit, Permission::EventsSessionLinkMineEdit) : [],
            $takers ? $keys(Permission::EventsSessionSubmitAttendance, Permission::EventsSessionMineSubmitAttendance) : [],
        ];
    }

    /**
     * What a session is to the caller, as the registrations part answered it.
     *
     * @param  RegistrationDetail  $detail  Its answer.
     * @param  bool  $mayTakeAttendance  Whether they may take its attendance now.
     * @param  bool  $maySubmitAttendance  Whether they may submit its attendance now.
     * @param  bool  $mayMoveOrCancel  Whether a request of theirs to move or cancel it would be made at once now.
     * @param  bool  $mayMessage  Whether they may send the people registered for it a message now.
     * @param  bool  $maySetLinks  Whether they may set its links now.
     * @param  ?list<SessionOther>  $others  The other people they may register; null where the answer does not name them.
     */
    private static function getYoursResource(RegistrationDetail $detail, bool $mayTakeAttendance, bool $maySubmitAttendance, bool $mayMoveOrCancel, bool $mayMessage, bool $maySetLinks, ?array $others = null): SessionYours
    {
        return new SessionYours(
            $detail->registration,
            $detail->mayRegister,
            $detail->whyNot === null ? null : new SessionMissing($detail->whyNot->code, $detail->whyNot->message),
            array_map(SessionToSign::of(...), $detail->toSign),
            $detail->paymentUnderWay,
            $detail->waitlistEntry,
            $mayTakeAttendance,
            $maySubmitAttendance,
            $mayMoveOrCancel,
            $mayMessage,
            $maySetLinks,
            $others,
        );
    }

    /**
     * Whether the caller may send the people registered for a session a message now, or set its links (EVT-11):
     * the permission function offers it for the session, and the session is not canceled, which the act refuses.
     *
     * @param  Session  $session  The session.
     * @param  list<int>  $messagers  The row keys of the sessions the permission function offers it for, as {@see rosterRights()} answers them.
     */
    private static function mayMessage(Session $session, array $messagers): bool
    {
        return $session->canceled_at === null && in_array($session->id, $messagers, true);
    }

    /**
     * Whether a session is one of a repeating run, read from its own row: a repeat names its run's first
     * session, and that first session keeps the run's recurrence, one that has made no other session yet included.
     *
     * @param  Session  $session  The session.
     */
    private static function inRun(Session $session): bool
    {
        return $session->first_of_run_session_id !== null || $session->recurrence !== null;
    }

    /**
     * What a session asks of a person who comes, in the server's words (decision 19 of the plan): each age
     * line as a short mark ({@see AgeWords}), and the agreements it asks to be signed as one sentence that
     * names them, left out where it asks none.
     *
     * @param  SessionRuleSet  $set  What it is and who can come.
     * @param  list<SessionToSign>  $agreements  What it asks to be signed, in order.
     * @return list<SessionAsk>
     */
    private function asks(SessionRuleSet $set, array $agreements): array
    {
        $asks = [];
        if ($set->whoCanCome->audience === ProgramAudience::Members) {
            $asks[] = new SessionAsk(SessionAskType::MembersOnly, 'It is for members only.');
        }
        foreach (AgeWords::of($this->ageLines->forEveryBand($set->whoCanCome->ageLines)) as $words) {
            $asks[] = new SessionAsk(SessionAskType::Age, $words);
        }
        $signing = self::agreementsAsk($agreements);
        if ($signing !== null) {
            $asks[] = $signing;
        }

        return $asks;
    }

    /**
     * What a session asks to be signed, as one sentence that names each, in order; null where it asks none. The
     * practice session says it the same way (docs/design.md EVT-48).
     *
     * @param  list<SessionToSign>  $agreements  What it asks to be signed, in order.
     */
    public static function agreementsAsk(array $agreements): ?SessionAsk
    {
        if ($agreements === []) {
            return null;
        }
        $titles = array_map(static fn (SessionToSign $one): string => $one->title, $agreements);
        $last = array_pop($titles);
        $named = $titles === [] ? $last : implode(', ', $titles).' and '.$last;

        return new SessionAsk(SessionAskType::Agreements, "It asks you to sign {$named}. Each is signed once and kept on your profile.");
    }

    /**
     * The day each run of some sessions ends: the day its last session that is not canceled starts, by the row key of the run's first session, for a run that has a repeat.
     *
     * @param  list<Session>  $sessions  The sessions.
     * @return array<int, string> By the row key of each run's first session, `Y-m-d`.
     */
    private function runEnds(array $sessions): array
    {
        $firsts = array_values(array_unique(array_map(static fn (Session $session): int => $session->first_of_run_session_id ?? $session->id, $sessions)));
        if ($firsts === []) {
            return [];
        }
        $rows = $this->connections->connection()->table('sessions')
            ->whereNull('sessions.canceled_at')
            ->whereIn('sessions.first_of_run_session_id', $firsts)
            ->groupBy('sessions.first_of_run_session_id')
            ->select(['sessions.first_of_run_session_id as first', $this->connections->connection()->raw('max(sessions.starts_at) as last_start')])
            ->get();
        $lastOfRepeats = [];
        foreach ($rows as $row) {
            /** @var object{first: int, last_start: string} $row */
            $lastOfRepeats[(int) $row->first] = $row->last_start;
        }
        if ($lastOfRepeats === []) {
            return [];
        }
        $ownLast = $this->connections->connection()->table('sessions')
            ->whereNull('sessions.canceled_at')
            ->whereIn('sessions.id', array_keys($lastOfRepeats))
            ->select(['sessions.id as first', 'sessions.starts_at as last_start'])
            ->get();
        foreach ($ownLast as $row) {
            /** @var object{first: int, last_start: string} $row */
            $key = (int) $row->first;
            if (new \DateTimeImmutable($row->last_start) > new \DateTimeImmutable($lastOfRepeats[$key])) {
                $lastOfRepeats[$key] = $row->last_start;
            }
        }

        return array_map(fn (string $start): string => $this->days->dayOf(new \DateTimeImmutable($start)), $lastOfRepeats);
    }
}
