<?php

declare(strict_types=1);

namespace App\Services\Joining;

use App\Contracts\Agreements\Agreements;
use App\Contracts\People\PersonAges;
use App\Contracts\RateLimits\RefusedCredentialLimit;
use App\Contracts\RateLimits\TargetLimit;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Purchases\PurchaseSubjectType;
use App\Enums\Purchases\PurchaseType;
use App\Models\Agreements\AgreementVersion;
use App\Models\Joining\MembershipPurchase;
use App\Models\Memberships\Plan;
use App\Models\People\Person;
use App\Services\Agreements\AgreementBook;
use App\Services\Memberships\MembershipDays;
use App\Services\Purchases\Purchases;
use App\Services\SignInPages\AddressFingerprints;
use App\Support\Api\RefusalResponse;
use App\Support\Api\StandardRefusals;
use App\Support\Billing\BillingDay;
use App\Support\Billing\Term;
use App\Support\Joining\JoiningSettings;
use App\Support\Joining\VisitorDetails;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\LineTerm;
use App\Support\Purchases\NewPurchase;
use App\Support\Purchases\PurchaseSubject;
use App\Support\Purchases\StartedPurchase;
use App\Support\RateLimits\RateLimitTarget;
use App\Support\Refusal;
use Psr\Log\LoggerInterface;

/**
 * Starting to join online (docs/design.md MEM-4, D224, SEC-13, SEC-14): a purchase of one plan's first
 * term, which saves the card entered and stays payable for a setting's seconds. Nothing of a person is
 * made until it is paid ({@see MembershipPurchaseType}).
 *
 * A visitor gives a name, an email and a date of birth, and may give a phone, a postal address and an
 * emergency contact; a person on record, signed in or on a screen handed over to them, gives nothing and
 * joins as themselves. Only a plan the public can buy, and that needs no approval, is joined online. A
 * visitor under 18 is refused, since a guardian signs for them. The email typed is counted as a target,
 * under the one count every mail to a typed address shares, before it is looked at; an address on file is
 * refused `accountExists` and counted against the caller's address as a refused credential.
 */
