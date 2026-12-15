<?php

declare(strict_types=1);

namespace App\Services\Memberships;

use App\Contracts\ActorContext;
use App\Contracts\HookAnnouncer;
use App\Contracts\Memberships\MembershipImportFreshness;
use App\Contracts\Memberships\MembershipRepository;
use App\Contracts\People\HouseholdRepository;
use App\Contracts\People\SignInAddressRepository;
use App\Contracts\SignIn\SignInSessionRepository;
use App\Contracts\SignInPages\SetUpLinks;
use App\Enums\ActorOrigin;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Memberships\MembershipBiller;
use App\Enums\Memberships\MembershipStatus;
use App\Enums\Memberships\MembershipWriter;
use App\Enums\Memberships\PeriodSource;
use App\Http\Resources\Reference;
use App\Jobs\Memberships\SendMembershipNotice;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipPeriod;
use App\Models\Memberships\MembershipPeriodCorrection;
use App\Models\Memberships\Plan;
use App\Models\People\Household;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Services\Billing\FirstTermInvoices;
use App\Services\Billing\RenewalsByInvoice;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Ledger\Ledger;
use App\Services\People\UnmergedPeople;
use App\Support\ActedBy;
use App\Support\Api\CursorPager;
use App\Support\Api\Neighbors;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Api\StandardRefusals;
use App\Support\Audit\RecordGone;
use App\Support\Memberships\AssignmentRefused;
use App\Support\Memberships\MembershipDetails;
use App\Support\Memberships\MembershipFilter;
use App\Support\Memberships\MembershipView;
use App\Support\Memberships\NewMembership;
use App\Support\Memberships\WaitingFirstTerm;
use App\Support\Refusal;
use App\Support\Stubs\RenewalHolds;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Memberships (docs/design.md MEM-2, MEM-6, MEM-11, MIG-14, MIG-25, R66): the one place a
 * membership is opened, given a paid span, a span corrected, ended early, canceled and kept, ended by the import, handed
 * to another biller, found and listed. A paid span is never changed: one that ends earlier than recorded is
 * given a correction, and everything that reads a span's last paid day reads its latest correction.
 *
 * Every write of a membership's dates passes one guard, {@see guard()}, inside the write's transaction
 * and on the membership's row read again there under a shared lock, so it judges who bills the
 * membership as stored at that moment, never as a model loaded earlier says; handing a membership to
 * another biller takes the row for update, so the two take turns. While the import source bills the
 * membership only the import writes its dates, and the import never writes one this system bills.
 * Whether a write is the import's is decided from the actor, whose origin only an import run sets:
 * whatever writer a caller names, a write made by an import run is the import's, and a writer that
 * claims to be the import outside one is a bug. An admin settling a record the source no longer gives
 * writes as a settlement, in their own name, and is held to the import's side of the guard. The guard
 * sits on the unattended path and has no override. A merge moving a membership to the person kept changes no date and does not pass it.
 *
 * A membership keeps the day its present biller took charge of it, written when it is made and when it
 * is handed over (R66); nothing dated before that day is announced.
 *
 * The people a write names are read again under a lock inside its transaction, so nothing is written
 * about a person a merge has just folded into another; the plan a household is covered by is read under
 * a shared lock, so a change of its size waits for the opening and is judged with it. A list derives each row's standing as it is
 * read, never from a stored value; a list asked for one standing asks it of every membership the rest of
 * its filter keeps that the standing could hold for ({@see StatusCandidates}), before its page, and
 * keeps the row keys of those that stand so as a condition of its query, so its pages are full and it is
 * placed and counted as any other (API-5).
 */
