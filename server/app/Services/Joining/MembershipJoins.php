<?php

declare(strict_types=1);

namespace App\Services\Joining;

use App\Contracts\Agreements\Agreements;
use App\Contracts\People\PersonAges;
use App\Contracts\RateLimits\FailureLimit;
use App\Contracts\RateLimits\TargetLimit;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Purchases\PurchaseSubjectType;
use App\Enums\Purchases\PurchaseType;
use App\Models\Documents\DocumentVersion;
use App\Models\Joining\MembershipPurchase;
use App\Models\Memberships\Plan;
use App\Models\People\Person;
use App\Models\Purchases\Purchase;
use App\Services\Agreements\AgreementDocuments;
use App\Services\Memberships\MembershipDays;
use App\Services\Purchases\Purchases;
use App\Services\SignInPages\AddressFingerprints;
use App\Support\Api\RefusalResponse;
use App\Support\Api\StandardRefusals;
use App\Support\Billing\BillingDay;
use App\Support\Billing\Term;
use App\Support\Joining\JoiningRefused;
use App\Support\Joining\JoiningSettings;
use App\Support\Joining\VisitorDetails;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\LineTerm;
use App\Support\Purchases\NewPurchase;
use App\Support\Purchases\PurchaseSubject;
use App\Support\Purchases\StartedPurchase;
use App\Support\RateLimits\RateLimitTarget;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;
use Psr\Log\LoggerInterface;

/**
 * Starting to join online (docs/design.md MEM-4, D224, SEC-13, SEC-14): a purchase of one plan's first
 * term, which saves the card entered and stays payable for a setting's seconds. Nothing of a person is
 * made until it is paid ({@see MembershipPurchaseType}).
 *
 * A visitor gives a name, an email and a date of birth, and may give a phone, a postal address and an
 * emergency contact; a person on record, signed in or on a screen handed over to them, gives nothing and
 * joins as themselves, giving only a date of birth where their record holds none. Only a plan the public
 * can buy, and that needs no approval, is joined online. A person under 18 is refused, since a guardian
 * signs for them. An earlier purchase is let go only by who started it: a caller not signed in who proves
 * its secret, or a buyer signed in, whose own open purchases of the plan go (SEC-13). The email typed is counted as a target,
 * under the one count every mail to a typed address shares, before it is looked at; an address on file is
 * refused `accountExists` and written as a refused credential against the caller's address, and the rate
 * limit step counts the refusal once, as a failure of the operation's class.
 */
