<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\Authorizer;
use App\Contracts\Certifications\ClassCertifications;
use App\Contracts\People\PersonPhotoFiles;
use App\Contracts\Permissions\RecordAuthorization;
use App\Contracts\Programs\ProgramStudents;
use App\Contracts\Sessions\AreaRepository;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Sessions\RegistrationState;
use App\Enums\Sessions\SessionPlaceType;
use App\Http\Resources\Calendar\SessionToSign;
use App\Http\Resources\Memberships\Money;
use App\Http\Resources\Payments\PaymentsCharge;
use App\Http\Resources\Reference;
use App\Http\Resources\Registrations\CanceledRegistration;
use App\Http\Resources\Registrations\CheckIn as CheckInResource;
use App\Http\Resources\Registrations\CheckInToSign;
use App\Http\Resources\Registrations\NoShowExcuse;
use App\Http\Resources\Registrations\NotCompletedBefore;
use App\Http\Resources\Registrations\PricingLevelChangeOption;
use App\Http\Resources\Registrations\Registrant;
use App\Http\Resources\Registrations\RegistrantMoney;
use App\Http\Resources\Registrations\Registration as RegistrationResource;
use App\Http\Resources\Registrations\RegistrationCancellation;
use App\Http\Resources\Registrations\RegistrationsMade as RegistrationsMadeResource;
use App\Models\Certifications\Certification;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\Ledger\Credit;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\RefundCredit;
use App\Models\People\Person;
use App\Models\Registrations\CheckIn;
use App\Models\Registrations\Registration;
use App\Models\Registrations\SessionPurchase;
use App\Models\Registrations\WalkInCode;
use App\Models\Sessions\Session;
use App\Services\Documents\AttachedDocumentResources;
use App\Services\Items\ListedItems;
use App\Services\Memberships\MembershipDays;
use App\Services\Payments\PaymentsReader;
use App\Services\Programs\ProgramLinks;
use App\Services\SessionReviews\RegistrationSessionReviews;
use App\Services\Sessions\PricingLevels;
use App\Services\Sessions\SessionLinks;
use App\Services\Sessions\SessionRepository;
use App\Services\Sessions\SessionRules;
use App\Support\Api\Caller;
use App\Support\Certifications\ClassCertification;
use App\Support\Files\PictureUrls;
use App\Support\Memberships\Money as MoneyValue;
use App\Support\People\GivenPhoto;
use App\Support\PublicId;
use App\Support\Refusal;
use App\Support\Registrations\MaterialsFeeKept;
use App\Support\Registrations\RegistrationCanceled;
use App\Support\Registrations\RegistrationsMade;
use App\Support\Sessions\SessionRuleSet;
use Carbon\CarbonImmutable;

/**
 * The answers of the registrations part (EVT-3, EVT-7, EVT-33, POR-8, ADM-1): a registration with its
 * session and people, when its session pass was last issued, and whether it may be canceled now, by the rule
 * the cancel keeps, what a call to register made with its charge, a cancel with what it gives back, and who
 * is registered for a session with what is left for them to sign.
 */
