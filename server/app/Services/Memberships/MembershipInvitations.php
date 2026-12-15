<?php

declare(strict_types=1);

namespace App\Services\Memberships;

use App\Contracts\Ledger\ChargesUnderWay;
use App\Contracts\Ledger\RefundsUnderWay;
use App\Contracts\NamedLock;
use App\Contracts\People\HouseholdRepository;
use App\Contracts\People\PersonAges;
use App\Contracts\People\PersonRepository;
use App\Contracts\People\SignInAddressRepository;
use App\Contracts\SettingsReader;
use App\Contracts\SignInPages\SetUpLinks;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerAdjustmentType;
use App\Enums\Memberships\MembershipInvitationResponse;
use App\Enums\Memberships\MembershipInvitationState;
use App\Enums\Memberships\MembershipStatus;
use App\Enums\Memberships\PlanChangeState;
use App\Jobs\Memberships\SendPlanPeopleNotice;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\Ledger\Credit;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\Payment;
use App\Models\Ledger\PaymentAllocation;
use App\Models\Ledger\RefundLine;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipInvitation;
use App\Models\Memberships\MembershipPlanChange;
use App\Models\PaymentReports\RefundOrder;
use App\Models\People\Household;
use App\Models\People\Person;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\LedgerReader;
use App\Services\PaymentReports\RefundOrders;
use App\Services\People\PeopleAnnouncements;
use App\Services\People\UnmergedPeople;
use App\Support\ActedBy;
use App\Support\Api\StandardRefusals;
use App\Support\Audit\RecordGone;
use App\Support\Ledger\LedgerAmounts;
use App\Support\Ledger\PayerNoLongerStands;
use App\Support\Memberships\InvitationAcceptRefused;
use App\Support\Memberships\InvitationView;
use App\Support\Memberships\MembershipView;
use App\Support\Memberships\Money;
use App\Support\Memberships\OwnMembershipEnding;
use App\Support\Memberships\PlanPeopleSettings;
use App\Support\Memberships\PlanPersonAsk;
use App\Support\People\AgeBand;
use App\Support\People\NewPerson;
use App\Support\PublicId;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * Invitations to take a place on a plan that covers more than one person (docs/design.md MEM-2, D271,
 * AGE-1, PRM-10, SEC-16): the one place one is made, sent again, canceled and answered.
 *
 * An adult the payer adds is sent an invitation, which holds a place until it runs out, after the setting
 * `membershipInvitationSeconds` from when it was last sent. Inviting an address that has one waiting, or one
 * run out, sends that one again with a new time. Its link proves the address. Accepting gives the place to the
 * record that signs in with the address, whose address is then confirmed, or else to a new person made from the
 * legal name given, with the address as their confirmed sign-in address and their set-up link asked for. They give their date of birth as they
 * accept, which is written where their record holds none: it is held to the band they were invited in, on the
 * day they were invited (`ageBandMismatch`), and to the date on record (`dateOfBirthConflict`). A person
 * already on a plan is `householdConflict`. A person who pays for a membership of their own that has not
 * ended ends it as they accept (MEM-2, D272): it ends yesterday and the place starts today, so no day is paid
 * twice and none is lost. What is left of its present term from today ({@see PresentTerms::unused()}) is voided
 * off the term's line, which gives it back to them as credit, and as much of that as the payment that paid the
 * term can take is refunded to its method in their own name, in the same act; the rest stays as their credit,
 * which pays what they are invoiced later and never the other payer's plan. Nobody chooses between the two:
 * credit is kept only where the money cannot go back. The read of the invitation says first what accepting
 * ends and gives back, and the accept sends the refund it was shown. A membership an admin gave is not
 * theirs to end, and one the import source bills is ended there. The payer is told of the answer.
 *
 * Every change holds the payer, and the person accepting where one is on file, then the membership's row; an
 * accept then takes the lock of the address as a sign-in address and reads again who signs in with it, so two
 * accepts of one address on two plans take turns and the second finds the person the first made; then the
 * invitation's row. Two answers of one invitation take turns, so it is answered once, and two accepts of the
 * last place on a plan cannot both take it. The order is the one adding a child takes. An accept by a person on
 * file takes the payer's and the person's ledger locks before any of these rows, the ledger's one order
 * ({@see Ledger}), so an accept that ends a membership of the person's own and a change of its plan or a
 * renewal's charge take turns.
 */
