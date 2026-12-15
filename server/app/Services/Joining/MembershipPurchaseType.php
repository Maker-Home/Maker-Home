<?php

declare(strict_types=1);

namespace App\Services\Joining;

use App\Contracts\Agreements\AgreementRepository;
use App\Contracts\Memberships\MembershipRepository;
use App\Contracts\Memberships\MembershipStatuses;
use App\Contracts\NamedLock;
use App\Contracts\People\AddressOnFile;
use App\Contracts\People\HouseholdRepository;
use App\Contracts\People\PersonRepository;
use App\Contracts\People\SignInAddressRepository;
use App\Contracts\Purchases\PurchaseType;
use App\Contracts\Referrals\JoinReferrals;
use App\Contracts\SignInPages\SetUpLinks;
use App\Enums\Agreements\AgreementSigningPlace;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Enums\People\SignInAddressResult;
use App\Enums\Purchases\PurchaseMadeType;
use App\Enums\Purchases\PurchaseType as PurchaseTypeValue;
use App\Models\Documents\DocumentVersion;
use App\Models\Joining\MembershipPurchase;
use App\Models\Memberships\Plan;
use App\Models\People\Person;
use App\Models\Purchases\Purchase;
use App\Services\Agreements\AgreementDocuments;
use App\Services\Agreements\AgreementHolds;
use App\Services\Agreements\AskedAgreements;
use App\Services\Memberships\FirstTerms;
use App\Services\Memberships\FirstTermStarts;
use App\Services\Memberships\MembershipAnnouncements;
use App\Services\Memberships\MembershipDays;
use App\Services\Purchases\Purchases;
use App\Services\Purchases\SignInGrantingPurchases;
use App\Support\Billing\Term;
use App\Support\Ledger\DueItem;
use App\Support\Memberships\NewMembership;
use App\Support\People\EmergencyContact;
use App\Support\People\NewPerson;
use App\Support\People\PostalAddress;
use App\Support\Purchases\AskedAgreement;
use App\Support\Purchases\PlacedPurchase;
use App\Support\Purchases\PurchaseContext;
use App\Support\Purchases\PurchaseMadeItem;
use App\Support\Purchases\PurchaseRefused;
use App\Support\Refusal;
use Psr\Log\LoggerInterface;

/**
 * A membership as a type of purchase (docs/design.md MEM-4, MEM-5, D224, PAY-29): what the joining part
 * answers the purchases part for it, added to the registry of types from its service provider.
 *
 * Before it is paid it is refused where the address typed is on file (`accountExists`), where the buyer on
 * record is covered by a membership that is pending, good or in grace (`alreadyMember`) or their
 * household is too large for a family plan (`stillDependedOn`), and while another joining of the same person,
 * or another visitor's purchase that gives the same address a sign-in, a joining or a recurring item, is
 * being paid (`paymentUnderWay`), which a lock on that person or address keeps to one at a time
 * ({@see SignInGrantingPurchases}). It asks
 * every agreement that holds memberships and that the buyer is not current in, each required.
 *
 * Placing it, in the charge's own transaction, writes the date of birth a buyer on record gave where
 * their record still holds none, and makes the person where a visitor joins, from what they typed, with the email as the address their messages go to and as their first sign-in address, not yet
 * confirmed, and pushes the job that sends their set-up link; where another record took that address in
 * the meantime the person keeps it for messages alone and is sent no link. It then opens the membership on
 * the plan with no paid span, covering the household on a family plan, and bills its first term from that
 * day: the payment records the span and the billing day. Where a referral code was typed, the join is
 * recorded as a referral, in the same transaction, where every rule of a referral holds (REF-1). Once paid,
 * the start of the membership is announced, which sends the welcome.
 */