final readonly class MembershipService implements MembershipRepository
{
    /** The day that sorts after every real one, for a membership with no such day or no end. */
    private const string LAST_DAY = '9999-12-31';

    /** A span's last paid day as read now, in SQL over a span aliased `spans`: its latest correction's, else its own. */
    private const string SPAN_END = 'coalesce((select corrections.paid_through from membership_period_corrections corrections where corrections.membership_period_id = spans.id order by corrections.id desc limit 1), spans.paid_through)';

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction every write runs in. Its default connection is asked at each call.
     * @param  ActorContext  $actors  Who is acting, which tells the import apart.
     * @param  UnmergedPeople  $people  Checks the people a write names still stand, under a lock.
     * @param  HouseholdRepository  $households  The household a person is in, and who is in one.
     * @param  MembershipStatusService  $statuses  Derives standing.
     * @param  MembershipDays  $days  Today, in the organization's days.
     * @param  MembershipAnnouncements  $announcements  Announces a change once.
     * @param  CursorPager  $pager  Pages and seals cursors.
     * @param  PeriodCorrections  $corrections  The day each span now ends, while its table is there.
     * @param  MembershipImportFreshness  $freshness  When the import source last brought a membership.
     * @param  RenewalHolds  $holds  Why the billing schedule does not renew a membership by itself.
     * @param  HookAnnouncer  $hooks  Announces a cancellation.
     * @param  Dispatcher  $jobs  Pushes the notices of a cancellation and its taking back.
     * @param  MembershipPlans  $plans  The plan each membership is on, and the change of plan waiting.
     * @param  ScheduledPlanChanges  $scheduled  Removes a change of plan scheduled, when a membership is canceled or ended.
     * @param  PlanPeopleReader  $planPeople  The other people on each plan, and its invitations.
     * @param  FirstTermInvoices  $firstTerms  Invoices the first term of a membership assigned to be paid.
     * @param  SignInSessionRepository  $sessions  Whether a person given a membership has ever signed in.
     * @param  SignInAddressRepository  $signIns  Whether they have an address to sign in with.
     * @param  SetUpLinks  $setUpLinks  Sends one who has never signed in the link that sets up their sign-in.
     * @param  KeyColumns  $keyColumns  Writes who assigned or canceled a membership.
     * @param  IntegrationKeyService  $integrationKeys  The integration key that assigned one, as the answer gives it.
     * @param  BillerReasonColumn  $billerReason  Whether a membership keeps why its biller changed yet.
     * @param  GraceExtensionViews  $graceExtensions  The admins' extensions of grace in force, as the answer gives them.
     * @param  Ledger  $ledger  The payer's ledger lock, which an assignment to be paid takes before any row.
     * @param  RenewalsByInvoice  $byInvoice  Which memberships renew by invoice.
     * @param  FreeMonthCounts  $freeMonths  The free months each membership has left.
     * @param  StatusCandidates  $candidates  The memberships a standing could hold for.
     * @param  FirstTerms  $firstTermsWaiting  The first terms that wait for a program, as the answer gives them.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private ActorContext $actors,
        private UnmergedPeople $people,
        private HouseholdRepository $households,
        private MembershipStatusService $statuses,
        private MembershipDays $days,
        private MembershipAnnouncements $announcements,
        private CursorPager $pager,
        private PeriodCorrections $corrections,
        private MembershipImportFreshness $freshness,
        private RenewalHolds $holds,
        private HookAnnouncer $hooks,
        private Dispatcher $jobs,
        private MembershipPlans $plans,
        private ScheduledPlanChanges $scheduled,
        private PlanPeopleReader $planPeople,
        private FirstTermInvoices $firstTerms,
        private SignInSessionRepository $sessions,
        private SignInAddressRepository $signIns,
        private SetUpLinks $setUpLinks,
        private KeyColumns $keyColumns,
        private IntegrationKeyService $integrationKeys,
        private BillerReasonColumn $billerReason,
        private GraceExtensionViews $graceExtensions,
        private Ledger $ledger,
        private RenewalsByInvoice $byInvoice,
        private FreeMonthCounts $freeMonths,
        private StatusCandidates $candidates,
        private FirstTerms $firstTermsWaiting,
    ) {}

    /**
     * Open a membership with no paid span.
     *
     * @param  NewMembership  $details  The facts.
     */
    #[\Override]
    public function create(NewMembership $details): Membership|Refusal
    {
        $fromImport = $this->actors->current()?->origin === ActorOrigin::Import;
        if ($fromImport !== ($details->billedBy === MembershipBiller::ImportSource)) {
            return $this->inChargeElsewhere($fromImport);
        }
        $payer = $details->payer ?? ($details->household === null ? $details->holder : $this->households->getPayer($details->household));

        return $this->connections->connection()->transaction(function () use ($details, $payer): Membership|Refusal {
            $this->people->hold($details->holder, $payer);
            $refusal = $this->householdRefusal($this->sharedPlan($details->plan), $details->household, $details->holder);
            if ($refusal !== null) {
                return $refusal;
            }

            return $this->save($details->holder, $details->plan, $payer, $details->household, $details->billedBy, $details->endsOn);
        });
    }

    /**
     * Assign a sponsored membership.
     *
     * @param  Person  $holder  Who is given it.
     * @param  Plan  $plan  The plan.
     * @param  string  $reason  Why.
     * @param  ?string  $endsOn  Its last day, or null.
     * @param  ActedBy  $by  The admin, or the integration key.
     */
    #[\Override]
    public function assign(Person $holder, Plan $plan, string $reason, ?string $endsOn, ActedBy $by): Membership|Refusal
    {
        $today = $this->days->today();
        if ($endsOn !== null && ! $this->days->mayEndOn($endsOn)) {
            return StandardRefusals::invalidArgument(['endsOn' => MembershipDays::ENDS_TOO_EARLY]);
        }
        $household = $plan->isFamilyPlan() ? $this->households->findForPerson($holder) : null;

        return $this->connections->connection()->transaction(function () use ($holder, $plan, $reason, $endsOn, $by, $household, $today): Membership|Refusal {
            $this->people->hold($holder, ...self::acting($by));
            $this->holdHousehold($household);
            $refusal = $this->assigningRefusal($holder, $plan, $household);
            if ($refusal !== null) {
                return $refusal;
            }
            $membership = $this->save($holder, $plan, $holder, $household, MembershipBiller::Here, $endsOn, [
                'assignment_reason' => $reason,
                ...$this->keyColumns->columns($by, 'memberships', 'assigned'),
            ]);
            $period = new MembershipPeriod([
                'membership_id' => $membership->id,
                'starts_on' => $today,
                'paid_through' => $endsOn,
                'recorded_by' => PeriodSource::Assignment,
            ]);
            $period->save();
            $this->announcements->announceStart($membership, $today, $holder);
            $this->sendSetUpLinks([$holder]);

            return $membership;
        });
    }

    /**
     * Assign a membership to be paid: opened pending, with its first term invoiced from today and
     * nothing charged, in one transaction that is undone whole where anything refuses.
     *
     * @param  Person  $holder  Who is given it.
     * @param  Plan  $plan  The plan.
     * @param  ActedBy  $by  The admin, or the integration key; recorded nowhere but the audit trail.
     */
    #[\Override]
    public function assignToPay(Person $holder, Plan $plan, ActedBy $by): Membership|Refusal
    {
        $today = $this->days->today();
        $household = $plan->isFamilyPlan() ? $this->households->findForPerson($holder) : null;
        $payer = $household === null ? $holder : $this->households->getPayer($household);
        try {
            return $this->connections->connection()->transaction(function () use ($holder, $plan, $by, $household, $payer, $today): Membership {
                // The payer's ledger lock, then the people, then the household: the ledger's one order, which
                // a change of a household's payer keeps too (HouseholdService::changePayer()). The raise takes
                // that lock again at no cost.
                $this->ledger->lockLedgersOf([], [$payer->id]);
                $this->people->hold($holder, $payer, ...self::acting($by));
                $this->holdHousehold($household);
                $refusal = $this->assigningRefusal($holder, $plan, $household);
                if ($refusal !== null) {
                    throw new AssignmentRefused($refusal);
                }
                $membership = $this->save($holder, $plan, $payer, $household, MembershipBiller::Here, null);
                $invoice = $this->firstTerms->raise($membership, $plan, $payer, $today);
                if ($invoice instanceof Refusal) {
                    throw new AssignmentRefused($invoice);
                }
                $this->sendSetUpLinks([$holder, $payer]);

                return $membership;
            });
        } catch (AssignmentRefused $refused) {
            return $refused->refusal;
        }
    }

    /**
     * Why a person cannot be assigned a membership on a plan now, inside the assignment's transaction with
     * the person held: a membership that covers them is pending, good or in grace (MEM-4, MEM-11), or
     * their household is larger than a family plan covers.
     *
     * @param  Person  $holder  Who would be given it.
     * @param  Plan  $plan  The plan.
     * @param  ?Household  $household  The household a family plan would cover; null on a plan for one.
     * @return ?Refusal A refusal with code `alreadyMember` or `stillDependedOn`; null where it can be assigned.
     */
    private function assigningRefusal(Person $holder, Plan $plan, ?Household $household): ?Refusal
    {
        if ($this->statuses->isCoveredAt($holder, $this->days->now())) {
            return new Refusal(
                RefusalCode::AlreadyMember,
                'A membership already covers this person, so another cannot be assigned. End it first.',
                'A membership that covers the person is pending, good or in grace (MEM-4, MEM-11).',
            );
        }

        return $this->householdRefusal($this->sharedPlan($plan), $household, $holder);
    }

    /**
     * Take the row of the household a family plan would cover for update, so two assignments in one
     * household take turns and the second finds the first's membership covering its holder. It is taken
     * after the people's rows and before anything of the ledger, the order a change of the household
     * takes them in.
     *
     * @param  ?Household  $household  The household; null on a plan for one person, which takes nothing.
     *
     * @throws RecordGone When the household is no longer stored.
     */
    private function holdHousehold(?Household $household): void
    {
        if ($household !== null && Household::query()->whereKey($household->id)->lockForUpdate()->first() === null) {
            throw new RecordGone('The household of an assignment is no longer stored.');
        }
    }

    /**
     * Ask the link that sets up a sign-in for each of some people given a membership who has never signed
     * in and has an address to sign in with (MEM-11, API-13), each once. The link is a job of the
     * transaction, so an assignment undone sends none.
     *
     * @param  list<Person>  $people  The holder, and the payer where another person pays.
     */
    private function sendSetUpLinks(array $people): void
    {
        $byKey = [];
        foreach ($people as $person) {
            $byKey[$person->id] = $person;
        }
        $signedIn = $this->sessions->listEverSignedIn(array_keys($byKey));
        foreach ($byKey as $key => $person) {
            if (! in_array($key, $signedIn, true) && $this->signIns->findForPerson($person) !== null) {
                $this->setUpLinks->send($person);
            }
        }
    }

    /**
     * End a membership early, sponsored or paid for and billed here.
     *
     * @param  Membership  $membership  The membership; it is given the stored values after the change.
     * @param  ?string  $endsOn  Its new last day, or null for yesterday.
     * @param  string  $reason  Why.
     * @param  ActedBy  $by  The admin, or the integration key; recorded nowhere but the audit trail.
     */
    #[\Override]
    public function end(Membership $membership, ?string $endsOn, string $reason, ActedBy $by): Membership|Refusal
    {
        $today = $this->days->today();
        $yesterday = MembershipDetails::addDays($today, -1);
        $asked = $endsOn;
        $endsOn ??= $yesterday;
        if ($endsOn < $yesterday) {
            return StandardRefusals::invalidArgument(['endsOn' => 'A membership is ended from yesterday on: its last day is yesterday or later.']);
        }

        return $this->connections->connection()->transaction(function () use ($membership, $asked, $endsOn, $reason, $by, $today): Membership|Refusal {
            // The people first, then the membership, the order a merge takes them in.
            $holderId = Membership::query()->whereKey($membership->id)->value('person_id');
            $holder = Person::query()->whereKey($holderId)->firstOrFail();
            $this->people->hold($holder, ...self::acting($by));
            $stored = Membership::query()->whereKey($membership->id)->lockForUpdate()->firstOrFail();
            if ($stored->person_id !== $holder->id) {
                throw new RecordGone('The membership was moved to another person while it was being ended.');
            }
            $refusal = $this->guard($stored, $this->writerOf($stored->isSponsored() ? MembershipWriter::Assignment : MembershipWriter::Payment));
            if ($refusal !== null) {
                return $refusal;
            }
            $ended = $stored->ends_on !== null && $stored->ends_on < $today;
            if ($ended && $asked === null) {
                // An end at once sent again once it has come: the membership as it stands, unchanged.
                $membership->setRawAttributes($stored->getAttributes(), true);

                return $stored;
            }
            if ($stored->ends_on !== null && $endsOn > $stored->ends_on) {
                return $ended
                    ? new Refusal(RefusalCode::EndOnlyEarlier, 'This membership ended already, its last day '.$stored->ends_on.'.', 'An end moves earlier, never later (MEM-11), and this membership has ended.')
                    : new Refusal(RefusalCode::EndOnlyEarlier, 'An end moves earlier, never later: this membership\'s last day is '.$stored->ends_on.'.', 'The day asked is after the end the membership has (MEM-11).');
            }
            $stored->ends_on = $endsOn;
            $stored->end_reason = $reason;
            if ($stored->isDirty()) {
                $stored->save();
            }
            $this->scheduled->remove($stored);
            $endedOn = MembershipDetails::addDays($endsOn, 1);
            if ($endedOn <= $today) {
                $this->announcements->announceEnd($stored, $endedOn, $holder);
            }
            $membership->setRawAttributes($stored->getAttributes(), true);

            return $stored;
        });
    }

    /**
     * Cancel a membership.
     *
     * @param  Membership  $membership  The membership; it is given the stored values after the change.
     * @param  ActedBy  $by  Who cancels it: a person, or an integration key.
     */
    #[\Override]
    public function cancel(Membership $membership, ActedBy $by): Membership|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($membership, $by): Membership|Refusal {
            [$stored, $holder] = $this->heldForCancellation($membership, $by);
            $refusal = $this->cancellationRefusal($stored, true);
            if ($refusal !== null || $stored->canceled_at !== null) {
                // One canceled already is answered as it stands, and nothing is written or told again.
                $membership->setRawAttributes($stored->getAttributes(), true);

                return $refusal ?? $stored;
            }
            $now = CarbonImmutable::instance($this->days->now());
            $stored->fill(['canceled_at' => $now, ...$this->keyColumns->columns($by, 'memberships', 'canceled')]);
            $stored->save();
            $canceledAt = $now->format(MembershipNotices::MOMENT_FORMAT);
            $this->scheduled->remove($stored);
            $this->hooks->announce(HookName::MembershipCanceled, [
                'membershipId' => $stored->public_id,
                'personId' => $holder->public_id,
                'endsOn' => $this->statuses->getDetailsByMembership([$stored])[$stored->id]->lastDay(),
            ]);
            $this->jobs->dispatch(new SendMembershipNotice(MembershipNotices::CANCELED, $stored->public_id, $canceledAt));
            $membership->setRawAttributes($stored->getAttributes(), true);

            return $stored;
        });
    }

    /**
     * Cancel a membership whose first term waits, ending it at once.
     *
     * @param  Membership  $membership  The membership; it is given the stored values after the change.
     * @param  string  $reason  Why it ends.
     * @param  ActedBy  $by  Who cancels it: a person, or an integration key.
     */
    #[\Override]
    public function cancelBeforeStart(Membership $membership, string $reason, ActedBy $by): Membership|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($membership, $reason, $by): Membership|Refusal {
            $ended = $this->end($membership, null, $reason, $by);
            if ($ended instanceof Refusal) {
                return $ended;
            }
            [$stored, $holder] = $this->heldForCancellation($membership, $by);
            $now = CarbonImmutable::instance($this->days->now());
            $stored->fill(['canceled_at' => $now, ...$this->keyColumns->columns($by, 'memberships', 'canceled')]);
            $stored->save();
            $this->hooks->announce(HookName::MembershipCanceled, [
                'membershipId' => $stored->public_id,
                'personId' => $holder->public_id,
                'endsOn' => $this->statuses->getDetailsByMembership([$stored])[$stored->id]->lastDay(),
            ]);
            $this->jobs->dispatch(new SendMembershipNotice(MembershipNotices::CANCELED_BEFORE_START, $stored->public_id, $now->format(MembershipNotices::MOMENT_FORMAT)));
            $membership->setRawAttributes($stored->getAttributes(), true);

            return $stored;
        });
    }

    /**
     * Take a cancellation back.
     *
     * @param  Membership  $membership  The membership; it is given the stored values after the change.
     * @param  ActedBy  $by  Who takes it back: a person, or an integration key.
     */
    #[\Override]
    public function reactivate(Membership $membership, ActedBy $by): Membership|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($membership, $by): Membership|Refusal {
            [$stored] = $this->heldForCancellation($membership, $by);
            $refusal = $this->cancellationRefusal($stored, false);
            if ($refusal !== null || $stored->canceled_at === null) {
                // One not canceled is answered as it stands.
                $membership->setRawAttributes($stored->getAttributes(), true);

                return $refusal ?? $stored;
            }
            $canceledAt = $stored->canceled_at->format(MembershipNotices::MOMENT_FORMAT);
            $stored->canceled_at = null;
            $stored->fill($this->keyColumns->columns(ActedBy::system(), 'memberships', 'canceled'));
            $stored->save();
            $this->jobs->dispatch(new SendMembershipNotice(MembershipNotices::REACTIVATED, $stored->public_id, $canceledAt));
            $membership->setRawAttributes($stored->getAttributes(), true);

            return $stored;
        });
    }

    /**
     * A membership's row and its holder, read again under locks for a cancellation or its taking back: the
     * people first, then the membership, the order a merge takes them in.
     *
     * @param  Membership  $membership  The membership as the caller holds it.
     * @param  ActedBy  $by  Who acts.
     * @return array{0: Membership, 1: Person}
     *
     * @throws RecordGone When a person was merged, or the membership moved to another person meanwhile.
     */
    private function heldForCancellation(Membership $membership, ActedBy $by): array
    {
        $holderId = Membership::query()->whereKey($membership->id)->value('person_id');
        $holder = Person::query()->whereKey($holderId)->firstOrFail();
        $this->people->hold($holder, ...self::acting($by));
        $stored = Membership::query()->whereKey($membership->id)->lockForUpdate()->firstOrFail();
        if ($stored->person_id !== $holder->id) {
            throw new RecordGone('The membership was moved to another person while its cancellation was being written.');
        }

        return [$stored, $holder];
    }

    /**
     * A membership's stored row, locked until the transaction ends, for a change of the people on its plan
     * (MEM-2, D271), inside the caller's transaction: the payer and the caller are held first, as a merge
     * takes people before their records. Refused while the import source bills it, and, where an end
     * refuses, once it has ended.
     *
     * @param  Membership  $membership  The membership the path named.
     * @param  ?Person  $by  Who changes the people on it, or the person who takes a place on it; null for a link that names nobody.
     * @param  bool  $endedRefuses  Whether a membership that has ended is refused; taking a person off is not.
     * @return array{0: Membership, 1: Person}|Refusal The stored membership and its payer now, or a refusal with
     *                                                 code `inChargeElsewhere` or `membershipEnded`.
     *
     * @throws \LogicException When no transaction is open.
     * @throws RecordGone When the payer or the caller was merged into another person.
     */
    public function heldForPeople(Membership $membership, ?Person $by, bool $endedRefuses): array|Refusal
    {
        $household = $membership->household_id === null ? null : Household::query()->whereKey($membership->household_id)->first();
        $payer = $household === null ? Person::query()->whereKey($membership->payer_person_id)->firstOrFail() : $this->households->getPayer($household);
        $this->people->hold($payer, ...($by === null ? [] : [$by]));
        $stored = Membership::query()->whereKey($membership->id)->lockForUpdate()->firstOrFail();
        $refusal = $this->guard($stored, $this->writerOf(MembershipWriter::Payment));
        if ($refusal !== null) {
            return $refusal;
        }
        if ($endedRefuses && $this->statuses->getDetailsByMembership([$stored])[$stored->id]->getStatusOn($this->days->today(), false) === MembershipStatus::Ended) {
            return new Refusal(
                RefusalCode::MembershipEnded,
                'This membership has ended, so nobody is added to it now. To come back, join again.',
                'A membership whose last day has passed takes nobody new (MEM-2, MEM-9).',
            );
        }

        return [$stored, $payer];
    }

    /**
     * Let a membership cover the household made for its plan's first other person, inside the caller's
     * transaction, where it covers none yet (MEM-2): it then belongs to the household, and is answered as
     * its payer's (R207).
     *
     * @param  Membership  $stored  The membership as stored, under its lock.
     * @param  Household  $household  The household, of its payer alone.
     */
    public function coverHousehold(Membership $stored, Household $household): void
    {
        if ($stored->household_id !== null) {
            return;
        }
        $stored->household_id = $household->id;
        $stored->save();
    }

    /**
     * Why a membership is not canceled, or its cancellation not taken back: the biller guard first, then an
     * end that has come, then, for a cancellation, an assignment, which never renews; null where nothing stops it.
     *
     * @param  Membership  $stored  The membership as stored, under its lock.
     * @param  bool  $canceling  Whether it is being canceled, not kept.
     */
    private function cancellationRefusal(Membership $stored, bool $canceling): ?Refusal
    {
        $refusal = $this->guard($stored, $this->writerOf(MembershipWriter::Payment));
        if ($refusal !== null) {
            return $refusal;
        }
        if ($this->statuses->getDetailsByMembership([$stored])[$stored->id]->getStatusOn($this->days->today(), false) === MembershipStatus::Ended) {
            return new Refusal(
                RefusalCode::MembershipEnded,
                $canceling ? 'This membership has ended already, so there is nothing to cancel.' : 'This membership has ended, so it can no longer be kept. To come back, join again.',
                'A membership whose last day has passed is neither canceled nor kept (MEM-9).',
            );
        }
        if ($canceling && $stored->isSponsored()) {
            return new Refusal(
                RefusalCode::NotRenewing,
                'This membership is sponsored, so it does not renew and there is nothing to cancel. Ask an admin to end it.',
                'A sponsored membership never renews, so it is ended (endMembership), not canceled (MEM-11).',
            );
        }

        return null;
    }

    /**
     * End a membership the import source bills, for the import alone.
     *
     * @param  Membership  $membership  The membership; it is given the stored values after the change.
     * @param  string  $endsOn  Its last day, before today.
     */
    #[\Override]
    public function endFromImport(Membership $membership, string $endsOn): Membership|Refusal
    {
        $writer = $this->writerOf(MembershipWriter::Import);
        if ($endsOn >= $this->days->today()) {
            return StandardRefusals::invalidArgument(['endsOn' => 'The import ends a membership on a day before today.']);
        }

        return $this->connections->connection()->transaction(function () use ($membership, $endsOn, $writer): Membership|Refusal {
            $stored = Membership::query()->whereKey($membership->id)->lockForUpdate()->firstOrFail();
            $refusal = $this->guard($stored, $writer);
            if ($refusal !== null) {
                return $refusal;
            }
            if ($stored->ends_on === null || $endsOn < $stored->ends_on) {
                $stored->ends_on = $endsOn;
                $stored->save();
            }
            $membership->setRawAttributes($stored->getAttributes(), true);

            return $stored;
        });
    }

    /**
     * Record a paid span.
     *
     * @param  Membership  $membership  The membership.
     * @param  string  $startsOn  Its first day.
     * @param  ?string  $paidThrough  Its last paid day, or null.
     * @param  MembershipWriter  $writer  What records it.
     * @param  ?PeriodSource  $source  What the import worked it out from, where not the span it saw itself.
     */
    #[\Override]
    public function recordPeriod(Membership $membership, string $startsOn, ?string $paidThrough, MembershipWriter $writer, ?PeriodSource $source = null): MembershipPeriod|Refusal
    {
        if ($paidThrough !== null && $paidThrough < $startsOn) {
            return StandardRefusals::invalidArgument(['paidThrough' => 'A span is paid through its first day or later.']);
        }
        $writer = $this->writerOf($writer);
        if ($source !== null && ($writer !== MembershipWriter::Import || ! in_array($source, [PeriodSource::Invoices, PeriodSource::ProviderPayments], true))) {
            throw new \LogicException('Only the import names what it worked a span out from: its invoices or the payment company\'s record.');
        }
        $source ??= $writer->periodSource();

        return $this->connections->connection()->transaction(function () use ($membership, $startsOn, $paidThrough, $writer, $source): MembershipPeriod|Refusal {
            $refusal = $this->guard($this->shared($membership), $writer);
            if ($refusal !== null) {
                return $refusal;
            }
            $period = new MembershipPeriod([
                'membership_id' => $membership->id,
                'starts_on' => $startsOn,
                'paid_through' => $paidThrough,
                'recorded_by' => $source,
            ]);
            $period->save();

            return $period;
        });
    }

    /**
     * Correct a paid span that ends earlier than recorded.
     *
     * @param  MembershipPeriod  $period  The span.
     * @param  string  $paidThrough  The day it now ends.
     * @param  MembershipWriter  $writer  What corrects it.
     */
    #[\Override]
    public function correctPeriod(MembershipPeriod $period, string $paidThrough, MembershipWriter $writer): MembershipPeriodCorrection|Refusal
    {
        $writer = $this->writerOf($writer);
        $source = $writer->periodSource();

        return $this->connections->connection()->transaction(function () use ($period, $paidThrough, $writer, $source): MembershipPeriodCorrection|Refusal {
            $refusal = $this->guard(Membership::query()->whereKey($period->membership_id)->sharedLock()->firstOrFail(), $writer);
            if ($refusal !== null) {
                return $refusal;
            }
            $now = $this->getPaidThrough($period);
            if ($paidThrough < $period->starts_on || ($now !== null && $paidThrough >= $now)) {
                return StandardRefusals::invalidArgument(['paidThrough' => 'A correction ends a span on or after its first day and before the day it ends now.']);
            }
            $correction = new MembershipPeriodCorrection([
                'membership_period_id' => $period->id,
                'paid_through' => $paidThrough,
                'recorded_by' => $source,
            ]);
            $correction->save();

            return $correction;
        });
    }

    /**
     * The last paid day of a span as read now.
     *
     * @param  MembershipPeriod  $period  The span.
     */
    #[\Override]
    public function getPaidThrough(MembershipPeriod $period): ?string
    {
        return $this->getPaidThroughByPeriod([$period])[$period->id];
    }

    /**
     * The last paid day of each of some spans as read now: each its latest correction's, else its own.
     *
     * @param  list<MembershipPeriod>  $periods  The spans.
     * @return array<int, ?string>
     */
    #[\Override]
    public function getPaidThroughByPeriod(array $periods): array
    {
        $latest = $this->corrections->latest(array_map(static fn (MembershipPeriod $period): int => $period->id, $periods));
        $days = [];
        foreach ($periods as $period) {
            $days[$period->id] = $latest[$period->id] ?? $period->paid_through;
        }

        return $days;
    }

    /**
     * Hand a membership to another biller.
     *
     * @param  Membership  $membership  The membership; it is given the stored values after the change.
     * @param  MembershipBiller  $to  Who bills it from today.
     * @param  ?string  $reason  Why, as the admin wrote it; null for none. While the column is pending it is not kept.
     */
    #[\Override]
    public function changeBiller(Membership $membership, MembershipBiller $to, ?string $reason = null): true
    {
        return $this->connections->connection()->transaction(function () use ($membership, $to, $reason): true {
            $stored = Membership::query()->whereKey($membership->id)->lockForUpdate()->firstOrFail();
            if ($stored->billed_by !== $to) {
                $stored->billed_by = $to;
                $stored->biller_since = $this->days->today();
                if ($this->billerReason->isThere()) {
                    $stored->biller_reason = $reason;
                }
                $stored->save();
            }
            $membership->setRawAttributes($stored->getAttributes(), true);

            return true;
        });
    }

    /**
     * A membership by its public id, or null.
     *
     * @param  string  $publicId  The id as it arrived.
     */
    #[\Override]
    public function find(string $publicId): ?Membership
    {
        return Membership::query()->where('public_id', $publicId)->first();
    }

    /**
     * Everything an answer about some memberships names, with each one's standing now, in their order.
     *
     * @param  list<Membership>  $memberships  The memberships.
     * @return list<MembershipView>
     */
    public function views(array $memberships): array
    {
        if ($memberships === []) {
            return [];
        }
        $now = $this->days->now();
        $today = $this->days->today();
        $details = $this->statuses->getDetailsByMembership($memberships);
        $statuses = $this->statuses->getMembershipStatusesAt($memberships, $now);
        $brought = $this->freshness->getLastImportedAt($memberships);
        // A household's membership belongs to the household, and is answered as its payer's now (R207): the one answer standing reads too.
        $answeredAs = $this->statuses->answeredAs($memberships);
        $personIds = array_values($answeredAs);
        foreach ($memberships as $membership) {
            if ($membership->assigned_by_person_id !== null) {
                $personIds[] = $membership->assigned_by_person_id;
            }
        }
        $people = Person::query()->whereIn('id', array_values(array_unique($personIds)))->get()->keyBy('id');
        $assigningKeys = $this->integrationKeys->referencesOf(array_map(static fn (Membership $membership): ?int => $membership->assigned_by_integration_key_id, $memberships));
        $plans = $this->plans->plansOn($memberships, $today);
        $waiting = $this->plans->waiting($memberships, $today);
        $waitingViews = [];
        foreach ($this->plans->views(array_values($waiting)) as $view) {
            $waitingViews[$view->change->membership_id] = $view;
        }

        $payers = [];
        foreach ($memberships as $membership) {
            /** @var Person $payer */
            $payer = $people[$answeredAs[$membership->id]];
            $payers[$membership->id] = $payer;
        }
        $onPlans = $this->planPeople->read($memberships, $payers, $plans);
        $extensions = $this->graceExtensions->inForceOn($details, $today);
        $byInvoice = array_flip($this->byInvoice->byInvoiceOf($memberships));
        $freeMonthsLeft = $this->freeMonths->leftOf($memberships);
        $firstTerms = $this->firstTermsWaiting->waitingOf($memberships);
        $firstTermPrograms = [];
        $programKeys = array_values(array_unique(array_filter(array_map(static fn (WaitingFirstTerm $waiting): ?int => $waiting->programKey, $firstTerms), static fn (?int $key): bool => $key !== null)));
        if ($programKeys !== []) {
            foreach (Program::query()->whereIn('id', $programKeys)->get() as $program) {
                $firstTermPrograms[$program->id] = Reference::of($program);
            }
        }
        // The renewal holds are asked once for the memberships that renew, each on today.
        $renewing = array_values(array_filter($memberships, fn (Membership $membership): bool => $this->renews($membership, $statuses[$membership->id])));
        $held = [];
        foreach ($this->holds->heldAmong(array_map(static fn (Membership $membership): array => ['membership' => $membership, 'onDay' => $today], $renewing)) as $position => $reasons) {
            $held[$renewing[$position]->id] = $reasons;
        }

        $views = [];
        foreach ($memberships as $membership) {
            $household = $membership->household_id === null ? null : $membership->household;
            $household = $household instanceof Household ? $household : null;
            /** @var Person $holder */
            $holder = $people[$answeredAs[$membership->id]];
            $plan = $plans[$membership->id];
            /** @var ?Person $assigner */
            $assigner = $membership->assigned_by_person_id === null ? null : $people[$membership->assigned_by_person_id];
            $assigningKey = $membership->assigned_by_integration_key_id === null ? null : ($assigningKeys[$membership->assigned_by_integration_key_id] ?? null);
            $views[] = new MembershipView(
                $membership,
                $holder,
                $plan,
                $household?->publicId(),
                $assigner?->publicId(),
                $details[$membership->id],
                $statuses[$membership->id],
                $brought[$membership->id] ?? null,
                $held[$membership->id] ?? [],
                $waitingViews[$membership->id] ?? null,
                $onPlans[$membership->id]['people'],
                $onPlans[$membership->id]['invitations'],
                $assigningKey,
                $extensions[$membership->id] ?? null,
                isset($byInvoice[$membership->public_id]),
                $freeMonthsLeft[$membership->id] ?? 0,
                $firstTerms[$membership->id] ?? null,
                self::firstTermProgram($firstTerms[$membership->id] ?? null, $firstTermPrograms),
            );
        }

        return $views;
    }

    /**
     * The program a waiting first term starts after, as the answer names it; null where none waits, or the plan
     * names no program now.
     *
     * @param  ?WaitingFirstTerm  $waiting  The first term that waits; null for none.
     * @param  array<int, Reference>  $programs  The programs named, by row key.
     */
    private static function firstTermProgram(?WaitingFirstTerm $waiting, array $programs): ?Reference
    {
        return $waiting?->programKey === null ? null : ($programs[$waiting->programKey] ?? null);
    }

    /**
     * Whether the billing schedule renews a membership by itself, so that a hold on its renewal is asked:
     * billed here, neither sponsored nor canceled, and not ended.
     *
     * @param  Membership  $membership  The membership.
     * @param  MembershipStatus  $standing  Its standing now.
     */
    private function renews(Membership $membership, MembershipStatus $standing): bool
    {
        return $membership->billed_by === MembershipBiller::Here && ! $membership->isSponsored() && $membership->canceled_at === null && $standing !== MembershipStatus::Ended;
    }

    /**
     * One page of every membership, filtered, with standing derived as it is read, and kept to the
     * holders asked for before the page is cut, so its pages and cursors count nobody else. A membership
     * is read by its own permission, and its holder is a reference (SEC-10), so the list of memberships
     * asks for every holder.
     *
     * @param  MembershipFilter  $filter  The filters and the order.
     * @param  PageRequest  $page  The page asked for.
     * @param  ?list<Person>  $shownHolders  The only people a row may be answered as, its holder or a household's payer; null for every one.
     * @return Page<MembershipView>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(MembershipFilter $filter, PageRequest $page, ?array $shownHolders = null): Page|Refusal
    {
        return $this->viewPage($this->listed($filter, $shownHolders), $page);
    }

    /**
     * Where a membership stands in the list a filter keeps (docs/design.md ADM-1, R526): the memberships
     * on either side, its place and the total, kept to the holders asked for, as a page is.
     * It is placed by its own days of the order whether or not the filter keeps it now. Each neighbor is
     * answered with its holder, as a row of the list names it.
     *
     * @param  MembershipFilter  $filter  The filters and the order.
     * @param  Membership  $membership  The membership.
     * @param  ?list<Person>  $shownHolders  The holders it keeps to, as {@see Page()} takes them; null for every one.
     * @return Neighbors<MembershipView>
     */
    public function neighbors(MembershipFilter $filter, Membership $membership, ?array $shownHolders = null): Neighbors
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = $this->listed($filter, $shownHolders);
        $row = Membership::query()->fromSub($this->ordered()->where('memberships.id', $membership->id), 'memberships')->firstOrFail();
        $placed = $this->pager->neighbors($query, $row);
        /** @var list<Membership> $beside */
        $beside = array_values(array_filter([$placed->previous, $placed->next], static fn (mixed $row): bool => $row instanceof Membership));
        $views = [];
        foreach ($this->views($beside) as $view) {
            $views[$view->membership->id] = $view;
        }

        return $placed->map(static fn (mixed $row): MembershipView => $views[$row instanceof Membership ? $row->id : 0]);
    }

    /**
     * The query of the memberships a list by a filter gives, as {@see listQuery()} orders it, its standing
     * a condition too: standing is asked of every membership the rest of the filter keeps that the
     * standing could hold for, {@see StatusCandidates::BATCH} at a time in row-key order, and the row
     * keys of those that stand so now are the condition.
     *
     * @param  MembershipFilter  $filter  The filters and the order.
     * @param  ?list<Person>  $shownHolders  The holders it keeps to; null for every one.
     * @return Builder<Membership>
     */
    private function listed(MembershipFilter $filter, ?array $shownHolders): Builder
    {
        $query = $this->listQuery($filter, $shownHolders);
        $standing = $filter->status;
        if ($standing === null) {
            return $query;
        }
        $now = $this->days->now();
        $candidates = (clone $query)->reorder()->whereIn('id', $this->candidates->memberships($standing, $now)->select('id'));
        $kept = [];
        $after = 0;
        do {
            /** @var list<Membership> $batch */
            $batch = array_values((clone $candidates)->where('id', '>', $after)->orderBy('id')->limit(StatusCandidates::BATCH)->get()->all());
            if ($batch === []) {
                break;
            }
            $after = $batch[count($batch) - 1]->id;
            foreach ($this->statuses->getMembershipStatusesAt($batch, $now) as $key => $statusNow) {
                if ($statusNow === $standing) {
                    $kept[] = $key;
                }
            }
        } while (count($batch) === StatusCandidates::BATCH);

        return $query->whereRaw('id = any(?::bigint[])', ['{'.implode(',', $kept).'}']);
    }

    /**
     * The query of every membership a filter keeps, but for its standing, kept to the holders asked for and
     * ordered by the filter's order and then by row key, so the order is total. The
     * memberships' report reads its rows through it (docs/design.md REP-3), so a view of the list keeps
     * to what the list does.
     *
     * @param  MembershipFilter  $filter  The filters and the order.
     * @param  ?list<Person>  $shownHolders  The holders it keeps to; null for every one.
     * @return Builder<Membership>
     */
    public function listQuery(MembershipFilter $filter, ?array $shownHolders): Builder
    {
        $inner = $this->ordered();
        if ($shownHolders !== null) {
            // The person a row is answered as: its holder, or for a household's membership the household's
            // payer now (R207), so the row is kept to the person it names.
            $shown = array_map(static fn (Person $person): int => $person->id, $shownHolders);
            $inner->where(static function (Builder $named) use ($shown): void {
                $named->where(static fn (Builder $own): Builder => $own->whereNull('memberships.household_id')->whereIn('memberships.person_id', $shown))
                    ->orWhereIn('memberships.household_id', Household::query()->select('id')->whereIn('payer_person_id', $shown));
            });
        }
        if ($filter->planId !== null) {
            $this->plans->whereOnPlan($inner, Plan::query()->select('id')->where('public_id', $filter->planId), $this->days->today());
        }
        if ($filter->householdId !== null) {
            $inner->whereIn('memberships.household_id', Household::query()->select('id')->where('public_id', $filter->householdId));
        }
        $query = Membership::query()->fromSub($inner, 'memberships');
        $sort = $filter->sort;
        $direction = $sort === null || $sort->isDescending() ? 'desc' : 'asc';
        if ($sort !== null) {
            $query->orderBy($sort->column(), $direction);
        }

        return $query->orderBy('id', $direction);
    }

    /**
     * One page of the memberships a person holds or has held, the newest first: each membership of one
     * person they hold, and each that covers a household they have a place in now. A household's
     * membership belongs to the household (R207): it is listed for each person in it now, and for nobody
     * who has left it, its first holder included, and each row is its payer's record (PRM-15), so the
     * others in it read it through their relationship to the payer, as any record of the payer's.
     *
     * @param  Person  $person  The person.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<MembershipView>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function pageForPerson(Person $person, PageRequest $page): Page|Refusal
    {
        $households = $this->households->getHouseholdKeysOnDate([$person->id], $this->days->today())[$person->id] ?? [];
        $query = Membership::query()->where(static function (Builder $query) use ($person, $households): void {
            $query->where(static fn (Builder $own): Builder => $own->where('person_id', $person->id)->whereNull('household_id'));
            if ($households !== []) {
                $query->orWhereIn('household_id', $households);
            }
        })->orderByDesc('id');

        return $this->viewPage($query, $page);
    }

    /**
     * The memberships that cover a person and have not ended, as holder or through their household, the
     * newest first, with each one's standing derived as it is read (MEM-6): what is in force at one time,
     * which the rules keep to a few, read in the same few statements however many a person ever held. A
     * membership past its end day is not read at all.
     *
     * @param  Person  $person  The person.
     * @return list<MembershipView>
     */
    public function notEndedFor(Person $person): array
    {
        $today = $this->days->today();
        $households = $this->households->getHouseholdKeysOnDate([$person->id], $today)[$person->id] ?? [];
        $memberships = Membership::query()->where(static function (Builder $query) use ($person, $households): void {
            $query->where(static fn (Builder $own): Builder => $own->where('person_id', $person->id)->whereNull('household_id'));
            if ($households !== []) {
                $query->orWhereIn('household_id', $households);
            }
        })->where(static fn (Builder $query): Builder => $query->whereNull('ends_on')->orWhere('ends_on', '>=', $today))->orderByDesc('id')->get()->all();

        return array_values(array_filter($this->views(array_values($memberships)), static fn (MembershipView $view): bool => $view->status !== MembershipStatus::Ended));
    }

    /**
     * One page of a query of memberships, each answered with its standing now.
     *
     * @param  Builder<Membership>  $query  The query, filtered and ordered by columns that end in `id`.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<MembershipView>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    private function viewPage(Builder $query, PageRequest $page): Page|Refusal
    {
        /** @var Builder<Model> $any The pager takes any model's query. */
        $any = $query;
        $read = $this->pager->page($any, $page);
        if ($read instanceof Refusal) {
            return $read;
        }
        /** @var list<Membership> $rows */
        $rows = $read->items;

        return $read->withItems($this->views($rows));
    }

    /**
     * Every membership with the two days a list can be ordered by, derived from its spans: the last day
     * paid for, each span read by its latest correction and none past the membership's end, and the
     * first day, each the last day of all where it has none or no end, as {@see MembershipDetails} reads
     * them.
     *
     * @return Builder<Membership>
     */
    private function ordered(): Builder
    {
        // While the corrections' migration is pending a span is ordered by its own day.
        $end = $this->corrections->available() ? self::SPAN_END : 'spans.paid_through';

        return Membership::query()->select('memberships.*')
            ->selectRaw('coalesce(case when exists (select 1 from membership_periods spans where spans.membership_id = memberships.id) then least((select case when bool_or('.$end.' is null) then null else max('.$end.') end from membership_periods spans where spans.membership_id = memberships.id), memberships.ends_on) end, ?::date) as paid_through_order', [self::LAST_DAY])
            ->selectRaw('coalesce((select min(spans.starts_on) from membership_periods spans where spans.membership_id = memberships.id), ?::date) as started_on_order', [self::LAST_DAY]);
    }

    /**
     * The people who stand behind an act, beside the person it is about, for {@see UnmergedPeople::hold()}:
     * the person who acts, and nobody for an integration key or the system.
     *
     * @param  ActedBy  $by  Who acts.
     * @return list<Person>
     */
    private static function acting(ActedBy $by): array
    {
        return $by->person === null ? [] : [$by->person];
    }

    /**
     * Write a membership's row.
     *
     * @param  Person  $holder  Who holds it.
     * @param  Plan  $plan  The plan.
     * @param  Person  $payer  Who pays.
     * @param  ?Household  $household  The household it covers.
     * @param  MembershipBiller  $billedBy  Who bills it.
     * @param  ?string  $endsOn  Its last day.
     * @param  array<string, mixed>  $assignment  The assignment's columns, where it is one.
     */
    private function save(Person $holder, Plan $plan, Person $payer, ?Household $household, MembershipBiller $billedBy, ?string $endsOn, array $assignment = []): Membership
    {
        $membership = new Membership([
            'person_id' => $holder->id,
            'plan_id' => $plan->id,
            'payer_person_id' => $payer->id,
            'household_id' => $household?->id,
            'billed_by' => $billedBy,
            'biller_since' => $this->days->today(),
            'ends_on' => $endsOn,
            'canceled_at' => null,
            'assignment_reason' => null,
            'assigned_by_person_id' => null,
            'end_reason' => null,
            ...$assignment,
        ]);
        $membership->save();

        return $membership;
    }

    /**
     * The writer a write is made as: the import for any write an import run makes, whatever writer the
     * caller named, since the actor's origin and not the caller says what writes (MIG-25).
     *
     * @param  MembershipWriter  $named  The writer the caller named.
     *
     * @throws \LogicException When a writer outside an import run claims to be the import.
     */
    private function writerOf(MembershipWriter $named): MembershipWriter
    {
        $fromImport = $this->actors->current()?->origin === ActorOrigin::Import;
        if ($named === MembershipWriter::Import && ! $fromImport) {
            throw new \LogicException('Only an import run writes as the import.');
        }

        return $fromImport ? MembershipWriter::Import : $named;
    }

    /**
     * The biller guard (MIG-14, MIG-25): whether a writer may write a membership's dates. While the
     * import source bills it only the import does, and an admin's settlement of a record the source no
     * longer gives; while this system bills it neither ever does.
     *
     * @param  Membership  $membership  The membership as stored, read under a lock in the write's transaction.
     * @param  MembershipWriter  $writer  What writes, as {@see writerOf()} decided it.
     * @return ?Refusal A refusal with code `inChargeElsewhere`; null when the writer may.
     */
    private function guard(Membership $membership, MembershipWriter $writer): ?Refusal
    {
        $sourceWriter = $writer === MembershipWriter::Import || $writer === MembershipWriter::Settlement;
        if ($membership->isInChargeElsewhere()) {
            return $sourceWriter ? null : $this->inChargeElsewhere(false);
        }

        return $sourceWriter ? $this->inChargeElsewhere(true) : null;
    }

    /**
     * A membership's row as stored, read under a shared lock until the transaction ends, so who bills
     * it cannot change under the write.
     *
     * @param  Membership  $membership  The membership as the caller holds it.
     */
    private function shared(Membership $membership): Membership
    {
        return Membership::query()->whereKey($membership->id)->sharedLock()->firstOrFail();
    }

    /**
     * A plan's row as stored, read under a shared lock until the transaction ends, so a change of how
     * many people it covers waits for the write that reads it.
     *
     * @param  Plan  $plan  The plan as the caller holds it.
     */
    private function sharedPlan(Plan $plan): Plan
    {
        return Plan::query()->whereKey($plan->id)->sharedLock()->firstOrFail();
    }

    /**
     * The refusal of the biller guard.
     *
     * @param  bool  $toImport  Whether the import is refused, a membership this system is in charge of.
     */
    private function inChargeElsewhere(bool $toImport): Refusal
    {
        return $toImport
            ? new Refusal(RefusalCode::InChargeElsewhere, 'This system is in charge of this membership, so the import does not write it.', 'The import writes only a membership the import source bills (MIG-25).')
            : new Refusal(RefusalCode::InChargeElsewhere, 'You can\'t change this membership here yet. It is still billed in the old member system.', 'While the import source bills a membership its dates are written only by the import (MIG-14, MIG-25).');
    }

    /**
     * Why a household cannot be covered by a membership on a plan, if it cannot.
     *
     * @param  Plan  $plan  The plan.
     * @param  ?Household  $household  The household, or null for none.
     * @param  Person  $holder  Who holds the membership.
     */
    private function householdRefusal(Plan $plan, ?Household $household, Person $holder): ?Refusal
    {
        if ($household === null) {
            return null;
        }
        $people = $this->households->getPeople($household);
        $ids = array_map(static fn (Person $person): int => $person->id, $people);
        if (! $plan->isFamilyPlan() || count($people) > $plan->people_covered || ! in_array($holder->id, $ids, true)) {
            $counts = 'The plan covers '.$plan->people_covered.' and the household has '.count($people).'.';

            return new Refusal(RefusalCode::StillDependedOn, 'This plan cannot cover that household. '.$counts, 'A household is covered only by a family plan that covers at least as many people as it holds, and only with the holder one of them. '.$counts);
        }

        return null;
    }
}