final readonly class MembershipInvitations
{
    /** How long an accept waits for another change of the same address, in seconds. */
    private const float LOCK_WAIT_SECONDS = 10.0;

    /** Why a person's own membership ended as they accepted. */
    private const string END_REASON = 'Took a place on another payer\'s plan';

    /** The most characters of the reason a refund's order keeps. */
    private const int MOST_REASON_CHARACTERS = 500;

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction of each change. Its default connection is asked at each call.
     * @param  MembershipService  $memberships  Holds the membership, and the memberships a person pays for.
     * @param  MembershipStatusService  $statuses  Where those stand.
     * @param  PlanPlaces  $places  The places a plan has left, and the announcement of a person put on it.
     * @param  PlanPeopleReader  $reader  An invitation with what its answer names.
     * @param  MembershipPlans  $plans  The plan a membership is on today.
     * @param  HouseholdRepository  $households  The place a person holds, and the one given.
     * @param  PersonRepository  $people  Makes a new person, and writes a date of birth given.
     * @param  SignInAddressRepository  $signIns  Who signs in with the address, and a new person's first address.
     * @param  SetUpLinks  $setUpLinks  Asks for a new person's set-up link.
     * @param  PersonAges  $ages  The bands, and an age on a day.
     * @param  PeopleAnnouncements  $peopleHooks  Announces a person on record put on the plan.
     * @param  SettingsReader  $settings  How long an invitation waits.
     * @param  Dispatcher  $jobs  Pushes the notices.
     * @param  MembershipDays  $days  The moment now.
     * @param  NamedLock  $locks  Holds the address while an accept reads who signs in with it.
     * @param  UnmergedPeople  $standing  Holds a person who came to sign in with the address meanwhile.
     * @param  KeyColumns  $keyColumns  Writes who invited a person.
     * @param  PresentTerms  $terms  What is left of the present term of a membership a person ends as they accept.
     * @param  Ledger  $ledger  Its payers' locks, and the void of what is left of it.
     * @param  LedgerReader  $ledgerReader  What its line comes to.
     * @param  RefundOrders  $refunds  How much of it goes back to the payment method, and its refund's order.
     * @param  ChargesUnderWay  $charges  Whether a charge of the membership is still going through.
     * @param  RefundsUnderWay  $underWay  Whether a refund of its present term is still going through.
     * @param  EndedMembershipColumn  $columns  Whether an invitation keeps the membership an accept ended yet.
     * @param  FirstTerms  $firstTerms  Whether the person's own membership's first term waits for a program.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private MembershipService $memberships,
        private MembershipStatusService $statuses,
        private PlanPlaces $places,
        private PlanPeopleReader $reader,
        private MembershipPlans $plans,
        private HouseholdRepository $households,
        private PersonRepository $people,
        private SignInAddressRepository $signIns,
        private SetUpLinks $setUpLinks,
        private PersonAges $ages,
        private PeopleAnnouncements $peopleHooks,
        private SettingsReader $settings,
        private Dispatcher $jobs,
        private MembershipDays $days,
        private NamedLock $locks,
        private UnmergedPeople $standing,
        private KeyColumns $keyColumns,
        private PresentTerms $terms,
        private Ledger $ledger,
        private LedgerReader $ledgerReader,
        private RefundOrders $refunds,
        private ChargesUnderWay $charges,
        private RefundsUnderWay $underWay,
        private EndedMembershipColumn $columns,
        private FirstTerms $firstTerms,
    ) {}

    /**
     * An invitation by its public id.
     *
     * @param  string  $publicId  The id as it arrived.
     */
    public function find(string $publicId): ?MembershipInvitation
    {
        if (PublicId::fromText($publicId) instanceof Refusal) {
            return null;
        }

        return MembershipInvitation::query()->where('public_id', $publicId)->first();
    }

    /**
     * An invitation with what its answer names. For the invitation's own link, where it waits for its answer,
     * it names the membership of their own that the person who signs in with its address would end by accepting,
     * read now and not under a lock: the accept reads it again under its locks and holds the refund to it.
     *
     * @param  MembershipInvitation  $invitation  The invitation.
     * @param  bool  $forItsLink  Whether the invitation's own link reads it.
     *
     * @throws \LogicException When its membership is not on file.
     */
    public function view(MembershipInvitation $invitation, bool $forItsLink = false): InvitationView
    {
        $membership = Membership::query()->whereKey($invitation->membership_id)->first() ?? throw new \LogicException('An invitation names its membership.');
        $payer = Person::query()->whereKey($membership->personKey())->firstOrFail();
        $view = $this->reader->invitationView($invitation, $membership, $payer, $this->plans->now($membership));
        if (! $forItsLink || $view->state !== MembershipInvitationState::Pending) {
            return $view;
        }
        $holder = $this->signIns->findHolder($invitation->email);
        $own = $holder === null ? null : $this->refusalFor($holder);

        return $own instanceof Membership ? $this->reader->invitationView($invitation, $membership, $payer, $this->plans->now($membership), $this->ending($own, $holder)) : $view;
    }

    /**
     * The invitation of an address to a membership that has not been answered or canceled, run out or not,
     * locked until the transaction ends; null where there is none.
     *
     * @param  Membership  $stored  The membership, under its lock.
     * @param  string  $email  The address, ignoring case.
     */
    public function openFor(Membership $stored, string $email): ?MembershipInvitation
    {
        return MembershipInvitation::query()->where('membership_id', $stored->id)->whereRaw('lower(email) = lower(?)', [$email])
            ->whereNull('accepted_at')->whereNull('declined_at')->whereNull('canceled_at')->lockForUpdate()->first();
    }

    /**
     * Invite an adult, or send the invitation an address has again with a new time, inside the caller's
     * transaction, which holds the membership.
     *
     * @param  Membership  $stored  The membership, under its lock.
     * @param  PlanPersonAsk  $ask  What the payer gave, with an email.
     * @param  ActedBy  $by  Who invites: a person, or an integration key.
     * @param  ?MembershipInvitation  $before  The invitation the address has that was not answered, under its lock.
     *
     * @throws \LogicException When no email was given.
     */
    public function invite(Membership $stored, PlanPersonAsk $ask, ActedBy $by, ?MembershipInvitation $before): MembershipInvitation
    {
        if ($ask->email === null) {
            throw new \LogicException('An invitation goes to an email address.');
        }
        $expires = CarbonImmutable::instance($this->days->now())->utc()->addSeconds($this->settings->integer(PlanPeopleSettings::INVITATION_SECONDS));
        $invitation = $before ?? new MembershipInvitation([
            'membership_id' => $stored->id,
            'email' => trim($ask->email),
            ...$this->keyColumns->columns($by, 'membership_invitations', 'invited'),
            'accepted_at' => null,
            'declined_at' => null,
            'canceled_at' => null,
            'person_id' => null,
        ]);
        $invitation->fill([
            'legal_name' => trim($ask->legalName),
            'age_band' => $ask->ageBand,
            'expires_at' => $expires,
        ]);
        $invitation->save();
        $this->jobs->dispatch(new SendPlanPeopleNotice(PlanPeopleNotices::INVITED, $invitation->public_id, $expires->format(PlanPeopleNotices::MOMENT_FORMAT)));

        return $invitation;
    }

    /**
     * Cancel an invitation that has not been answered. One answered or canceled already is left as it is.
     *
     * @param  MembershipInvitation  $invitation  The invitation the path named.
     * @param  ActedBy  $by  Who cancels it: a person, or an integration key; recorded nowhere but the audit trail.
     * @return true|Refusal A refusal with code `inChargeElsewhere` while the import source bills the membership.
     *
     * @throws RecordGone When the payer or the caller was merged into another person.
     */
    public function cancel(MembershipInvitation $invitation, ActedBy $by): true|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($invitation, $by): true|Refusal {
            $membership = Membership::query()->whereKey($invitation->membership_id)->firstOrFail();
            $held = $this->memberships->heldForPeople($membership, $by->person, false);
            if ($held instanceof Refusal) {
                return $held;
            }
            $stored = MembershipInvitation::query()->whereKey($invitation->id)->lockForUpdate()->firstOrFail();
            if ($stored->accepted_at === null && $stored->declined_at === null && $stored->canceled_at === null) {
                $stored->canceled_at = CarbonImmutable::instance($this->days->now())->utc();
                $stored->save();
            }

            return true;
        });
    }

    /**
     * Accept an invitation.
     *
     * @param  MembershipInvitation  $invitation  The invitation the path named.
     * @param  ?string  $dateOfBirth  The date of birth given, `Y-m-d`; null where none was, which is refused.
     * @param  ?Money  $refundAmount  What the read showed is refunded of the person's own membership that the
     *                                accept ends, an amount of nothing where nothing is; null where none was sent.
     * @return InvitationView|Refusal The invitation as it now stands, naming the membership of their own the
     *                                accept ended; or a refusal with code `linkRefused` for one answered,
     *                                canceled or run out; `invalidArgument` for no date of birth, or a
     *                                refund that is missing, not what accepting refunds now, or sent where
     *                                nothing ends; `ageBandMismatch`; `dateOfBirthConflict`;
     *                                `householdConflict`; `alreadyMember` for a membership of their own an admin
     *                                gave; `householdFull`; `membershipEnded` or `inChargeElsewhere`, of the
     *                                plan's membership or of their own; `paymentUnderWay` while a charge of
     *                                their own is going through; `refundUnderWay` while a refund of its present
     *                                term is; or what the refunds part refuses (`refundTooLarge`,
     *                                `paymentDisputed`, `partRefundNotOffered`, `pluginNotOffered`, `notFound`).
     *                                Nothing is written where it refuses.
     *
     * @throws RecordGone When the payer or the person accepting was merged into another.
     * @throws \RuntimeException When another change holds the address for longer than the wait.
     */
    public function acceptInvitation(MembershipInvitation $invitation, ?string $dateOfBirth, ?Money $refundAmount = null): InvitationView|Refusal
    {
        if ($dateOfBirth === null) {
            return StandardRefusals::invalidArgument(['dateOfBirth' => 'Give your date of birth to accept.'], 'An adult gives their date of birth as they accept (MEM-2, AGE-1).');
        }

        try {
            return $this->connections->connection()->transaction(fn (): InvitationView|Refusal => $this->responding($invitation, MembershipInvitationResponse::Accepted, $dateOfBirth, $refundAmount));
        } catch (InvitationAcceptRefused $refused) {
            return $refused->refusal;
        }
    }

    /**
     * Decline an invitation: it is answered, the payer is told, and nothing else is written.
     *
     * @param  MembershipInvitation  $invitation  The invitation the path named.
     * @return InvitationView|Refusal The invitation as it now stands; or a refusal with code `linkRefused` for
     *                                one answered, canceled or run out, or what holding the membership refuses
     *                                (`membershipEnded`, `inChargeElsewhere`). Nothing is written where it
     *                                refuses.
     *
     * @throws RecordGone When the payer was merged into another.
     */
    public function declineInvitation(MembershipInvitation $invitation): InvitationView|Refusal
    {
        return $this->connections->connection()->transaction(fn (): InvitationView|Refusal => $this->responding($invitation, MembershipInvitationResponse::Declined, '', null));
    }

    /**
     * Answer an invitation inside the transaction {@see respond()} opens.
     *
     * @param  MembershipInvitation  $invitation  The invitation the path named.
     * @param  MembershipInvitationResponse  $response  The answer.
     * @param  string  $dateOfBirth  The date of birth given, `Y-m-d`, for an accept.
     * @param  ?Money  $refundAmount  What the read showed is refunded, as sent.
     *
     * @throws InvitationAcceptRefused Where an accept that ends the person's own membership is refused once it
     *                                 has begun to write, so every write of it is undone.
     */
    private function responding(MembershipInvitation $invitation, MembershipInvitationResponse $response, string $dateOfBirth, ?Money $refundAmount): InvitationView|Refusal
    {
        $accepts = $response === MembershipInvitationResponse::Accepted;
        $accepting = $accepts ? $this->signIns->findHolder($invitation->email) : null;
        $membership = Membership::query()->whereKey($invitation->membership_id)->firstOrFail();
        if ($accepting !== null) {
            // The payer and the person accepting are both written about, an accept that ends the person's own
            // membership as its holder. Their ledger locks are taken first, the ledger's one order; then each
            // row is held as one changed is, in the order of their keys, so two accepts at once never wait on
            // each other's hold of the other.
            $this->holdBoth($membership, $accepting);
        }
        $held = $this->memberships->heldForPeople($membership, $accepting, $accepts);
        if ($held instanceof Refusal) {
            return $held;
        }
        [$stored] = $held;
        if ($accepts) {
            $accepting = $this->holderUnderLock($invitation->email, $accepting);
        }
        $locked = MembershipInvitation::query()->whereKey($invitation->id)->lockForUpdate()->firstOrFail();
        if ($accepts && $accepting !== null && $locked->accepted_at !== null && $locked->person_id === $accepting->id) {
            // The same accept sent again, as after an answer lost on its way: what it answered, and nothing written.
            return $this->acceptedView($locked, $accepting);
        }
        if ($locked->stateAt($this->days->now()) !== MembershipInvitationState::Pending) {
            return new Refusal(RefusalCode::LinkRefused, 'This invitation was answered or canceled, or it has run out. Ask the person who invited you to send it again.', 'An invitation is answered once, while it waits (MEM-2).');
        }
        $now = CarbonImmutable::instance($this->days->now())->utc();
        if (! $accepts) {
            $locked->declined_at = $now;
            $locked->save();
            $this->jobs->dispatch(new SendPlanPeopleNotice(PlanPeopleNotices::DECLINED, $locked->public_id, $locked->public_id));
            $invitation->setRawAttributes($locked->getAttributes(), true);

            return $this->view($locked);
        }
        $accepted = $this->accept($stored, $locked, $dateOfBirth, $accepting, $refundAmount);
        if ($accepted instanceof Refusal) {
            return $accepted;
        }
        [$person, $ended] = $accepted;
        $locked->accepted_at = $now;
        $locked->person_id = $person->id;
        if ($ended !== null) {
            $locked->ended_membership_id = $ended->membership->id;
        }
        $locked->save();
        $this->places->announceJoined($stored, $person);
        $this->jobs->dispatch(new SendPlanPeopleNotice(PlanPeopleNotices::ACCEPTED, $locked->public_id, $locked->public_id));
        $invitation->setRawAttributes($locked->getAttributes(), true);
        $view = $this->view($locked);

        return $ended === null ? $view : new InvitationView($view->invitation, $view->membershipId, $view->payer, $view->plan, $view->state, $ended);
    }

    /**
     * An invitation accepted already, as its accept answered: with the membership of their own it ended, read
     * from the invitation, and what the void of what was left of that membership's present term gave the
     * person back and what of that went back to the payment method, read from the ledger.
     *
     * @param  MembershipInvitation  $invitation  The invitation, accepted.
     * @param  Person  $person  The person who took the place.
     */
    private function acceptedView(MembershipInvitation $invitation, Person $person): InvitationView
    {
        $view = $this->view($invitation);
        $ended = $invitation->ended_membership_id === null ? null : Membership::query()->whereKey($invitation->ended_membership_id)->first();
        if ($ended === null || $ended->ends_on === null || $invitation->accepted_at === null) {
            return $view;
        }
        $plan = $this->plans->on($ended, $ended->ends_on);
        $line = $this->terms->line($ended, $this->days->dayOf($invitation->accepted_at));
        $credits = $line === null ? [] : array_values(Credit::query()->where('given_back_of_line_id', $line->id)->where('payer_person_id', $person->id)->get()->all());
        $creditKeys = array_map(static fn (Credit $credit): int => $credit->id, $credits);
        $unused = array_sum(array_map(static fn (Credit $credit): int => $credit->amount, $credits));
        $refunded = $creditKeys === [] ? 0 : (int) RefundOrder::query()->whereIn('credit_id', $creditKeys)->sum('amount');
        $unusedMoney = new Money($unused, $plan->price_currency);
        $refundedMoney = new Money($refunded, $plan->price_currency);
        $ending = new OwnMembershipEnding($ended, $plan, $unusedMoney, $refundedMoney, $unusedMoney->minus($refundedMoney));

        return new InvitationView($view->invitation, $view->membershipId, $view->payer, $view->plan, $view->state, $ending);
    }

    /**
     * Take the ledger locks of the plan's payer and the person accepting, then hold each as a person written
     * about is held, each in the order of their keys, inside the transaction.
     *
     * @param  Membership  $membership  The plan's membership.
     * @param  Person  $accepting  The person who signs in with the address.
     *
     * @throws RecordGone When either was merged into another person.
     * @throws \RuntimeException When another write holds a ledger lock for longer than the wait.
     */
    private function holdBoth(Membership $membership, Person $accepting): void
    {
        $payer = $this->payerOf($membership);
        $people = [$payer->id => $payer, $accepting->id => $accepting];
        ksort($people);
        $this->ledger->lockLedgersOf([], array_keys($people));
        foreach ($people as $person) {
            $this->standing->hold($person);
        }
    }

    /**
     * Take the locks a write of an invitation takes before it reads it, in the ledger's one order, inside the
     * transaction: the ledger locks of the plan's payer and of the person who signs in with its address, as an
     * accept takes them; then each of those and the person who acts, held as a person written about is held, in
     * the order of their keys; then the membership's row, under which every write of its invitations is made
     * ({@see MembershipService::heldForPeople()}). An accept, a decline and a cancellation then take these again at no cost. What
     * the check of their `If-Match` takes first (docs/design.md API-26).
     *
     * @param  MembershipInvitation  $invitation  The invitation.
     * @param  ?Person  $by  The person who acts; null for none.
     *
     * @throws RecordGone When one of them was merged into another person.
     * @throws \RuntimeException When another write holds a ledger lock for longer than the wait.
     */
    public function holdToChange(MembershipInvitation $invitation, ?Person $by): void
    {
        $membership = Membership::query()->whereKey($invitation->membership_id)->firstOrFail();
        $payer = $this->payerOf($membership);
        $accepting = $this->signIns->findHolder($invitation->email);
        $ledgered = [$payer->id => $payer];
        if ($accepting !== null) {
            $ledgered[$accepting->id] = $accepting;
        }
        ksort($ledgered);
        $this->ledger->lockLedgersOf([], array_keys($ledgered));
        $people = $ledgered;
        if ($by !== null) {
            $people[$by->id] = $by;
        }
        ksort($people);
        foreach ($people as $person) {
            $this->standing->hold($person);
        }
        Membership::query()->whereKey($membership->id)->lockForUpdate()->firstOrFail();
    }

    /**
     * Who pays for a plan now: its household's payer, or its own.
     *
     * @param  Membership  $membership  The plan's membership.
     */
    private function payerOf(Membership $membership): Person
    {
        $household = $membership->household_id === null ? null : Household::query()->whereKey($membership->household_id)->first();

        return $household instanceof Household ? $this->households->getPayer($household) : Person::query()->whereKey($membership->payer_person_id)->firstOrFail();
    }

    /**
     * The person who signs in with an address, read again under the address's lock, which is taken after the
     * people and the membership, as adding a child takes them; one who came to hold it since the first reading,
     * as another accept made them, is held as well.
     *
     * @param  string  $email  The address.
     * @param  ?Person  $read  Who held it at the first reading, held already.
     *
     * @throws \RuntimeException When another change holds the address for longer than the wait.
     * @throws RecordGone When the person now holding it was merged into another.
     */
    private function holderUnderLock(string $email, ?Person $read): ?Person
    {
        if (! $this->locks->acquireForTransaction(SignInAddressRepository::LOCK_PREFIX.mb_strtolower($email), self::LOCK_WAIT_SECONDS, $this->connections->connection())) {
            throw new \RuntimeException('Another change of this address did not finish in time.');
        }
        $holder = $this->signIns->findHolder($email);
        if ($holder !== null && $holder->id !== $read?->id) {
            $this->standing->hold($holder);
        }

        return $holder;
    }

    /**
     * Give the place to the person who accepts, inside the transaction that holds the membership and the
     * invitation, after ending a membership of their own where they pay for one: after every check that refuses
     * and before the place is given.
     *
     * @param  Membership  $stored  The membership, under its lock.
     * @param  MembershipInvitation  $invitation  The invitation, under its lock.
     * @param  string  $dateOfBirth  The date of birth given, `Y-m-d`.
     * @param  ?Person  $accepting  The person who signs in with the address, held; null for none.
     * @param  ?Money  $refundAmount  What the read showed is refunded of their own membership, as sent.
     * @return array{0: Person, 1: ?OwnMembershipEnding}|Refusal The person who took the place, with the
     *                                                           membership of their own that ended and what it gave back.
     *
     * @throws InvitationAcceptRefused Where anything refuses once the person's own membership has begun to end.
     */
    private function accept(Membership $stored, MembershipInvitation $invitation, string $dateOfBirth, ?Person $accepting, ?Money $refundAmount): array|Refusal
    {
        $given = \DateTimeImmutable::createFromFormat('!Y-m-d', $dateOfBirth, new \DateTimeZone('UTC'));
        if ($given === false) {
            return StandardRefusals::invalidArgument(['dateOfBirth' => 'Give your date of birth as a day.']);
        }
        $onRecord = $accepting?->date_of_birth;
        if ($onRecord !== null && $onRecord !== $given->format('Y-m-d')) {
            return new Refusal(RefusalCode::DateOfBirthConflict, 'That date of birth is not the one on your record. Ask an admin to correct it if it is wrong.', 'The date of birth given differs from the one on record (MEM-2, PRM-10).', ['dateOfBirth' => 'Not the date on your record.']);
        }
        $mismatch = $this->bandMismatch($invitation, $given);
        if ($mismatch !== null) {
            return $mismatch;
        }
        $own = $accepting === null ? null : $this->refusalFor($accepting);
        if ($own instanceof Refusal) {
            return $own;
        }
        if ($own === null && $refundAmount !== null) {
            return self::noRefund();
        }
        $household = $this->places->householdOf($stored);
        if ($household === null) {
            throw new \LogicException('An invitation is sent once its membership covers a household.');
        }
        if ($this->places->left($stored, $household, false) < 1) {
            return $this->places->full();
        }
        // The place names whoever sent the invitation, a person or an integration key.
        $inviter = $invitation->invited_by_integration_key_id === null
            ? ActedBy::person(Person::query()->whereKey($invitation->invited_by_person_id)->firstOrFail())
            : ActedBy::key(IntegrationKey::query()->whereKey($invitation->invited_by_integration_key_id)->firstOrFail());
        $ended = $own === null ? null : $this->endOwn($own, $accepting, $refundAmount);
        $person = $accepting ?? $this->newPerson($invitation, $given);
        $placed = $this->households->addToPlan($household, $person, $invitation->age_band, $inviter);
        if ($placed instanceof Refusal) {
            if ($ended !== null) {
                throw new InvitationAcceptRefused($placed);
            }

            return $placed;
        }
        if ($accepting === null) {
            $this->households->noteLinkAsked($household, $person);
            $this->setUpLinks->send($person);
        } else {
            // The invitation's link proved the address, as it does for a new person.
            $this->signIns->confirm($person, $invitation->email);
            if ($onRecord === null) {
                $this->people->setDateOfBirth($person, $given);
            }
            $this->peopleHooks->updated($person, ['householdId']);
        }

        return [$person, $ended];
    }

    /**
     * End the membership of their own that a person pays for as they accept a place (MEM-2, PAY-38, PAY-41),
     * inside the accept's transaction: under the membership's row and the person's ledger lock, it is refused
     * while a charge of it or a refund of its present term is going through, and where the refund sent is not
     * what would go back now; then it ends yesterday, and what is left of its present term is voided off the
     * term's line as the system, which gives it back as credit to each that paid the line, the newest first
     * (PAY-5). Each credit of the person's that came from a payment goes back to that payment's method as far
     * as the method can take it, ordered and confirmed at once in the person's own name and paying out that
     * credit, as a move down made now pays out its own. What a method cannot take stays as their credit, and a
     * refund the payment company fails leaves the credit to spend.
     *
     * @param  Membership  $own  Their membership, which nothing refuses as theirs to end.
     * @param  Person  $person  The person, held.
     * @param  ?Money  $refundAmount  What the read showed is refunded, as sent.
     *
     * @throws InvitationAcceptRefused Where anything refuses, so every write of the accept is undone.
     */
    private function endOwn(Membership $own, Person $person, ?Money $refundAmount): OwnMembershipEnding
    {
        $today = $this->days->today();
        $stored = Membership::query()->whereKey($own->id)->lockForUpdate()->firstOrFail();

        try {
            $this->ledger->lockPayersOf($this->terms->linesHolding($stored, $today), [$person->id]);
        } catch (PayerNoLongerStands) {
            throw new InvitationAcceptRefused(StandardRefusals::notFound());
        }
        if ($this->paymentUnderWay($stored)) {
            throw new InvitationAcceptRefused(new Refusal(
                RefusalCode::PaymentUnderWay,
                'A payment of your membership is still going through, so you can\'t take this place yet. Try again once it has.',
                'A charge of the person\'s own membership, or of a change of its plan, is not settled; what it pays could not be given back with the rest (MEM-2).',
            ));
        }
        $line = $this->terms->line($stored, $today);
        if ($line !== null && $this->underWay->getHeld($line) > 0) {
            throw new InvitationAcceptRefused(new Refusal(
                RefusalCode::RefundUnderWay,
                'A refund of your membership\'s present term is still going through, so you can\'t take this place yet. Try again once it has.',
                'What is left of the present term is worked from its line, which a refund under way may give back (R645, MEM-2).',
            ));
        }
        $ending = $this->ending($stored, $person);
        if ($refundAmount === null || $refundAmount->amount !== $ending->refundAmount->amount || $refundAmount->currency !== $ending->refundAmount->currency) {
            $words = LedgerAmounts::words($ending->refundAmount);

            throw new InvitationAcceptRefused(StandardRefusals::invalidArgument(['refundAmount' => "The refund is now {$words}. Review it again."], 'refundAmount is not what accepting refunds now of the person\'s own membership, as the invitation\'s read answers it (MEM-2, PAY-41).'));
        }
        $ended = $this->memberships->end($stored, null, self::END_REASON, ActedBy::person($person));
        if ($ended instanceof Refusal) {
            throw new InvitationAcceptRefused($ended);
        }
        $unused = $ending->unused;
        if ($unused === null) {
            return $ending;
        }
        $credits = $this->voidUnused($unused->line, $unused->amount->amount, $person);
        $reason = mb_substr(self::END_REASON.": what was left of {$ending->plan->name} refunded", 0, self::MOST_REASON_CHARACTERS);
        foreach ($ending->refunds as ['payment' => $payment, 'amount' => $amount]) {
            $credit = $credits[$payment->id] ?? null;
            if ($credit === null || $credit->amount < $amount) {
                throw new InvitationAcceptRefused(new Refusal(RefusalCode::RefundTooLarge, 'That is more than is left of the payment to refund.', 'The void of what was left of the term gave less back of this payment than its refund.'));
            }
            $order = $this->refunds->order($payment, new Money($amount, $ending->refundAmount->currency), null, $reason, ActedBy::person($person), false, $credit);
            if ($order instanceof Refusal) {
                throw new InvitationAcceptRefused($order);
            }
            $confirmed = $this->refunds->confirm($order, ActedBy::person($person));
            if ($confirmed instanceof Refusal) {
                throw new InvitationAcceptRefused($confirmed);
            }
        }

        return $ending;
    }

    /**
     * Void what is left of the present term off its line, as the system (PAY-5): by as much as leaves the
     * line charging what was paid of it less what is left, so the void gives exactly that back as credit,
     * a term half refunded already included. Answers the credits it gave the person from a payment, by the
     * payment's row key.
     *
     * @param  InvoiceLine  $line  The present term's line.
     * @param  int  $unused  What is left, tax included, above nothing.
     * @param  Person  $person  The person.
     * @return array<int, Credit>
     *
     * @throws InvitationAcceptRefused Where the ledger refuses the void.
     */
    private function voidUnused(InvoiceLine $line, int $unused, Person $person): array
    {
        $figures = $this->ledgerReader->figures([$line->id])[$line->id];
        $amount = $unused + $figures->charged() - ($figures->paid - $figures->refunded);
        $before = (int) Credit::query()->where('given_back_of_line_id', $line->id)->max('id');
        if ($amount > 0) {
            $voided = $this->ledger->adjust(Invoice::query()->whereKey($line->invoice_id)->firstOrFail(), $line, LedgerAdjustmentType::Void, $amount, self::END_REASON.': the unused days of the term', ActedBy::system());
            if ($voided instanceof Refusal) {
                throw new InvitationAcceptRefused($voided);
            }
        }
        $given = [];
        foreach (Credit::query()->where('given_back_of_line_id', $line->id)->where('id', '>', $before)->where('payer_person_id', $person->id)->whereNotNull('from_payment_id')->orderBy('id')->get() as $credit) {
            $given[(int) $credit->from_payment_id] = $credit;
        }

        return $given;
    }

    /**
     * What a void of an amount of a line gives back of each payment that paid it, by the payment's row key,
     * and what it gives a person back as credit from anything else that paid it, worked out before it is
     * written, as the ledger's void gives it back: each that paid the line, a payment, a credit spent or a
     * line that gives back, takes what it paid of the line less what was given back of it and refunded of it
     * already, the newest to pay first, until the amount is given back. Credit spent goes back to whose
     * credit it was, and a line that gives back to the payer the line's invoice was raised for. Read under
     * the ledger locks of the line's payers to be relied on.
     *
     * @param  InvoiceLine  $line  The line.
     * @param  int  $amount  What the void gives back.
     * @param  Person  $person  The person whose credit from anything but a payment is counted.
     * @return array{0: array<int, int>, 1: int} What goes back of each payment, and the person's credit from the rest.
     */
    private function givenBackOf(InvoiceLine $line, int $amount, Person $person): array
    {
        $left = [];
        $newest = [];
        $allocations = PaymentAllocation::query()->where('invoice_line_id', $line->id)->orderBy('id')->get();
        $creditPayers = Credit::query()->whereIn('id', $allocations->pluck('credit_id')->filter()->all())->pluck('payer_person_id', 'id')->all();
        foreach ($allocations as $allocation) {
            $source = self::sourceOf($allocation->payment_id, $allocation->from_line_id, $allocation->credit_id === null ? null : (int) ($creditPayers[$allocation->credit_id] ?? 0));
            $left[$source] = ($left[$source] ?? 0) + $allocation->amount;
            $newest[$source] = $allocation->id;
        }
        foreach (Credit::query()->where('given_back_of_line_id', $line->id)->get() as $credit) {
            $source = self::sourceOf($credit->from_payment_id, $credit->from_line_id, $credit->payer_person_id);
            $left[$source] = ($left[$source] ?? 0) - $credit->amount;
        }
        foreach (RefundLine::query()->where('refund_lines.invoice_line_id', $line->id)->join('refunds', 'refunds.id', '=', 'refund_lines.refund_id')
            ->selectRaw('refunds.payment_id, sum(refund_lines.amount) as amount')->groupBy('refunds.payment_id')->get() as $refunded) {
            $source = self::sourceOf((int) $refunded->getAttribute('payment_id'), null, null);
            $left[$source] = ($left[$source] ?? 0) - (int) $refunded->getAttribute('amount');
        }
        arsort($newest);
        $shares = [];
        $otherCredit = 0;
        $invoicePayer = (int) Invoice::query()->whereKey($line->invoice_id)->value('payer_person_id');
        foreach (array_keys($newest) as $source) {
            $part = min($amount, max(0, $left[$source] ?? 0));
            if ($part <= 0) {
                continue;
            }
            if (str_starts_with($source, 'payment:')) {
                $shares[(int) substr($source, strlen('payment:'))] = $part;
            } elseif ($source === "credit:{$person->id}" || (str_starts_with($source, 'line:') && $invoicePayer === $person->id)) {
                $otherCredit += $part;
            }
            $amount -= $part;
            if ($amount <= 0) {
                break;
            }
        }

        return [$shares, $otherCredit];
    }

    /**
     * The key of what paid part of a line: a payment, a line that gives back, or the credit of one payer.
     *
     * @param  ?int  $paymentKey  The payment's row key, where a payment paid it.
     * @param  ?int  $lineKey  The row key of the line that gives back, where one paid it.
     * @param  ?int  $creditPayerKey  The row key of the payer whose credit paid it, where credit did.
     */
    private static function sourceOf(?int $paymentKey, ?int $lineKey, ?int $creditPayerKey): string
    {
        return match (true) {
            $paymentKey !== null => "payment:{$paymentKey}",
            $lineKey !== null => "line:{$lineKey}",
            default => 'credit:'.($creditPayerKey ?? 0),
        };
    }

    /**
     * Whether a charge of a membership is not yet settled: one that pays any of its term's lines, or a change
     * of its plan waiting on its charge. Read under the holder's ledger lock to be relied on.
     *
     * @param  Membership  $membership  The membership.
     */
    private function paymentUnderWay(Membership $membership): bool
    {
        $lines = array_values(InvoiceLine::query()->where('type', InvoiceLineType::MembershipTerm->value)->where('for_record', $membership->public_id)->get()->all());

        return $this->charges->hasChargeForAny($lines) || MembershipPlanChange::query()->where('membership_id', $membership->id)->where('state', PlanChangeState::Pending->value)->exists();
    }

    /**
     * What ending a membership of a person's own gives back today: what is left of its present term, what of
     * that the void gives back of each of the person's payments that paid the term ({@see givenBackOf()}), how
     * much of each that payment's method can take back ({@see RefundOrders::backThrough()}), and the person's
     * credit: what of each of their payments its method cannot take, with what the void gives them back of
     * anything else that paid the term. Read under the person's ledger lock to be relied on.
     *
     * @param  Membership  $membership  The membership.
     * @param  Person  $person  The person who pays for it.
     */
    private function ending(Membership $membership, Person $person): OwnMembershipEnding
    {
        $today = $this->days->today();
        $plan = $this->plans->on($membership, $today);
        $unused = $this->terms->unused($membership, $today);
        $refunds = [];
        [$shares, $credit] = $unused === null ? [[], 0] : $this->givenBackOf($unused->line, $unused->amount->amount, $person);
        foreach (Payment::query()->whereKey(array_keys($shares))->where('payer_person_id', $person->id)->orderByDesc('id')->get() as $payment) {
            $back = $this->refunds->backThrough($payment, $shares[$payment->id]);
            $credit += $shares[$payment->id] - $back;
            if ($back > 0) {
                $refunds[] = ['payment' => $payment, 'amount' => $back];
            }
        }

        return new OwnMembershipEnding(
            $membership,
            $plan,
            $unused === null ? new Money(0, $plan->price_currency) : $unused->amount,
            new Money(array_sum(array_column($refunds, 'amount')), $plan->price_currency),
            new Money($credit, $plan->price_currency),
            $unused,
            $refunds,
        );
    }

    /**
     * A new person made from the legal name given, with the address as their confirmed sign-in address and the
     * one messages go to: the invitation's link proved it.
     *
     * @param  MembershipInvitation  $invitation  The invitation.
     * @param  \DateTimeImmutable  $dateOfBirth  The date of birth given.
     */
    private function newPerson(MembershipInvitation $invitation, \DateTimeImmutable $dateOfBirth): Person
    {
        $person = $this->people->create(new NewPerson($invitation->legal_name, $dateOfBirth, $invitation->email, emailConfirmed: true));
        $this->signIns->setFirstAddress($person, $invitation->email);
        $this->signIns->confirm($person, $invitation->email);

        return $person;
    }

    /**
     * The refusal for a date of birth outside the band the person was invited in, on the day they were.
     *
     * @param  MembershipInvitation  $invitation  The invitation.
     * @param  \DateTimeImmutable  $dateOfBirth  The date of birth.
     */
    private function bandMismatch(MembershipInvitation $invitation, \DateTimeImmutable $dateOfBirth): ?Refusal
    {
        $bands = array_values(array_filter($this->ages->listBands(), static fn (AgeBand $band): bool => $band->from === $invitation->age_band));
        $band = $bands[0] ?? new AgeBand($invitation->age_band, null);
        $age = $this->ages->getAgeOnDate(new Person(['date_of_birth' => $dateOfBirth->format('Y-m-d')]), $invitation->created_at);
        if ($age !== null && $band->contains($age)) {
            return null;
        }

        return new Refusal(RefusalCode::AgeBandMismatch, 'That date of birth is not in the age group you were invited in. Ask the person who invited you to invite you again in the right age group.', 'The age on the day of the invitation falls outside its age band (MEM-2, D271).', ['dateOfBirth' => 'Not in the age group you were invited in.']);
    }

    /**
     * Why a person on file does not take a place, or the membership of their own that taking it ends: one in a
     * household already is refused, and of a membership they pay for themselves that has not ended, one an
     * admin gave is theirs to keep until an admin ends it, and one the import source bills is ended there.
     * Null where they pay for none.
     *
     * @param  Person  $person  The person.
     */
    private function refusalFor(Person $person): Membership|Refusal|null
    {
        if ($this->households->findMember($person) !== null) {
            return new Refusal(RefusalCode::HouseholdConflict, 'You are already on a membership plan with other people, so you cannot take this place.', 'A person holds one place in a household at a time (MEM-2).');
        }

        return $this->ownToEnd($person);
    }

    /**
     * The membership a person pays for themselves whose own standing is pending, good or grace, which taking a
     * place on another payer's plan ends (MEM-2, D272); a refusal where it is not theirs to end here, or while
     * the change that records the end has not run; null where they pay for none.
     *
     * @param  Person  $person  The person.
     */
    private function ownToEnd(Person $person): Membership|Refusal|null
    {
        $own = array_values(array_filter(
            array_map(static fn (MembershipView $view): Membership => $view->membership, $this->memberships->notEndedFor($person)),
            static fn (Membership $membership): bool => $membership->payer_person_id === $person->id,
        ));
        $statuses = $own === [] ? [] : $this->statuses->getOwnStatusesAt($own, $this->days->now());
        $inForce = array_values(array_filter($own, static fn (Membership $membership): bool => in_array($statuses[$membership->id] ?? null, [MembershipStatus::Pending, MembershipStatus::Good, MembershipStatus::Grace], true)));
        if ($inForce === []) {
            return null;
        }
        if (count($inForce) > 1) {
            return new Refusal(RefusalCode::AlreadyMember, 'You have more than one membership of your own. Ask an admin to end one first.', 'A person who pays for more than one membership in force is not moved onto another payer\'s plan: which to end is an admin\'s to say (MEM-2).');
        }
        if (! $this->columns->isThere()) {
            return new Refusal(RefusalCode::AlreadyMember, 'You pay for a membership of your own, so you cannot take this place yet. Ask an admin to end your membership first.', 'A person who pays for a membership that has not ended is not moved onto another payer\'s plan until the change that records its end has run (D272).');
        }
        foreach ($inForce as $membership) {
            if ($membership->isSponsored()) {
                return new Refusal(RefusalCode::AlreadyMember, 'You can\'t take this place while you hold a membership an admin gave you. Ask an admin to end it, then accept.', 'A sponsored membership is not the person\'s to end (MEM-2, MEM-11).');
            }
            if ($membership->isInChargeElsewhere()) {
                return new Refusal(RefusalCode::InChargeElsewhere, 'You can\'t take this place yet. Your membership is still billed in the old member system, so end it there first.', 'While the import source bills the person\'s own membership, it is not ended here (MIG-25).');
            }
        }
        if ($this->firstTerms->waitingOf($inForce) !== []) {
            return new Refusal(RefusalCode::TermNotStarted, 'You can take this place once the first term of your own membership has started.', 'The person\'s own membership\'s first term waits for the program its plan names, so it has no days to settle (MEM-2, MEM-24).');
        }

        return $inForce[0];
    }

    /**
     * The refusal of a refund sent where nothing of the person's own is ended.
     */
    private static function noRefund(): Refusal
    {
        return StandardRefusals::invalidArgument(['refundAmount' => 'Nothing of yours ends as you answer, so no refund is sent.'], 'refundAmount is sent only to accept where the person pays for a membership of their own (MEM-2).');
    }
}