final readonly class MembershipJoins
{
    /** How old a person who joins online by themselves is at least. */
    private const int ADULT_YEARS = 18;

    /**
     * @param  ConnectionResolverInterface  $connections  The join's own transaction. Its default connection is asked at each call.
     * @param  Purchases  $purchases  Opens the purchase, and lets an earlier one go.
     * @param  MembershipPurchaseType  $type  What joining refuses.
     * @param  Agreements  $agreements  What joining asks to be signed.
     * @param  AgreementDocuments  $book  The agreements' keys.
     * @param  PersonAges  $ages  Today, as ages count it.
     * @param  TargetLimit  $targets  Counts the email typed.
     * @param  AddressFingerprints  $fingerprints  The one form a typed address is counted by.
     * @param  FailureLimit  $failures  Records an address on file.
     * @param  SettingsReader  $settings  How long it stays payable.
     * @param  MembershipDays  $days  The time now and today.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private Purchases $purchases,
        private MembershipPurchaseType $type,
        private Agreements $agreements,
        private AgreementDocuments $book,
        private PersonAges $ages,
        private TargetLimit $targets,
        private AddressFingerprints $fingerprints,
        private FailureLimit $failures,
        private SettingsReader $settings,
        private MembershipDays $days,
        private LoggerInterface $log,
    ) {}

    /**
     * Whether a plan is joined online: one the public can buy and that needs no approval.
     *
     * @param  Plan  $plan  The plan.
     */
    public static function joinsOnline(Plan $plan): bool
    {
        return $plan->public_can_buy && ! $plan->needs_approval;
    }

    /**
     * Start to join a plan, inside the operation's transaction and in one of its own: first the earlier
     * purchase the caller proved the secret of, and for a buyer signed in their own open purchases of the
     * plan, are let go; then the checks; then the purchase. A refusal after an earlier purchase was let go
     * undoes letting it go.
     *
     * @param  Plan  $plan  The plan.
     * @param  ?Person  $buyer  The person on record who joins as themselves; null for a visitor.
     * @param  ?VisitorDetails  $visitor  What a visitor typed; null for a person on record.
     * @param  string  $callerAddress  The caller's address.
     * @param  ?Purchase  $replacing  The earlier purchase of the plan whose secret the caller proved; null for none.
     * @param  bool  $buyerSignedIn  Whether the buyer on record is signed in, not on a screen handed over.
     * @param  ?\DateTimeImmutable  $buyerDateOfBirth  The date of birth a buyer on record whose record holds
     *                                                 none gave; null otherwise.
     * @param  ?string  $referralCode  The referral code sent, as typed, kept with what was typed and read when the
     *                                 join is placed; null where none was.
     * @return StartedPurchase|Refusal|RefusalResponse A refusal with code `notFound` for a plan not joined
     *                                                 online; `paymentUnderWay` while a charge for an
     *                                                 earlier purchase let go is not settled;
     *                                                 `guardianNeeded` for a person under 18;
     *                                                 `accountExists` for an address on file;
     *                                                 `alreadyMember` or `stillDependedOn` for a person
     *                                                 on record; `overLimit` past the count of the email
     *                                                 typed or of open purchases; and what pricing it
     *                                                 answers.
     *
     * @throws \LogicException When both a buyer and a visitor's details are given, or neither.
     */
    public function start(Plan $plan, ?Person $buyer, ?VisitorDetails $visitor, string $callerAddress, ?Purchase $replacing = null, bool $buyerSignedIn = false, ?\DateTimeImmutable $buyerDateOfBirth = null, ?string $referralCode = null): StartedPurchase|Refusal|RefusalResponse
    {
        if (($buyer === null) === ($visitor === null)) {
            throw new \LogicException('A join is started by a person on record or by a visitor\'s details, never both.');
        }
        if (! self::joinsOnline($plan)) {
            return StandardRefusals::notFound();
        }
        try {
            return $this->connections->connection()->transaction(fn (): StartedPurchase|Refusal|RefusalResponse => $this->opening($plan, $buyer, $visitor, $callerAddress, $replacing, $buyerSignedIn, $buyerDateOfBirth, $referralCode));
        } catch (JoiningRefused $refused) {
            return $refused->refusal;
        }
    }

    /**
     * Opening, inside its own transaction. Where a refusal comes after an earlier purchase was let go, it
     * is thrown, so letting it go is undone with the rest.
     *
     * @param  Plan  $plan  The plan.
     * @param  ?Person  $buyer  The buyer on record; null for a visitor.
     * @param  ?VisitorDetails  $visitor  What a visitor typed.
     * @param  string  $callerAddress  The caller's address.
     * @param  ?Purchase  $replacing  The earlier purchase proved.
     * @param  bool  $buyerSignedIn  Whether the buyer on record is signed in.
     * @param  ?\DateTimeImmutable  $buyerDateOfBirth  The date of birth a buyer on record gave.
     * @param  ?string  $referralCode  The referral code sent, as typed.
     *
     * @throws JoiningRefused For a refusal after an earlier purchase was let go.
     */
    private function opening(Plan $plan, ?Person $buyer, ?VisitorDetails $visitor, string $callerAddress, ?Purchase $replacing, bool $buyerSignedIn, ?\DateTimeImmutable $buyerDateOfBirth, ?string $referralCode): StartedPurchase|Refusal|RefusalResponse
    {
        $subject = new PurchaseSubject(PurchaseSubjectType::Plan, $plan->public_id, $plan->name);
        $earlier = [...($replacing === null ? [] : [$replacing]), ...($buyer !== null && $buyerSignedIn ? $this->purchases->openOfBuyer($buyer, $subject) : [])];
        foreach ($earlier as $purchase) {
            $underWay = $this->purchases->replace($purchase);
            if ($underWay !== null) {
                throw new JoiningRefused($underWay);
            }
        }
        $undo = static fn (Refusal|RefusalResponse $refusal): Refusal|RefusalResponse => $earlier === [] ? $refusal : throw new JoiningRefused($refusal);
        $refused = $visitor !== null ? $this->refusalForVisitor($visitor, $callerAddress) : $this->refusalForRecord($buyer, $plan, $buyerDateOfBirth);
        if ($refused !== null) {
            return $undo($refused);
        }
        $today = $this->days->today();
        $term = new Term(new BillingDay($today), $plan->term, $today);
        $item = new DueItem(InvoiceLineType::MembershipTerm, $plan->public_id, "{$plan->name} membership, {$today} to {$term->lastDay}", $plan->price(), new LineTerm($today, $term->lastDay));
        $now = $this->days->now();
        $typed = $visitor !== null ? $visitor->typed() : ($buyerDateOfBirth === null ? [] : ['dateOfBirth' => $buyerDateOfBirth->format('Y-m-d')]);
        if ($referralCode !== null) {
            $typed[MembershipPurchaseType::REFERRAL_CODE] = $referralCode;
        }
        $started = $this->purchases->open(new NewPurchase(
            PurchaseType::Membership,
            $subject,
            1,
            $buyer,
            $visitor?->name,
            $visitor?->email,
            [$item],
            true,
            $now->modify('+'.$this->settings->integer(JoiningSettings::PURCHASE_SECONDS).' seconds'),
            [...$typed, 'documentIds' => $this->idsToSign($buyer, $now)],
            $buyer,
            $callerAddress,
        ));
        if ($started instanceof Refusal) {
            return $undo($started);
        }
        (new MembershipPurchase(['purchase_id' => $started->view->purchase->id, 'plan_id' => $plan->id]))->save();
        $this->log->info('A join was started', ['purchaseId' => $started->view->purchase->public_id, 'planId' => $plan->public_id, 'onRecord' => $buyer !== null, 'replaced' => count($earlier)]);

        return $started;
    }

    /**
     * Why a person on record may not join; null where they may: as {@see MembershipPurchaseType::refusalForBuyer()}
     * says, or under 18 by the date of birth they gave where their record holds none.
     *
     * @param  ?Person  $buyer  The buyer on record.
     * @param  Plan  $plan  The plan.
     * @param  ?\DateTimeImmutable  $dateOfBirth  The date of birth they gave; null for none.
     *
     * @throws \LogicException For no buyer, which only a visitor's call is.
     */
    private function refusalForRecord(?Person $buyer, Plan $plan, ?\DateTimeImmutable $dateOfBirth): ?Refusal
    {
        if ($buyer === null) {
            throw new \LogicException('A person on record is checked as themselves.');
        }
        if ($dateOfBirth !== null && $this->underAdultAge($dateOfBirth)) {
            return self::guardianNeeded();
        }

        return $this->type->refusalForBuyer($buyer, $plan);
    }

    /**
     * Whether a person born on a day is under 18 today.
     *
     * @param  \DateTimeImmutable  $dateOfBirth  The day.
     */
    private function underAdultAge(\DateTimeImmutable $dateOfBirth): bool
    {
        return $dateOfBirth->modify('+'.self::ADULT_YEARS.' years')->format('Y-m-d') > $this->ages->today()->format('Y-m-d');
    }

    /**
     * The refusal of a person under 18, whom a guardian signs for.
     */
    private static function guardianNeeded(): Refusal
    {
        return new Refusal(
            RefusalCode::GuardianNeeded,
            'A person under 18 joins with a parent or guardian, who signs for them. Come to the space together, and an admin will help you join.',
            'A person under 18 cannot join online: a guardian signs for them (AGR-8).',
            ['dateOfBirth' => 'A person under 18 joins with a parent or guardian.'],
        );
    }

    /**
     * Why a visitor may not join; null where they may: under 18, past the count of the email typed, or
     * with an address on file, which is written as a refused credential against the caller's address; the
     * rate limit step counts the refusal once, as a failure of the operation's class.
     *
     * @param  VisitorDetails  $visitor  What they typed.
     * @param  string  $callerAddress  The caller's address.
     */
    private function refusalForVisitor(VisitorDetails $visitor, string $callerAddress): Refusal|RefusalResponse|null
    {
        if ($this->underAdultAge($visitor->dateOfBirth)) {
            return self::guardianNeeded();
        }
        $over = $this->targets->limitTarget(RateLimitClass::PublicWriting, RateLimitTarget::typedAddress($visitor->email, $this->fingerprints));
        if ($over !== null) {
            return $over;
        }
        if ($this->type->onFile($visitor->email)) {
            $this->failures->recordRefusedCredential($callerAddress);
            $this->log->info('A join was refused: the address is on file');

            return MembershipPurchaseType::accountExists();
        }

        return null;
    }

    /**
     * The ids of the documents that must be signed, the agreements, that joining asks of the buyer now,
     * kept with the purchase so that one signed after it was started is still shown, as signed.
     *
     * @param  ?Person  $buyer  The buyer on record; null for a visitor.
     * @param  \DateTimeImmutable  $now  The time now.
     * @return list<string>
     */
    private function idsToSign(?Person $buyer, \DateTimeImmutable $now): array
    {
        return array_map(fn (DocumentVersion $version): string => $this->book->agreementOf($version)->public_id, $this->agreements->stillToSign($buyer, $now));
    }
}