final readonly class MembershipPurchaseType implements PurchaseType
{
    /** The key of the referral code typed, among what was typed. */
    public const string REFERRAL_CODE = 'referralCode';

    /** How long the lock of one address's or one person's joinings is waited for, in seconds. */
    private const float LOCK_WAIT_SECONDS = 10.0;

    /**
     * @param  Purchases  $purchases  Whether another purchase's charge is under way.
     * @param  AgreementRepository  $agreements  What joining asks to be signed.
     * @param  AgreementDocuments  $repository  The current version of an agreement.
     * @param  PersonRepository  $people  Makes the person.
     * @param  SignInAddressRepository  $signInAddresses  Whether an address signs somebody in, and gives a first one.
     * @param  AddressOnFile  $onFile  Whether an address is on file.
     * @param  MembershipRepository  $memberships  Opens the membership.
     * @param  MembershipStatuses  $statuses  Whether a membership already covers the person, which decides whether they join again.
     * @param  MembershipAnnouncements  $announcements  Announces the start.
     * @param  HouseholdRepository  $households  The household a family plan covers.
     * @param  SetUpLinks  $setUpLinks  The new person's link.
     * @param  JoinReferrals  $referrals  Records the join as a referral where a code was typed.
     * @param  NamedLock  $locks  One joining of a person at a time.
     * @param  SignInGrantingPurchases  $signInGranting  The lock and the check of a visitor's joining, shared with every purchase that gives a sign-in.
     * @param  MembershipDays  $days  The time now and today.
     * @param  LoggerInterface  $log  The log.
     * @param  AskedAgreements  $asked  Which of the agreements kept when the join started are still asked of the buyer.
     * @param  AgreementHolds  $holds  Which of them still hold a membership.
     * @param  FirstTerms  $firstTerms  The first term a plan bills.
     * @param  FirstTermStarts  $firstTermStarts  Whether the first term waits for the plan's program.
     */
    public function __construct(
        private Purchases $purchases,
        private AgreementRepository $agreements,
        private AgreementDocuments $repository,
        private PersonRepository $people,
        private SignInAddressRepository $signInAddresses,
        private AddressOnFile $onFile,
        private MembershipRepository $memberships,
        private MembershipStatuses $statuses,
        private MembershipAnnouncements $announcements,
        private HouseholdRepository $households,
        private SetUpLinks $setUpLinks,
        private JoinReferrals $referrals,
        private NamedLock $locks,
        private SignInGrantingPurchases $signInGranting,
        private MembershipDays $days,
        private LoggerInterface $log,
        private AskedAgreements $asked,
        private AgreementHolds $holds,
        private FirstTerms $firstTerms,
        private FirstTermStarts $firstTermStarts,
    ) {}

    /**
     * The line of a plan's first term, from a day (MEM-4, MEM-24): a whole term from that day, or, where the
     * plan names a program its first term starts after and the person who will hold it has not completed it, that
     * day with no last day, the term starting when they complete it.
     *
     * @param  Plan  $plan  The plan.
     * @param  string  $forId  The public id the line is for: the membership, or the plan before one is made.
     * @param  ?Person  $holder  Who will hold it; null for a visitor not on record yet.
     * @param  string  $firstDay  The first day of cover, `Y-m-d`.
     */
    public function firstTermItem(Plan $plan, string $forId, ?Person $holder, string $firstDay): DueItem
    {
        $term = $this->firstTerms->firstTerm($plan, $firstDay, $this->firstTermStarts->waitsFor($plan, $holder));

        return new DueItem(InvoiceLineType::MembershipTerm, $forId, $this->firstTerms->words($plan, $term), $plan->price(), $term);
    }

    /**
     * Whether the membership can be given now: asked when the checkout is begun and again in the
     * transaction that orders the charge.
     *
     * @param  PurchaseContext  $purchase  The purchase.
     * @return ?Refusal A refusal with code `accountExists`, `alreadyMember`, `stillDependedOn` or
     *                  `paymentUnderWay`; null where it can be given.
     */
    #[\Override]
    public function checkAvailable(PurchaseContext $purchase): ?Refusal
    {
        $buyer = $purchase->buyer;
        if ($buyer === null) {
            $refused = $this->signInGranting->refusalCode($purchase);
            if ($refused === RefusalCode::AccountExists) {
                return self::accountExists();
            }
            $underWay = $refused === RefusalCode::PaymentUnderWay;
        } else {
            $refused = $this->refusalForBuyer($buyer, $this->planOf($purchase->purchase));
            if ($refused !== null) {
                return $refused;
            }
            $underWay = $this->anotherUnderWay($purchase->purchase);
        }

        return $underWay ? new Refusal(
            RefusalCode::PaymentUnderWay,
            'Another joining with these details is being paid now. Wait for it to finish.',
            'Another membership purchase of the same email or the same person has a charge not yet settled.',
        ) : null;
    }

    /**
     * Every agreement that holds memberships and that the buyer is not current in: those asked when it was
     * started and still asked of the buyer now (AGR-4), and any that came to hold memberships since. Each is
     * required of the buyer while it holds memberships now; one kept that no longer holds them is asked and not
     * required, and one narrowed since to a set the buyer is not in is dropped, so placing never fails on it.
     *
     * @param  PurchaseContext  $purchase  The purchase.
     * @return list<AskedAgreement>
     */
    #[\Override]
    public function listRequiredAgreements(PurchaseContext $purchase): array
    {
        $now = $this->days->now();
        $versions = [];
        $kept = $purchase->typed()['documentIds'] ?? [];
        $agreements = [];
        foreach (is_array($kept) ? $kept : [] as $documentId) {
            $agreement = is_string($documentId) ? $this->repository->find($documentId) : null;
            if ($agreement !== null) {
                $agreements[] = $agreement;
            }
        }
        $agreements = $agreements === [] ? [] : $this->asked->of($purchase->buyer, $agreements, $now);
        foreach ($agreements === [] ? [] : $this->repository->currentVersions($agreements) as $version) {
            $versions[$version->document_id] = $version;
        }
        foreach ($this->agreements->listUnsigned($purchase->buyer, $now) as $version) {
            $versions[$version->document_id] ??= $version;
        }
        $held = array_flip($this->holds->heldTo($this->days->dayOf($now)));

        return array_values(array_map(static fn (DocumentVersion $version): AskedAgreement => new AskedAgreement($version, 0, isset($held[$version->document_id])), $versions));
    }

    /**
     * Take the lock of a visitor's address, the one every purchase that gives an address a sign-in takes
     * ({@see SignInGrantingPurchases}), or of the buyer on record's joinings, so two of them are paid one at a
     * time.
     *
     * @param  PurchaseContext  $purchase  The purchase.
     *
     * @throws \RuntimeException When another joining holds the lock for longer than the wait.
     */
    #[\Override]
    public function lockForPlacing(PurchaseContext $purchase): void
    {
        if ($this->grantsSignIn($purchase)) {
            $this->signInGranting->lock($purchase);

            return;
        }
        if (! $this->locks->acquireForTransaction('joining.person.'.$purchase->purchase->buyer_person_id, self::LOCK_WAIT_SECONDS)) {
            throw new \RuntimeException('Another joining of the same buyer took too long.');
        }
    }

    /**
     * Whether a joining gives the address typed a sign-in: a visitor's, who is made with it as their first
     * sign-in address.
     *
     * @param  PurchaseContext  $purchase  The purchase.
     */
    #[\Override]
    public function grantsSignIn(PurchaseContext $purchase): bool
    {
        return $purchase->buyer === null && $purchase->purchase->buyer_person_id === null && $purchase->purchase->email_digest !== null;
    }

    /**
     * Make the person where a visitor joins, or write the date of birth a buyer on record gave where their
     * record holds none; open the membership and bill its first term from today.
     *
     * @param  PurchaseContext  $purchase  The purchase, with what was typed.
     * @return PlacedPurchase|PurchaseRefused Why not, where the membership is refused, with the person made.
     *
     * @throws \LogicException When a visitor's purchase holds no name or email.
     */
    #[\Override]
    public function place(PurchaseContext $purchase): PlacedPurchase|PurchaseRefused
    {
        $plan = $this->planOf($purchase->purchase);
        $person = $purchase->buyer ?? $this->newPerson($purchase);
        $given = $purchase->buyer === null ? null : self::dayOf(is_string($purchase->typed()['dateOfBirth'] ?? null) ? $purchase->typed()['dateOfBirth'] : null);
        if ($given !== null && $this->people->setDateOfBirth($person, $given)) {
            $this->log->info('A member\'s date of birth, which their record did not hold, was written as they gave it when joining', ['purchaseId' => $purchase->purchase->public_id]);
        }
        $membership = $this->memberships->create(new NewMembership($person, $plan, household: $plan->isFamilyPlan() ? $this->households->findForPerson($person) : null));
        if ($membership instanceof Refusal) {
            $this->log->warning('A paid membership could not be opened', ['purchaseId' => $purchase->purchase->public_id, 'code' => $membership->code->value]);

            return new PurchaseRefused($person, 'The membership could not be opened: '.$membership->message);
        }
        $item = $this->firstTermItem($plan, $membership->public_id, $person, $this->days->today());
        $this->log->info('A membership was opened for a purchase', ['purchaseId' => $purchase->purchase->public_id, 'membershipId' => $membership->public_id]);
        $code = $purchase->typed()[self::REFERRAL_CODE] ?? null;
        $this->referrals->recordReferral($person, $membership, is_string($code) ? $code : null, $purchase->buyer === null, $purchase->purchase->public_id);

        return new PlacedPurchase($person, [0 => $person], LedgerInvoiceType::Joining, [$item], AgreementSigningPlace::Joining, [new PurchaseMadeItem(PurchaseMadeType::Membership, $membership->public_id)]);
    }

    /**
     * Announce the start of the membership it made, once, and with it the joining, which sends the welcome and
     * the invitation to chat. A membership whose first term waits for a program stands pending until that term
     * starts, so only the joining is announced now, and its start then (MEM-24).
     *
     * @param  PurchaseContext  $purchase  The purchase, completed.
     */
    #[\Override]
    public function afterPlaced(PurchaseContext $purchase): void
    {
        foreach ($purchase->made as $made) {
            $membership = $made->type === PurchaseMadeType::Membership ? $this->memberships->find($made->id) : null;
            $holder = $membership === null ? null : Person::query()->whereKey($membership->person_id)->first();
            if ($membership !== null && $holder !== null && isset($this->firstTerms->waitingOf([$membership])[$membership->id])) {
                $this->announcements->announceJoined($membership, $this->days->today(), $holder);
            } elseif ($membership !== null && $holder !== null) {
                $this->announcements->announceStart($membership, $this->days->today(), $holder);
            }
        }
    }

    /**
     * None: a membership is bought at no session.
     *
     * @param  PurchaseContext  $purchase  The purchase.
     */
    #[\Override]
    public function getSessionId(PurchaseContext $purchase): ?string
    {
        return null;
    }

    /**
     * What the statement says: the plan joined.
     *
     * @param  PurchaseContext  $purchase  The purchase.
     */
    #[\Override]
    public function description(PurchaseContext $purchase): string
    {
        return mb_substr('Membership: '.$purchase->purchase->subject_name, 0, 200);
    }

    /**
     * Whether an address is on file, so nobody joins with it as someone new (D224), as the one answer to
     * it gives ({@see AddressOnFile}): a record signs in with it, or it is the confirmed address of a record
     * the move brought that signs in with no address yet. An address typed elsewhere that nobody proved is not.
     *
     * @param  string  $email  The address typed.
     */
    public function onFile(string $email): bool
    {
        return $this->onFile->listByEmail($email) !== [];
    }

    /**
     * Why a person on record may not join on a plan now; null where they may.
     *
     * A membership that covers them, as holder or through their household, refuses them while its own
     * standing, their suspension left out, is pending, good or in grace (MEM-4, R320). One that lapsed or
     * ended does not: they join again, with a new membership whose first term starts today, and the
     * lapsed one is left as it is (PAY-29).
     *
     * @param  Person  $person  The person.
     * @param  Plan  $plan  The plan.
     * @return ?Refusal A refusal with code `alreadyMember` where a membership that covers them is pending,
     *                  good or in grace; `stillDependedOn` where their household is larger than a family
     *                  plan covers.
     */
    public function refusalForBuyer(Person $person, Plan $plan): ?Refusal
    {
        if ($this->statuses->isCoveredAt($person, $this->days->now())) {
            return new Refusal(
                RefusalCode::AlreadyMember,
                'You already have a membership, so there is nothing to join.',
                'A membership that covers the person is pending, good or in grace.',
            );
        }
        $household = $plan->isFamilyPlan() ? $this->households->findForPerson($person) : null;
        if ($household !== null) {
            $people = $this->households->getPeople($household);
            if (count($people) > $plan->people_covered) {
                return new Refusal(RefusalCode::StillDependedOn, 'This plan covers fewer people than your household has. Choose a plan that covers '.count($people).' people.', 'The family plan covers '.$plan->people_covered.' and the household holds '.count($people).'.');
            }
        }

        return null;
    }

    /**
     * The refusal of an address on file.
     */
    public static function accountExists(): Refusal
    {
        return new Refusal(
            RefusalCode::AccountExists,
            'An account with this email address exists already. Sign in, with your password or a link sent to that address, and join as yourself.',
            'The address is on file (D224): sign the person in, and they join with no input.',
        );
    }

    /**
     * The plan a purchase joins.
     *
     * @param  Purchase  $purchase  The purchase.
     *
     * @throws \LogicException For a purchase of no plan.
     */
    public function planOf(Purchase $purchase): Plan
    {
        $planKey = MembershipPurchase::query()->where('purchase_id', $purchase->id)->value('plan_id');
        $plan = is_int($planKey) ? Plan::query()->whereKey($planKey)->first() : null;

        return $plan ?? throw new \LogicException('A membership\'s purchase names its plan.');
    }

    /**
     * Put a visitor on record from what they typed, with a first sign-in address where nobody took it,
     * and push their set-up link.
     *
     * @param  PurchaseContext  $purchase  The purchase.
     *
     * @throws \LogicException When it holds no name or email.
     */
    private function newPerson(PurchaseContext $purchase): Person
    {
        $details = $purchase->details;
        if ($details === null || $details->name === null || $details->email === null) {
            throw new \LogicException('A visitor\'s membership purchase holds the name and email typed.');
        }
        $typed = $details->typed;
        $person = $this->people->create(new NewPerson(
            $details->name,
            self::dayOf(is_string($typed['dateOfBirth'] ?? null) ? $typed['dateOfBirth'] : null),
            $details->email,
            is_string($typed['phone'] ?? null) ? $typed['phone'] : null,
            self::postalAddressOf(is_array($typed['postalAddress'] ?? null) ? $typed['postalAddress'] : null),
            self::emergencyContactOf(is_array($typed['emergencyContact'] ?? null) ? $typed['emergencyContact'] : null),
            displayName: is_string($typed['displayName'] ?? null) ? $typed['displayName'] : null,
        ));
        if ($this->signInAddresses->setFirstAddress($person, $details->email) === SignInAddressResult::Taken) {
            $this->log->info('A new member\'s address signs another record in, so it is theirs for messages alone and no set-up link is sent', ['purchaseId' => $purchase->purchase->public_id, 'personId' => $person->public_id]);
        } else {
            $this->setUpLinks->send($person);
        }

        return $person;
    }

    /**
     * Whether another membership purchase of the same email or the same buyer, open, has a charge not yet
     * settled.
     *
     * @param  Purchase  $purchase  The purchase.
     */
    private function anotherUnderWay(Purchase $purchase): bool
    {
        $query = Purchase::query()->where('type', PurchaseTypeValue::Membership->value)->whereKeyNot($purchase->id)
            ->whereNull('completed_at')->whereNull('canceled_at')->whereNull('unfulfilled_reason');
        $query = $purchase->email_digest !== null ? $query->where('email_digest', $purchase->email_digest) : $query->where('buyer_person_id', $purchase->buyer_person_id);
        foreach ($query->get() as $other) {
            if ($this->purchases->chargeUnderWay($other)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A day kept as `Y-m-d`, as a moment; null for none.
     *
     * @param  ?string  $day  What was kept.
     */
    private static function dayOf(?string $day): ?\DateTimeImmutable
    {
        return $day === null ? null : (\DateTimeImmutable::createFromFormat('!Y-m-d', $day, new \DateTimeZone('UTC')) ?: null);
    }

    /**
     * A postal address as kept; null for none.
     *
     * @param  ?array<string, mixed>  $kept  What was kept: the address's fields.
     */
    private static function postalAddressOf(?array $kept): ?PostalAddress
    {
        if ($kept === null || ! is_array($kept['lines'] ?? null)) {
            return null;
        }

        return new PostalAddress(
            array_values(array_map(static fn (mixed $line): string => is_string($line) ? $line : '', $kept['lines'])),
            is_string($kept['city'] ?? null) ? $kept['city'] : '',
            is_string($kept['region'] ?? null) ? $kept['region'] : '',
            is_string($kept['postalCode'] ?? null) ? $kept['postalCode'] : '',
            is_string($kept['country'] ?? null) ? $kept['country'] : '',
        );
    }

    /**
     * An emergency contact as kept; null for none.
     *
     * @param  ?array<string, mixed>  $kept  What was kept: the contact's fields.
     */
    private static function emergencyContactOf(?array $kept): ?EmergencyContact
    {
        if ($kept === null || ! is_string($kept['name'] ?? null) || ! is_string($kept['phone'] ?? null)) {
            return null;
        }

        return new EmergencyContact($kept['name'], $kept['phone'], is_string($kept['relationship'] ?? null) ? $kept['relationship'] : null);
    }
}