final readonly class MembershipJoins
{
    /** How old a person who joins online by themselves is at least. */
    private const int ADULT_YEARS = 18;

    /**
     * @param  Purchases  $purchases  Opens the purchase.
     * @param  MembershipPurchaseType  $type  What joining refuses.
     * @param  Agreements  $agreements  What joining asks to be signed.
     * @param  AgreementBook  $book  The agreements' keys.
     * @param  PersonAges  $ages  Today, as ages count it.
     * @param  TargetLimit  $targets  Counts the email typed.
     * @param  AddressFingerprints  $fingerprints  The one form a typed address is counted by.
     * @param  RefusedCredentialLimit  $refused  Counts an address on file.
     * @param  SettingsReader  $settings  How long it stays payable.
     * @param  MembershipDays  $days  The time now and today.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private Purchases $purchases,
        private MembershipPurchaseType $type,
        private Agreements $agreements,
        private AgreementBook $book,
        private PersonAges $ages,
        private TargetLimit $targets,
        private AddressFingerprints $fingerprints,
        private RefusedCredentialLimit $refused,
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
     * Start to join a plan, inside the operation's transaction.
     *
     * @param  Plan  $plan  The plan.
     * @param  ?Person  $buyer  The person on record who joins as themselves; null for a visitor.
     * @param  ?VisitorDetails  $visitor  What a visitor typed; null for a person on record.
     * @param  string  $callerAddress  The caller's address.
     * @return StartedPurchase|Refusal|RefusalResponse A refusal with code `notFound` for a plan not joined
     *                                                 online; `guardianNeeded` for a visitor under 18;
     *                                                 `accountExists` for an address on file;
     *                                                 `alreadyMember` or `stillDependedOn` for a person
     *                                                 on record; `overLimit` past the count of the email
     *                                                 typed or of open purchases; and what pricing it
     *                                                 answers.
     *
     * @throws \LogicException When both a buyer and a visitor's details are given, or neither.
     */
    public function start(Plan $plan, ?Person $buyer, ?VisitorDetails $visitor, string $callerAddress): StartedPurchase|Refusal|RefusalResponse
    {
        if (($buyer === null) === ($visitor === null)) {
            throw new \LogicException('A join is started by a person on record or by a visitor\'s details, never both.');
        }
        if (! self::joinsOnline($plan)) {
            return StandardRefusals::notFound();
        }
        if ($visitor !== null) {
            $refused = $this->refusalForVisitor($visitor, $callerAddress);
            if ($refused !== null) {
                return $refused;
            }
        } elseif ($buyer !== null) {
            $refused = $this->type->refusalForBuyer($buyer, $plan);
            if ($refused !== null) {
                return $refused;
            }
        }
        $today = $this->days->today();
        $term = new Term(new BillingDay($today), $plan->term, $today);
        $item = new DueItem(InvoiceLineType::MembershipTerm, $plan->public_id, "{$plan->name} membership, {$today} to {$term->lastDay}", $plan->price(), new LineTerm($today, $term->lastDay));
        $now = $this->days->now();
        $started = $this->purchases->open(new NewPurchase(
            PurchaseType::Membership,
            new PurchaseSubject(PurchaseSubjectType::Plan, $plan->public_id, $plan->name),
            1,
            $buyer,
            $visitor?->name,
            $visitor?->email,
            [$item],
            true,
            $now->modify('+'.$this->settings->integer(JoiningSettings::PURCHASE_SECONDS).' seconds'),
            [...($visitor === null ? [] : $visitor->typed()), 'agreementKeys' => $this->keysToSign($buyer, $now)],
            $buyer,
            $callerAddress,
        ));
        if ($started instanceof Refusal) {
            return $started;
        }
        (new MembershipPurchase(['purchase_id' => $started->view->purchase->id, 'plan_id' => $plan->id]))->save();
        $this->log->info('A join was started', ['purchaseId' => $started->view->purchase->public_id, 'planId' => $plan->public_id, 'onRecord' => $buyer !== null]);

        return $started;
    }

    /**
     * Why a visitor may not join; null where they may: under 18, past the count of the email typed, or
     * with an address on file, which is counted as a refused credential.
     *
     * @param  VisitorDetails  $visitor  What they typed.
     * @param  string  $callerAddress  The caller's address.
     */
    private function refusalForVisitor(VisitorDetails $visitor, string $callerAddress): Refusal|RefusalResponse|null
    {
        $adultFrom = $visitor->dateOfBirth->modify('+'.self::ADULT_YEARS.' years')->format('Y-m-d');
        if ($adultFrom > $this->ages->today()->format('Y-m-d')) {
            return new Refusal(
                RefusalCode::GuardianNeeded,
                'A person under 18 joins with a parent or guardian, who signs for them. Come to the space together, and an admin will help you join.',
                'A visitor under 18 cannot join online: a guardian signs for them (AGR-8).',
                ['dateOfBirth' => 'A person under 18 joins with a parent or guardian.'],
            );
        }
        $over = $this->targets->limitTarget(RateLimitClass::PublicWriting, RateLimitTarget::typedAddress($visitor->email, $this->fingerprints));
        if ($over !== null) {
            return $over;
        }
        if ($this->type->onFile($visitor->email)) {
            $past = $this->refused->refusedCredential($callerAddress);
            $this->log->info('A join was refused: the address is on file');

            return $past === null ? MembershipPurchaseType::accountExists() : StandardRefusals::overLimit();
        }

        return null;
    }

    /**
     * The keys of the agreements joining asks of the buyer now, kept with the purchase so that one signed
     * after it was started is still shown, as signed.
     *
     * @param  ?Person  $buyer  The buyer on record; null for a visitor.
     * @param  \DateTimeImmutable  $now  The time now.
     * @return list<string>
     */
    private function keysToSign(?Person $buyer, \DateTimeImmutable $now): array
    {
        return array_map(fn (AgreementVersion $version): string => $this->book->agreementOf($version)->key, $this->agreements->stillToSign($buyer, $now));
    }
}