final readonly class RegistrationResources
{
    /**
     * @param  RegistrationChecks  $checks  What a session asks to be signed.
     * @param  PaymentsReader  $payments  The charge a call ordered.
     * @param  SessionRules  $rules  Each session's title, a class's its program's name.
     * @param  PricingLevels  $levels  The pricing level each registration names.
     * @param  SessionRepository  $sessions  Whether each session is over.
     * @param  RegistrationTermsReader  $terms  The terms that hold for each registration, which say until when a
     *                                          person cancels it.
     * @param  MembershipDays  $days  Now.
     * @param  SessionPasses  $passes  When each registration's working session pass was issued.
     * @param  PersonPhotoFiles  $photos  Which people registered have a photo the roster shows.
     * @param  AttendanceReader  $attendance  Whether each attended, and its no-show marks.
     * @param  Completions  $completions  What each earned.
     * @param  ClassCertifications  $certifications  The names of what was earned.
     * @param  OnItsWayResources  $onItsWay  What each registration rests on, and which are linked to it, as the API
     *                                       gives them.
     * @param  WalkInCodeColumns  $walkInColumns  Whether the columns that name a walk-in code are there.
     * @param  RegistrationNoShows  $noShows  Where each no-show stands on the ladder and for an appeal.
     * @param  EmailHints  $hints  Where a link to sign what the session asks would go, in part.
     * @param  RefundsNotMade  $refundsNotMade  What is owed back of each registration canceled with its session.
     * @param  ProgramStudents  $programStudents  Who has completed a class's program.
     * @param  Authorizer  $permissions  Whether the caller may view the holdings of what the program grants.
     * @param  RosterAuthorization  $rosterAuthorization  Whose private photo the roster gives the caller.
     * @param  RegistrationReader  $reader  The lines of each registration canceled, for what is held of them as credit.
     * @param  AttachedDocumentResources  $documents  The documents each class's program carries.
     * @param  SessionLinks  $links  The links each session lists of its own, and who is given them.
     * @param  ProgramLinks  $programLinks  The links each session's program lists of its own.
     * @param  RecordAuthorization  $authorization  Whether the caller reads a registration only as the person who
     *                                              registered it, or as an instructor of its class.
     * @param  PricingLevelChangeRules  $changes  Whether each registration's pricing level may be changed now, and
     *                                            what a change costs.
     * @param  ListedItems  $items  The Store items each session lists.
     * @param  RegistrationMessages  $messages  Whether each one's person's side may write to its session's instructors
     *                                          now, and how many messages each has.
     * @param  PictureUrls  $addresses  The address of each roster photo.
     * @param  RegistrationSessionReviews  $reviews  The session review each registration was asked for.
     * @param  AreaRepository  $areas  The names of the areas each session is held in.
     */
    public function __construct(
        private RegistrationChecks $checks,
        private PaymentsReader $payments,
        private SessionRules $rules,
        private PricingLevels $levels,
        private SessionRepository $sessions,
        private RegistrationTermsReader $terms,
        private MembershipDays $days,
        private SessionPasses $passes,
        private PersonPhotoFiles $photos,
        private AttendanceReader $attendance,
        private Completions $completions,
        private ClassCertifications $certifications,
        private OnItsWayResources $onItsWay,
        private WalkInCodeColumns $walkInColumns,
        private RegistrationNoShows $noShows,
        private EmailHints $hints,
        private RefundsNotMade $refundsNotMade,
        private ProgramStudents $programStudents,
        private Authorizer $permissions,
        private RosterAuthorization $rosterAuthorization,
        private RegistrationReader $reader,
        private AttachedDocumentResources $documents,
        private SessionLinks $links,
        private ProgramLinks $programLinks,
        private RecordAuthorization $authorization,
        private PricingLevelChangeRules $changes,
        private ListedItems $items,
        private RegistrationMessages $messages,
        private PictureUrls $addresses,
        private RegistrationSessionReviews $reviews,
        private AreaRepository $areas,
    ) {}

    /**
     * A registration as its read gives it to the caller (EVT-3, SEC-32, CERT-5): the link that
     * manages one registration, or appeals its no-show, is given who registered it as none, as the link is
     * given it; a caller who reaches it only as the person who registered it is given that registration alone,
     * and none of the person's own later registrations that rest on it.
     *
     * @param  Registration  $registration  The registration.
     * @param  Caller  $caller  Who reads it.
     */
    public function read(Registration $registration, Caller $caller): RegistrationResource
    {
        $byLink = in_array(TokenScope::ManageRegistrationLink, $caller->scopes, true) || in_array(TokenScope::NoShowAppealLink, $caller->scopes, true);
        $registrarAlone = ! $byLink
            && $this->authorization->listGrantingRelationships($caller, [Permission::EventsRegistrationView, Permission::EventsRegistrationMineView], $registration) === [Relationship::Registrar]
            && $this->authorization->checkRecordUnstamped($caller, Permission::EventsRegistrationView, $registration) !== true;

        $answer = $this->registrations([$registration], $byLink, linkedGiven: ! $registrarAlone, changer: $byLink ? null : $caller, teachingAsked: true)[0];

        return $answer->mayChangePricingLevel ? $answer->withPricingLevelChanges($this->changeOptions($registration)) : $answer;
    }

    /**
     * Each other level a registration may change to, with what a change costs or gives back now, in its
     * session's order (EVT-44).
     *
     * @param  Registration  $registration  The registration.
     * @return list<PricingLevelChangeOption>
     */
    private function changeOptions(Registration $registration): array
    {
        $session = Session::query()->whereKey($registration->session_id)->firstOrFail();
        $soldOut = $this->changes->soldOutOf($session);
        $payer = $this->changes->payerOf($registration, $this->reader->linesOf($registration));
        $options = [];
        foreach ($this->changes->quotesOf($registration) as $levelId => $quote) {
            $id = PublicId::fromText($levelId);
            if (! $id instanceof PublicId || $quote instanceof Refusal) {
                continue;
            }
            $due = $quote->cost->isZero() ? null : $this->changes->amountDueOf($payer, $quote->cost);
            $options[] = new PricingLevelChangeOption($id, $quote->cost->isZero() ? null : Money::of($quote->cost), $quote->givenBack->isZero() ? null : Money::of($quote->givenBack), in_array($levelId, $soldOut, true), $due === null ? null : Money::of($due));
        }

        return $options;
    }

    /**
     * Whether a caller changes any registration's pricing level as an admin: a key, or a caller who holds the
     * permission for every registration.
     *
     * @param  Caller  $caller  Who is calling.
     */
    private function changesAsAdmin(Caller $caller): bool
    {
        return ($caller->integrationKeyId !== null && $caller->personId === null)
            || $this->permissions->checkAllRecords($caller, Permission::EventsRegistrationChangePricingLevel) === true;
    }

    /**
     * Whether a caller changes a registration's pricing level as an admin or an instructor of its class, and
     * not as its person (EVT-44): a key, a caller who holds the permission for every registration, or an
     * instructor of the class.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Registration  $registration  The registration.
     */
    public function changesAsStaff(Caller $caller, Registration $registration): bool
    {
        return $this->changesAsAdmin($caller)
            || in_array(Relationship::Instructor, $this->authorization->listGrantingRelationships($caller, [Permission::EventsRegistrationChangePricingLevel, Permission::EventsRegistrationMineChangePricingLevel], $registration), true);
    }

    /**
     * Registrations each as its read gives it to the caller ({@see self::read()}), built together in a fixed
     * number of statements however many they are, as a session's `yours` carries the caller's own.
     *
     * @param  list<Registration>  $registrations  The registrations.
     * @param  Caller  $caller  Who reads them.
     * @return list<RegistrationResource> In the order given.
     */
    public function reads(array $registrations, Caller $caller): array
    {
        $byLink = in_array(TokenScope::ManageRegistrationLink, $caller->scopes, true) || in_array(TokenScope::NoShowAppealLink, $caller->scopes, true);

        return $this->registrations($registrations, $byLink, changer: $byLink ? null : $caller);
    }

    /**
     * The answers for registrations, in the order given.
     *
     * @param  list<Registration>  $registrations  The registrations.
     * @param  bool  $byLink  Whether the caller holds the token of the link that manages one: it is given
     *                        who registered it as none, and who is registered as none while the address
     *                        its confirmation went to is not proven.
     * @param  ?Caller  $presentedTo  The caller presented the documents of each class's program they may read, and
     *                                the links of each event they are given, as the list of a person's
     *                                registrations presents them; null for none.
     * @param  bool  $linkedGiven  Whether each is given the registrations of its person linked to it;
     *                             false for a caller who reaches it only as the person who registered it.
     * @param  ?Caller  $changer  The caller whether each may be changed to another pricing level is answered
     *                            for, as an admin or an instructor where they are one; null to answer it as
     *                            its person would be answered.
     * @param  bool  $teachingAsked  Whether the changer is asked whether they teach each one's class, as the
     *                               read of one registration asks; otherwise they are answered as an admin
     *                               where they are one, and as the person otherwise.
     * @return list<RegistrationResource>
     */
    public function registrations(array $registrations, bool $byLink = false, ?Caller $presentedTo = null, bool $linkedGiven = true, ?Caller $changer = null, bool $teachingAsked = false): array
    {
        if ($registrations === []) {
            return [];
        }
        $sessions = Session::query()->whereKey(array_values(array_unique(array_map(static fn (Registration $registration): int => $registration->session_id, $registrations))))->get()->keyBy('id');
        $people = $this->people($registrations);
        $sets = $this->rules->of(array_values($sessions->all()));
        $titles = array_map(static fn (SessionRuleSet $set): string => $set->title, $sets);
        $terms = $this->terms->of($registrations, $sessions->all());
        $now = $this->days->now();
        $invoiceKeys = array_values(array_filter(array_map(static fn (Registration $registration): ?int => $registration->invoice_id, $registrations)));
        $invoices = $invoiceKeys === [] ? [] : Invoice::query()->whereKey($invoiceKeys)->pluck('public_id', 'id')->all();
        $passes = $this->passes->issuedAtOf(array_map(static fn (Registration $registration): int => $registration->id, $registrations));
        $attended = $this->attendance->of($registrations);
        $onItsWay = $this->onItsWay->ofEach($registrations);
        $noShows = $this->noShows->of($registrations, $attended, $people);
        $keys = self::keysOf($registrations);
        $owed = $this->refundsNotMade->owedOfEach($registrations);
        $programKeys = array_values(array_unique(array_map(static fn (Session $session): int => $session->program_id, array_values($sessions->all()))));
        $documents = $presentedTo === null || $programKeys === [] ? [] : $this->documents->ofPrograms($programKeys, $presentedTo);
        // Each class's program, named where its documents are given, from what was read of it already (CNT-7).
        $programs = $presentedTo === null ? [] : self::programsOf($sets);
        // The areas each class is held in, given where its documents are, read for the page at once (POR-15).
        $areas = $presentedTo === null ? [] : $this->areasHeld(array_values($sessions->all()));
        // The links each session lists of its own, by the one rule of who is given them (EVT-11), read for the page at
        // once.
        $linked = $presentedTo === null ? [] : $this->links->givenTo($presentedTo, array_values($sessions->all()));
        $links = $this->links->of($linked);
        // Its program's links are given by the same rule, read through the program for the page at once.
        $programLinks = $linked === [] ? [] : $this->programLinks->of(array_values(array_unique(array_map(static fn (Session $session): int => $session->program_id, array_filter(array_values($sessions->all()), static fn (Session $session): bool => in_array($session->id, $linked, true))))));
        // The Store items each event lists, a class's its program's, given where the documents are (EVT-45).
        $items = $presentedTo === null ? [] : $this->items->idsOfEach(array_values($sessions->all()));
        $toSign = $presentedTo === null ? [] : $this->toSignOf($registrations, $sessions->all(), $people, $presentedTo);
        $levels = $this->levels->byKeys(array_map(static fn (Registration $registration): int => $registration->pricing_level_id, $registrations));
        $starts = [];
        foreach ($registrations as $registration) {
            $starts[$registration->id] = $terms[$registration->id]->startsAt;
        }
        // The read of one registration asks whether its caller teaches its class; any other answer asks once
        // whether the caller is an admin of every registration, so a page costs the same however many it holds.
        $asAdmin = $changer !== null && ! $teachingAsked && $this->changesAsAdmin($changer);
        $changing = $this->changes->rulesOf($registrations, $sessions->all(), $sets, $starts, fn (Registration $registration): bool => $changer !== null && ($teachingAsked ? $this->changesAsStaff($changer, $registration) : $asAdmin));
        // Whether each one's person's side may write to its session's instructors now (EVT-46).
        $windows = $this->messages->windowsOf($registrations, $sessions->all());
        $messageCounts = $this->messages->countsOf(array_map(static fn (Registration $registration): int => $registration->id, $registrations));
        $reviews = $this->reviews->of(array_map(static fn (Registration $registration): int => $registration->id, $registrations));

        return array_map(static function (Registration $registration) use ($sessions, $people, $invoices, $titles, $byLink, $terms, $now, $passes, $attended, $onItsWay, $noShows, $keys, $owed, $documents, $presentedTo, $toSign, $linked, $links, $programLinks, $programs, $linkedGiven, $levels, $changing, $items, $sets, $windows, $messageCounts, $reviews, $areas): RegistrationResource {
            $session = $sessions->get($registration->session_id);
            $person = $people[$registration->person_id] ?? null;
            if (! $session instanceof Session || $person === null) {
                throw new \LogicException('A registration names an event and a person on file.');
            }
            $registrar = $byLink || $registration->registered_by_person_id === null ? null : ($people[$registration->registered_by_person_id] ?? null);
            $keyId = $byLink || $registration->registered_by_integration_key_id === null ? null : ($keys[$registration->registered_by_integration_key_id] ?? null);
            $invoiceId = $registration->invoice_id === null ? null : PublicId::fromText((string) ($invoices[$registration->invoice_id] ?? ''));
            $invoiceId = $invoiceId instanceof PublicId ? $invoiceId : null;

            return new RegistrationResource(
                $registration->publicId(),
                Reference::byId($session->publicId(), $titles[$session->id]),
                $terms[$registration->id]->startsAt,
                $byLink && $registration->address_confirmed_at === null ? null : Reference::of($person),
                $registrar === null ? null : Reference::of($registrar),
                $keyId,
                $registration->state(),
                $registration->price_for,
                Money::of($registration->price()),
                $invoiceId,
                $registration->without_charge,
                $registration->reason,
                $registration->created_at,
                $registration->confirmed_at,
                $registration->canceled_at,
                $registration->cancel_reason,
                $registration->canceled_at === null && $terms[$registration->id]->personMayCancelAt($now),
                $terms[$registration->id]->startsAt,
                $registration->canceled_at === null ? $terms[$registration->id]->fullRefundUntil : null,
                $registration->guest_count,
                $passes[$registration->id] ?? null,
                $attended[$registration->id]->checkedInAt,
                $attended[$registration->id]->attendance,
                $attended[$registration->id]->submitted ? $registration->completed_at : null,
                $attended[$registration->id]->submitted ? $registration->not_completed_at : null,
                $registration->completion_note,
                $onItsWay[$registration->id]['restsOn'],
                $linkedGiven ? $onItsWay[$registration->id]['linked'] : [],
                $noShows[$registration->id] ?? null,
                NoShowExcuse::of($registration, $people, $keys),
                ($owed[$registration->id] ?? null) === null ? null : Money::of($owed[$registration->id]),
                $person->publicId(),
                $registration,
                $presentedTo === null ? null : $programs[$session->id] ?? null,
                $presentedTo === null ? null : $documents[$session->program_id] ?? [],
                isset($toSign[$registration->id]) ? array_map(SessionToSign::of(...), $toSign[$registration->id]) : null,
                in_array($session->id, $linked, true) ? $links[$session->id] ?? [] : null,
                programLinks: in_array($session->id, $linked, true) ? $programLinks[$session->program_id] ?? [] : null,
                pricingLevel: Reference::of($levels[$registration->pricing_level_id] ?? throw new \LogicException('A registration names a pricing level on record.')),
                mayChangePricingLevel: $changing[$registration->id]->may(),
                pricingLevelChangeUntil: $changing[$registration->id]->until,
                itemIds: $presentedTo === null ? null : $items[$session->id] ?? [],
                materialsFeeKeptFrom: $registration->without_charge || ($levels[$registration->pricing_level_id]->materialsFee->amount ?? 0) <= 0 ? null : MaterialsFeeKept::from($sets[$session->id] ?? throw new \LogicException('An event has its rules.'), $terms[$registration->id]),
                mayMessage: $windows[$registration->id]->open,
                mayMessageUntil: $windows[$registration->id]->until,
                messageCount: $messageCounts[$registration->id]['count'] ?? 0,
                sessionReview: $reviews[$registration->id] ?? null,
                areas: $presentedTo === null ? null : $areas[$session->id] ?? [],
            );
        }, $registrations);
    }

    /**
     * The areas each of some sessions held at an area is held in, each once, by its id and name, in the order the
     * session names them, in two statements however many sessions there are.
     *
     * @param  list<Session>  $sessions  The sessions.
     * @return array<int, list<Reference>> By the sessions' row keys; a session held at no area, or elsewhere, is left
     *                                     out.
     */
    private function areasHeld(array $sessions): array
    {
        $booked = $this->sessions->areasOf(array_values(array_filter($sessions, static fn (Session $session): bool => $session->place_type === SessionPlaceType::Area)));
        $keys = [];
        foreach ($booked as $rows) {
            foreach ($rows as $row) {
                $keys[$row->areaKey] = $row->areaKey;
            }
        }
        $details = $this->areas->getByKeys(array_values($keys));
        $held = [];
        foreach ($booked as $sessionKey => $rows) {
            $named = [];
            foreach ($rows as $row) {
                $area = $details[$row->areaKey] ?? null;
                $id = $area === null ? null : PublicId::fromText($area->id);
                if ($area !== null && $id instanceof PublicId && ! isset($named[$area->key])) {
                    $named[$area->key] = Reference::byId($id, $area->name);
                }
            }
            $held[$sessionKey] = array_values($named);
        }

        return $held;
    }

    /**
     * The program each class teaches, by its id and name, from the facts already read of it: no statement
     * more, whatever the number of registrations.
     *
     * @param  array<int, SessionRuleSet>  $sets  What each session is, by its row key.
     * @return array<int, Reference> By the row keys of the sessions, each its program.
     */
    private static function programsOf(array $sets): array
    {
        $programs = [];
        foreach ($sets as $key => $set) {
            $id = PublicId::fromText($set->program->id);
            if ($id instanceof PublicId) {
                $programs[$key] = Reference::byId($id, $set->program->name);
            }
        }

        return $programs;
    }

    /**
     * What each registration's person has still to sign for its session, as the one decider gives it
     * ({@see RegistrationChecks::toSignOfEach()}), told only to a caller who may read that person's
     * agreements, as the read of a person's agreements decides it (`members.agreementSignature.view`: the
     * person, their guardian, and a role that holds it): what a person has and has not signed is theirs.
     * Empty for a registration canceled or whose session has ended. Each person is asked once, the permission
     * and what is left alike, so a person's list costs the same whatever the number of their registrations.
     *
     * @param  list<Registration>  $registrations  The registrations.
     * @param  array<int, Session>  $sessions  Their sessions, by their row keys.
     * @param  array<int, Person>  $people  The people they name, by their row keys.
     * @param  Caller  $caller  Who reads them.
     * @return array<int, list<array{documentId: string, versionNumber: int, title: string}>> By the registrations' row
     *                                                                                        keys; none for one whose person's agreements the caller may not read.
     */
    private function toSignOf(array $registrations, array $sessions, array $people, Caller $caller): array
    {
        $byPerson = [];
        foreach ($registrations as $registration) {
            $byPerson[$registration->person_id][] = $registration;
        }
        $mayRead = $this->permissions->checkOperation($caller, Permission::MembersAgreementSignatureView, Permission::MembersAgreementSignatureMineView) === true;
        $toSign = [];
        foreach ($byPerson as $personKey => $theirs) {
            $person = $people[$personKey] ?? throw new \LogicException('A registration names a person on file.');
            if (! $mayRead || $this->permissions->checkRecord($caller, [Permission::MembersAgreementSignatureView, Permission::MembersAgreementSignatureMineView], $person) !== true) {
                continue;
            }
            $coming = array_values(array_filter($theirs, fn (Registration $registration): bool => $registration->canceled_at === null && ! $this->sessions->isOver($sessions[$registration->session_id] ?? throw new \LogicException('A registration names an event on file.'))));
            $sessionsOf = array_values(array_intersect_key($sessions, array_flip(array_map(static fn (Registration $registration): int => $registration->session_id, $coming))));
            $left = $sessionsOf === [] ? [] : $this->checks->toSignOfEach($sessionsOf, $person);
            foreach ($theirs as $registration) {
                $toSign[$registration->id] = in_array($registration, $coming, true) ? $left[$registration->session_id] ?? [] : [];
            }
        }

        return $toSign;
    }

    /**
     * The answer for what a call to register made.
     *
     * @param  RegistrationsMade  $made  What it made.
     */
    public function made(RegistrationsMade $made): RegistrationsMadeResource
    {
        return new RegistrationsMadeResource(
            $this->registrations($made->registrations),
            $made->charge === null ? null : PaymentsCharge::of($this->payments->chargeView($made->charge)),
        );
    }

    /**
     * The answer for a cancel. What is held as credit of each registration is worked out from the ledger when
     * asked: every credit given back of its lines, as a person's own cancel gives back what cannot go back to
     * the method that paid (EVT-7), less what refunds took back of it since, so the first answer, a repeat and
     * a read of the cancel agree, and money that went back after all is never shown as held too.
     *
     * @param  RegistrationCanceled  $canceled  The cancel.
     * @param  bool  $byLink  Whether the caller holds the token of the link that manages it, as {@see registrations()}
     *                        takes it.
     */
    public function canceled(RegistrationCanceled $canceled, bool $byLink = false): RegistrationCancellation
    {
        $refund = $canceled->refund;
        $every = [$canceled, ...$canceled->withIt];
        $resources = $this->registrations(array_map(static fn (RegistrationCanceled $each): Registration => $each->registration, $every), $byLink);
        $held = $this->heldAsCredit(array_map(static fn (RegistrationCanceled $each): Registration => $each->registration, $every));
        $heldOf = static fn (Registration $registration): ?Money => ($held[$registration->id]['amount'] ?? 0) > 0 ? Money::of(new MoneyValue($held[$registration->id]['amount'], $registration->price_currency)) : null;
        $heldPayers = static fn (Registration $registration): array => $held[$registration->id]['payers'] ?? [];
        $payerKeys = array_values(array_unique([
            ...array_filter(array_map(static fn (RegistrationCanceled $each): ?int => $each->refund?->person_id, $every), static fn (?int $key): bool => $key !== null),
            ...array_merge([], ...array_map(static fn (RegistrationCanceled $each): array => $heldPayers($each->registration), $every)),
        ]));
        /** @var array<int, Person> $payers */
        $payers = $payerKeys === [] ? [] : Person::query()->whereKey($payerKeys)->get()->keyBy('id')->all();
        $payerOf = static fn (?int $key): ?PublicId => $key === null ? null : ($payers[$key] ?? null)?->publicId();

        return new RegistrationCancellation(
            $resources[0],
            $refund === null ? null : Money::of(new MoneyValue($refund->amount, $refund->currency)),
            $refund?->publicId(),
            array_map(static function (RegistrationCanceled $each, RegistrationResource $answer) use ($payerOf, $heldOf, $heldPayers): CanceledRegistration {
                $payers = array_values(array_unique([...($each->refund === null ? [] : [$each->refund->person_id]), ...$heldPayers($each->registration)]));

                return new CanceledRegistration(
                    $each->registration->publicId(),
                    $answer->session->name,
                    $each->refund === null ? null : Money::of(new MoneyValue($each->refund->amount, $each->refund->currency)),
                    $each->refund?->publicId(),
                    $heldOf($each->registration),
                    $answer->personId(),
                    count($payers) === 1 ? $payerOf($payers[0]) : null,
                );
            }, $every, $resources),
            $heldOf($canceled->registration),
            // Billed to one payer only where every refund and every credit of the cancel goes to that one.
            count($payerKeys) === 1 ? $payerOf($payerKeys[0]) : null,
        );
    }

    /**
     * What the ledger holds as credit given back of each registration's lines, with whose credit it is: every
     * credit that names one of its lines as given back of it. Read in two statements however many there are.
     *
     * @param  list<Registration>  $registrations  The registrations.
     * @return array<int, array{amount: int, payers: list<int>}> By the registration's row key; one with no credit is
     *                                                           left out.
     */
    private function heldAsCredit(array $registrations): array
    {
        $byLine = [];
        foreach ($registrations as $registration) {
            foreach ($this->reader->linesOf($registration) as $line) {
                $byLine[$line->id] = $registration->id;
            }
        }
        if ($byLine === []) {
            return [];
        }
        $held = [];
        $credits = Credit::query()->whereIn('given_back_of_line_id', array_keys($byLine))->orderBy('id')->get();
        $takenBack = RefundCredit::query()->whereIn('credit_id', $credits->pluck('id')->all())->selectRaw('credit_id, sum(amount) as amount')->groupBy('credit_id')->pluck('amount', 'credit_id')->all();
        foreach ($credits as $credit) {
            $left = $credit->amount - (int) ($takenBack[$credit->id] ?? 0);
            if ($left <= 0) {
                continue;
            }
            $key = $byLine[(int) $credit->given_back_of_line_id];
            $held[$key]['amount'] = ($held[$key]['amount'] ?? 0) + $left;
            $held[$key]['payers'] = array_values(array_unique([...($held[$key]['payers'] ?? []), $credit->payer_person_id]));
        }

        return $held;
    }

    /**
     * The roster of an event, in the order given: who is registered, with what is left for them to sign of
     * what it asks, the address of the roster's photo of them where it is given (only for a registration
     * confirmed, of a person with a photo they gave or a private photo the caller is given,
     * {@see RosterAuthorization::privatePhotosGiven()}), whether they attended and their check-in, as the
     * class's check-ins list it, read in one statement more, when the session pass that works was last issued
     * (EVT-33), their no-show marks, and their mark of completion; and, to an admin who reads it whole, what
     * each registration rests on and which registrations are linked to it (CERT-5), and who let its person in
     * with a walk-in code (EVT-40); and where the
     * link to sign what is left would go, in part, to a caller who reads the roster (AGR-6); and, to a caller
     * who may see a person's money, what of a canceled registration is not refunded yet and the payment it
     * is owed on (EVT-8); and, to a caller who may view the holdings of every certification the class's
     * program grants, a holding limited to the program counting, whether each person has completed the
     * program, holding all of them counting now (EVT-1), read for all of them at once.
     *
     * @param  Session  $session  The session.
     * @param  list<Registration>  $registrations  Its registrations.
     * @param  bool  $whole  Whether the caller reads the roster whole, as an admin; false for an instructor,
     *                       who is not given when each was made.
     * @param  ?Caller  $caller  Who is calling, who is given whether each completed the program where they may be;
     *                           null for nobody, who is given none.
     * @return list<Registrant>
     */
    public function registrants(Session $session, array $registrations, bool $whole = true, ?Caller $caller = null): array
    {
        $people = $this->people($registrations);
        $toSign = $this->checks->toSignOfPeople($session, array_values(array_intersect_key($people, array_flip(array_map(static fn (Registration $registration): int => $registration->person_id, $registrations)))));
        $notCurrent = array_keys($toSign);
        $confirmed = array_values(array_filter($registrations, static fn (Registration $registration): bool => $registration->state() === RegistrationState::Confirmed));
        $confirmedPeople = array_values(array_unique(array_map(static fn (Registration $registration): int => $registration->person_id, $confirmed)));
        $privateKeptAt = $this->photos->getPrivatePhotosUpdatedAt($confirmedPeople);
        $privatePhotos = $caller === null ? [] : $this->rosterAuthorization->privatePhotosGiven($caller, $session, array_values(array_intersect_key($people, $privateKeptAt)));
        // When the picture the roster gives was kept: the private photo where it is given, else the one the person
        // gave.
        $withPhoto = array_intersect_key($privateKeptAt, $privatePhotos) + array_map(static fn (GivenPhoto $photo): \DateTimeImmutable => $photo->keptAt, $this->photos->getGivenPhotos($confirmedPeople));

        $attended = $this->attendance->of($registrations);
        $earned = $this->completions->earnedOf(array_map(static fn (Registration $registration): int => $registration->id, $registrations));
        $names = $this->certifications->getByKeys(array_values(array_unique(array_merge([], ...array_values($earned)))));
        $onItsWay = $whole ? $this->onItsWay->ofEach($registrations) : [];
        $walkInBy = $whole && $this->walkInColumns->areThere() ? self::walkInBy($registrations) : [];
        $registered = array_values(array_filter(array_map(static fn (Registration $registration): ?Person => $people[$registration->person_id] ?? null, $registrations)));
        $hints = $this->hints->hintsOf(array_values(array_filter($registered, static fn (Person $person): bool => in_array($person->id, $notCurrent, true))));
        $guardianOnRecord = $this->hints->guardianOnRecord(array_values(array_filter($registered, static fn (Person $person): bool => in_array($person->id, $notCurrent, true))));
        $owed = $this->refundsNotMade->owedWithPaymentOfEach($registrations);
        $passes = $this->passes->issuedAtOf(array_map(static fn (Registration $registration): int => $registration->id, $registrations));
        $completed = $this->completedOf($session, array_values(array_unique(array_map(static fn (Registration $registration): int => $registration->person_id, $registrations))), $caller);
        $levels = $this->levels->byKeys(array_map(static fn (Registration $registration): int => $registration->pricing_level_id, $registrations));
        $before = $this->notCompletedBefore($session, array_values(array_unique(array_map(static fn (Registration $registration): int => $registration->person_id, $registrations))));
        // What is unread is the reader's own: a person's, and nothing to a key alone (EVT-46).
        $reader = $caller?->personId === null ? null : Person::query()->where('public_id', $caller->personId->value)->value('id');
        $messages = $this->messages->countsOf(array_map(static fn (Registration $registration): int => $registration->id, $registrations), is_int($reader) ? $reader : null);
        // Each person's check-in, in one statement for the page, the newest where one were ever made twice.
        $checkIns = [];
        foreach ($registrations === [] ? [] : CheckIn::query()->whereIn('registration_id', array_map(static fn (Registration $registration): int => $registration->id, $registrations))->orderBy('id')->get()->all() as $checkIn) {
            $checkIns[$checkIn->registration_id] = $checkIn;
        }

        return array_map(function (Registration $registration) use ($session, $people, $toSign, $withPhoto, $attended, $earned, $names, $whole, $onItsWay, $walkInBy, $hints, $guardianOnRecord, $owed, $completed, $passes, $levels, $before, $messages, $checkIns): Registrant {
            $person = $people[$registration->person_id] ?? throw new \LogicException('A registration names a person on file.');
            $standing = $attended[$registration->id];
            $checkIn = $checkIns[$registration->id] ?? null;

            return new Registrant(
                $registration->publicId(),
                Reference::onRoster($person, $registration),
                $registration->state(),
                $toSign[$person->id] ?? [],
                $whole ? $registration->created_at : null,
                $registration->guest_count,
                $passes[$registration->id] ?? null,
                $registration->state() === RegistrationState::Confirmed && isset($withPhoto[$registration->person_id]) ? $this->addresses->ofRegistration($registration->publicId(), $withPhoto[$registration->person_id]) : null,
                $standing->attendance,
                $checkIn === null ? null : self::checkInOf($checkIn, $registration, $person, $toSign[$person->id] ?? []),
                $registration->completed_at,
                $registration->not_completed_at,
                $registration->completion_note,
                $before[$registration->person_id] ?? null,
                array_values(array_map(static fn (ClassCertification $certification): Reference => Reference::byId($certification->id, $certification->name), array_filter(array_map(static fn (int $key): ?ClassCertification => $names[$key] ?? null, $earned[$registration->id] ?? [])))),
                $standing->noShow,
                $whole ? $onItsWay[$registration->id]['restsOn'] : null,
                $whole ? $onItsWay[$registration->id]['linked'] : null,
                $walkInBy[$registration->id] ?? null,
                $hints[$registration->person_id] ?? null,
                isset($guardianOnRecord[$registration->person_id]),
                new RegistrantMoney(
                    ($owed[$registration->id] ?? null) === null ? null : Money::of($owed[$registration->id]['owed']),
                    $owed[$registration->id]['paymentId'] ?? null,
                    $person->publicId(),
                ),
                $completed === null ? null : ($completed[$registration->person_id] ?? false),
                $session,
                Reference::of($levels[$registration->pricing_level_id] ?? throw new \LogicException('A registration names a pricing level on record.')),
                $messages[$registration->id]['count'] ?? 0,
                $messages[$registration->id]['last'] ?? null,
                $messages[$registration->id]['unread'] ?? 0,
                $messages[$registration->id]['lastWrittenAs'] ?? null,
                $messages[$registration->id]['lastExcerpt'] ?? null,
            );
        }, $registrations);
    }

    /**
     * For each of some people on a session's roster, the latest earlier class of the same program they came to
     * and were marked Did not complete in, with its note (EVT-10): one that ended before this one
     * ends, read for all of them in one statement, and their names in a fixed number more. Empty for
     * a session of an event.
     *
     * @param  Session  $session  The class.
     * @param  list<int>  $personKeys  The people's row keys.
     * @return array<int, NotCompletedBefore> By the person's row key; one with none is left out.
     */
    private function notCompletedBefore(Session $session, array $personKeys): array
    {
        if ($personKeys === []) {
            return [];
        }
        $latest = [];
        foreach (Registration::query()->join('sessions', 'sessions.id', '=', 'registrations.session_id')
            ->where('sessions.program_id', $session->program_id)->where('sessions.id', '!=', $session->id)
            ->whereIn('registrations.person_id', $personKeys)->whereNotNull('registrations.not_completed_at')
            ->select(['registrations.person_id', 'registrations.session_id', 'registrations.completion_note'])
            ->addSelect('sessions.ends_at')
            ->where('sessions.ends_at', '<', $session->ends_at)
            ->orderByDesc('sessions.ends_at')->orderByDesc('registrations.id')
            ->toBase()->get()->all() as $row) {
            /** @var object{person_id: int, session_id: int, completion_note: string, ends_at: string} $row */
            $latest[(int) $row->person_id] ??= $row;
        }
        if ($latest === []) {
            return [];
        }
        $sessions = Session::query()->whereKey(array_values(array_unique(array_map(static fn (object $row): int => (int) $row->session_id, $latest))))->get()->keyBy('id');
        $titles = array_map(static fn (SessionRuleSet $set): string => $set->title, $this->rules->of(array_values($sessions->all())));
        $before = [];
        foreach ($latest as $personKey => $row) {
            $earlier = $sessions->get((int) $row->session_id) ?? throw new \LogicException('A registration names an event on file.');
            $before[$personKey] = new NotCompletedBefore(Reference::byId($earlier->publicId(), $titles[$earlier->id]), CarbonImmutable::parse($row->ends_at), (string) $row->completion_note);
        }

        return $before;
    }

    /**
     * Whether each of some people has completed the program of a class, for a caller who may view the
     * holdings of every certification it grants, a holding limited to the program counting: in a fixed
     * number of statements however many are asked about. Null for a session of an event or of a program that
     * grants nothing, and for a caller who may not view them.
     *
     * @param  Session  $session  The session.
     * @param  list<int>  $personKeys  The people's row keys.
     * @param  ?Caller  $caller  Who is calling; null for nobody.
     * @return ?array<int, bool> By the person's row key.
     */
    private function completedOf(Session $session, array $personKeys, ?Caller $caller): ?array
    {
        if ($caller === null || $caller->isNobody()) {
            return null;
        }
        $granted = Certification::query()->where('program_id', $session->program_id)->whereNull('retired_at')->orderBy('id')->get()->all();
        if ($granted === []) {
            return null;
        }
        foreach ($granted as $certification) {
            if ($this->permissions->checkRecord($caller, [Permission::CertificationsCertificationHoldingView, Permission::CertificationsCertificationHoldingMineView], $certification) !== true) {
                return null;
            }
        }

        return $this->programStudents->listCompleted($session->program_id, $personKeys);
    }

    /**
     * Who let each of some registrations' people in with a walk-in code: the code's maker, read
     * through the code the registration names, itself or through its purchase, in a fixed number of
     * statements. Asked only once the columns that name a code are there.
     *
     * @param  list<Registration>  $registrations  The registrations.
     * @return array<int, Reference> By the registration's row key; one made without a code is left out.
     */
    private static function walkInBy(array $registrations): array
    {
        $purchaseKeys = array_values(array_filter(array_map(static fn (Registration $registration): ?int => $registration->walk_in_code_id === null ? $registration->purchase_id : null, $registrations)));
        $purchaseCodes = $purchaseKeys === [] ? [] : array_map(intval(...), SessionPurchase::query()->whereIn('purchase_id', $purchaseKeys)->whereNotNull('walk_in_code_id')->pluck('walk_in_code_id', 'purchase_id')->all());
        $codeOf = [];
        foreach ($registrations as $registration) {
            $code = $registration->walk_in_code_id ?? ($registration->purchase_id === null ? null : ($purchaseCodes[$registration->purchase_id] ?? null));
            if ($code !== null) {
                $codeOf[$registration->id] = $code;
            }
        }
        if ($codeOf === []) {
            return [];
        }
        $makers = array_map(intval(...), WalkInCode::query()->whereKey(array_values(array_unique($codeOf)))->pluck('made_by_person_id', 'id')->all());
        $people = Person::query()->whereKey(array_values(array_unique($makers)))->get()->keyBy('id')->all();
        $by = [];
        foreach ($codeOf as $registrationKey => $code) {
            $maker = $people[$makers[$code] ?? 0] ?? null;
            if ($maker instanceof Person) {
                $by[$registrationKey] = Reference::of($maker);
            }
        }

        return $by;
    }

    /**
     * The check-ins of a class, in the order given.
     *
     * @param  Session  $session  The session.
     * @param  list<CheckIn>  $checkIns  Its check-ins.
     * @return list<CheckInResource>
     */
    public function checkIns(Session $session, array $checkIns): array
    {
        if ($checkIns === []) {
            return [];
        }
        $registrations = Registration::query()->whereKey(array_values(array_unique(array_map(static fn (CheckIn $checkIn): int => $checkIn->registration_id, $checkIns))))->get()->keyBy('id')->all();
        $people = $this->people(array_values($registrations));
        $registered = [];
        foreach ($registrations as $registration) {
            $registered[$registration->person_id] = $people[$registration->person_id] ?? throw new \LogicException('A registration names a person on file.');
        }
        $toSign = $this->checks->toSignOfPeople($session, array_values($registered));

        return array_map(static function (CheckIn $checkIn) use ($registrations, $registered, $toSign): CheckInResource {
            $registration = $registrations[$checkIn->registration_id] ?? throw new \LogicException('A check-in names a registration on file.');
            $person = $registered[$registration->person_id];

            return self::checkInOf($checkIn, $registration, $person, $toSign[$person->id] ?? []);
        }, $checkIns);
    }

    /**
     * One check-in as it is answered, wherever it stands: a row of the class's check-ins, or folded into its
     * person's row of the roster.
     *
     * @param  CheckIn  $checkIn  The check-in.
     * @param  Registration  $registration  Its registration.
     * @param  Person  $person  Who is registered.
     * @param  list<CheckInToSign>  $toSign  What the session asks them to sign that they are not current in now.
     */
    private static function checkInOf(CheckIn $checkIn, Registration $registration, Person $person, array $toSign): CheckInResource
    {
        return new CheckInResource(
            $checkIn->publicId(),
            $registration->publicId(),
            Reference::onRoster($person, $registration),
            $registration->guest_count,
            self::guestsPresent($checkIn, $registration),
            $checkIn->arrived_at,
            $checkIn->checked_in_at,
            $toSign,
            $checkIn->late,
            $checkIn->left_early,
            $checkIn->credential_type,
        );
    }

    /**
     * How many of a registration's guests came, as a check-in answers it: none while it waits to sign, and
     * never more than the registration now brings. Where the check-in keeps no number, every guest the
     * registration brings came.
     *
     * @param  CheckIn  $checkIn  The check-in.
     * @param  Registration  $registration  Its registration.
     */
    private static function guestsPresent(CheckIn $checkIn, Registration $registration): int
    {
        if ($checkIn->checked_in_at === null) {
            return 0;
        }
        $kept = $checkIn->getAttribute('guests_present');

        return min(is_int($kept) ? $kept : $registration->guest_count, $registration->guest_count);
    }

    /**
     * The public ids of the integration keys that registered some registrations or excused their no-shows,
     * read in one statement, and none where no key did.
     *
     * @param  list<Registration>  $registrations  The registrations.
     * @return array<int, Reference> By the key's row key.
     */
    private static function keysOf(array $registrations): array
    {
        $keys = array_values(array_unique(array_filter(array_merge(...array_map(static fn (Registration $registration): array => [$registration->registered_by_integration_key_id, $registration->no_show_excused_by_integration_key_id], $registrations)))));

        $references = [];
        foreach ($keys === [] ? [] : IntegrationKey::query()->whereKey($keys)->get(['id', 'public_id', 'name']) as $key) {
            $references[$key->id] = Reference::of($key);
        }

        return $references;
    }

    /**
     * The people the registrations name, by row key: who is registered, who registered them, and the admin
     * who excused a no-show.
     *
     * @param  list<Registration>  $registrations  The registrations.
     * @return array<int, Person>
     */
    private function people(array $registrations): array
    {
        $keys = [];
        foreach ($registrations as $registration) {
            $keys[] = $registration->person_id;
            if ($registration->registered_by_person_id !== null) {
                $keys[] = $registration->registered_by_person_id;
            }
            if ($registration->no_show_excused_by_person_id !== null) {
                $keys[] = $registration->no_show_excused_by_person_id;
            }
        }

        return Person::query()->whereKey(array_values(array_unique($keys)))->get()->keyBy('id')->all();
    }
}
