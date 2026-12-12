<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

use App\Contracts\Memberships\MembershipRepository;
use App\Contracts\People\HouseholdRepository;
use App\Contracts\People\PersonRepository;
use App\Contracts\SettingsReader;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Enums\Ledger\LedgerPaymentMethod;
use App\Enums\Referrals\ReferralRewardType;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\Payment;
use App\Models\Memberships\Membership;
use App\Models\Memberships\Plan;
use App\Models\People\Person;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\LedgerReader;
use App\Services\Referrals\JoinReferralService;
use App\Services\Referrals\ReferralCodes;
use App\Services\Referrals\ReferralSettling;
use App\Support\Billing\BillingDay;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\LineTerm;
use App\Support\Ledger\NewInvoice;
use App\Support\Ledger\NewPayment;
use App\Support\Ledger\NewRefund;
use App\Support\Ledger\PricedLine;
use App\Support\Ledger\RefundPart;
use App\Support\Memberships\MembershipDetails;
use App\Support\Memberships\NewMembership;
use App\Support\People\NewPerson;
use App\Support\Referrals\ReferralSettings;
use App\Support\Refusal;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * A chapter of the sample set: referrals (docs/design.md REF-1 to REF-4), so a development site has codes and
 * referrals in each standing to show. Three members get their referral codes: two on the regular plan by the
 * month and one of a household. Seven people join with those codes at the real now, each paying some months
 * ahead on the regular plan by the month: one with a month paid is pending; three with three months paid
 * each gave the same referrer a free month; one gave its referrer credit; one whose second month was refunded gave nothing;
 * and one who then took a place in its referrer's household settled as of the same household. The codes and
 * the joins are made through the referrals part's own services as though referrals were offered, and the
 * credit as though the organization rewarded credit, for the load alone: the organization's settings are left
 * as they are. A later load finds the codes and the people who joined, and adds nothing.
 */
final readonly class ReferralSamples implements SampleChapterOfManyPayers
{
    /** The roster numbers of the members who refer: two on the regular plan by the month, and a household's adult. */
    private const array REFERRERS = [0, 3, 72];

    /**
     * The people who join with a code, each with the referrer by their place above, how many months they pay
     * ahead, whether the second is refunded, and whether they then take a place in the referrer's household.
     */
    public const array JOINERS = [
        ['firstName' => 'Tamsin', 'referrer' => 0, 'months' => 1, 'refunded' => false, 'household' => false],
        ['firstName' => 'Ulric', 'referrer' => 0, 'months' => 3, 'refunded' => false, 'household' => false],
        ['firstName' => 'Vesna', 'referrer' => 1, 'months' => 3, 'refunded' => false, 'household' => false],
        ['firstName' => 'Wynn', 'referrer' => 1, 'months' => 2, 'refunded' => true, 'household' => false],
        ['firstName' => 'Zev', 'referrer' => 2, 'months' => 3, 'refunded' => false, 'household' => true],
        ['firstName' => 'Xanthe', 'referrer' => 0, 'months' => 3, 'refunded' => false, 'household' => false],
        ['firstName' => 'Yorick', 'referrer' => 0, 'months' => 3, 'refunded' => false, 'household' => false],
    ];

    /** Why the second month of one joiner was refunded. */
    private const string REFUND_REASON = 'Moved away before the second month began.';

    /** The joiner whose referral gives credit, by their place above; the others give free months. */
    private const int CREDIT_JOINER = 2;

    /**
     * @param  Container  $app  Makes the referrals part's services with the load's settings.
     * @param  ConnectionResolverInterface  $connections  The transaction of each join. Its default connection is asked at each call.
     * @param  SettingsReader  $settings  The organization's settings, which the load's settings wrap.
     * @param  PersonRepository  $people  Makes each person who joins.
     * @param  MembershipRepository  $memberships  Opens their memberships.
     * @param  HouseholdRepository  $households  The referrer's household.
     * @param  Ledger  $ledger  Raises and pays each term.
     * @param  LedgerReader  $reader  What each invoice owes.
     */
    public function __construct(
        private Container $app,
        private ConnectionResolverInterface $connections,
        private SettingsReader $settings,
        private PersonRepository $people,
        private MembershipRepository $memberships,
        private HouseholdRepository $households,
        private Ledger $ledger,
        private LedgerReader $reader,
    ) {}

    /**
     * The chapter's key.
     */
    #[\Override]
    public function key(): string
    {
        return 'referrals';
    }

    /**
     * What it holds.
     */
    #[\Override]
    public function words(): string
    {
        return 'referral codes of three members, and referrals pending, rewarded with a free month and with credit, refunded and of one household';
    }

    /**
     * Nothing at the start of the walk.
     *
     * @param  SampleContext  $context  The load.
     */
    #[\Override]
    public function start(SampleContext $context): int
    {
        return 0;
    }

    /**
     * Nothing through the walk.
     *
     * @param  SampleContext  $context  The load.
     * @return list<SampleAction>
     */
    #[\Override]
    public function actions(SampleContext $context): array
    {
        return [];
    }

    /**
     * Make the codes, the joins and the settlings at the real now, where the referrers are on file: each code
     * and each person who joins that is not there yet, outside any transaction, so each write takes its own
     * payer's locks in the ledger's one order; then each referral that qualified is settled.
     *
     * @param  SampleContext  $context  The load.
     */
    #[\Override]
    public function catchUp(SampleContext $context): int
    {
        $referrers = [];
        foreach (self::REFERRERS as $number) {
            $person = $context->people[$number] ?? null;
            if ($person === null) {
                return 0;
            }
            $referrers[] = $person;
        }
        $plan = $context->plans['regularMonthly'] ?? null;
        if (! $plan instanceof Plan) {
            return 0;
        }
        $offered = new SampleSettingsOverlay($this->settings, [ReferralSettings::ON => true]);
        $codes = $this->app->make(ReferralCodes::class, ['settings' => $offered]);
        $joins = $this->app->make(JoinReferralService::class, ['settings' => $offered]);
        $made = 0;
        $codeOf = [];
        foreach ($referrers as $place => $referrer) {
            $made += $codes->of($referrer) === null ? 1 : 0;
            $codeOf[$place] = self::accepted($codes->give($referrer))->code;
        }
        foreach (self::JOINERS as $place => $joiner) {
            if ($place === self::CREDIT_JOINER) {
                $made += $this->settle(ReferralRewardType::FreeMonths);
            }
            if ((new Person)->newQuery()->where('legal_name', $joiner['firstName'].' '.SampleSetWords::FAMILY_NAME)->doesntExist()) {
                $referrer = $referrers[$joiner['referrer']];
                $code = $codeOf[$joiner['referrer']];
                // One person's join in a transaction of its own, which holds their own ledger lock alone.
                $this->connections->connection()->transaction(fn (): Person => $this->join($context, $joiner, $plan, $code, $joins, $referrer));
                $made++;
            }
            if ($place === self::CREDIT_JOINER) {
                $made += $this->settle(ReferralRewardType::Credit);
            }
        }
        $made += $this->settle(ReferralRewardType::FreeMonths);

        return $made;
    }

    /**
     * One person who joins with a code, pays some months ahead and is recorded as referred, as placing their
     * join records it; then their second month refunded, or a place taken in the referrer's household, where
     * the row says so.
     *
     * @param  SampleContext  $context  The load.
     * @param  array{firstName: string, referrer: int, months: int, refunded: bool, household: bool}  $joiner  Who joins.
     * @param  Plan  $plan  The regular plan by the month.
     * @param  string  $code  The referrer's code.
     * @param  JoinReferralService  $joins  Records the referral, as though referrals were offered.
     * @param  Person  $referrer  The referrer.
     *
     * @throws \LogicException When a service refuses a step.
     */
    private function join(SampleContext $context, array $joiner, Plan $plan, string $code, JoinReferralService $joins, Person $referrer): Person
    {
        $name = $joiner['firstName'].' '.SampleSetWords::FAMILY_NAME;
        $person = $this->people->create(new NewPerson(legalName: $name, dateOfBirth: $context->now->modify('-30 years'), email: strtolower($joiner['firstName'].'.'.SampleSetWords::FAMILY_NAME).'@'.SampleSetWords::EMAIL_DOMAIN));
        $membership = self::accepted($this->memberships->create(new NewMembership($person, $plan)));
        $today = $context->today();
        $day = new BillingDay($today);
        $payments = [];
        for ($month = 0; $month < $joiner['months']; $month++) {
            $start = $day->monthsAfter($today, $month);
            $payments[] = $this->paidTerm($person, $membership, $plan, $start, MembershipDetails::addDays($day->monthsAfter($today, $month + 1), -1), $month === 0 ? LedgerInvoiceType::Joining : LedgerInvoiceType::Renewal);
        }
        $joins->recordReferral($person, $membership, $code, true, 'sample-join-'.$person->public_id);
        if ($joiner['refunded']) {
            [$payment, $invoice] = $payments[1];
            self::accepted($this->ledger->refund(new NewRefund($payment, 'sample-refund-'.$payment->public_id, self::REFUND_REASON, [new RefundPart($this->reader->linesOf($invoice)[0], $payment->amount)])));
        }
        if ($joiner['household']) {
            $household = $this->households->findForPerson($referrer);
            if ($household !== null) {
                self::accepted($this->households->add($household, $person));
            }
        }

        return $person;
    }

    /**
     * A term of a membership, invoiced and paid through the development payment plugin now.
     *
     * @param  Person  $payer  Who pays.
     * @param  Membership  $membership  The membership.
     * @param  Plan  $plan  Its plan.
     * @param  string  $start  The term's first day, `Y-m-d`.
     * @param  string  $end  Its last day, `Y-m-d`.
     * @param  LedgerInvoiceType  $type  A joining or a renewal.
     * @return array{0: Payment, 1: Invoice}
     *
     * @throws \LogicException When the ledger refuses it.
     */
    private function paidTerm(Person $payer, Membership $membership, Plan $plan, string $start, string $end, LedgerInvoiceType $type): array
    {
        $invoice = self::accepted($this->ledger->raise(new NewInvoice(
            $payer,
            $type,
            [new PricedLine(new DueItem(InvoiceLineType::MembershipTerm, $membership->public_id, sprintf(SampleSetWords::REASONS['term'], $plan->name, $start, $end), $plan->price(), new LineTerm($start, $end)))],
            $start,
        )));
        $payment = self::accepted($this->ledger->recordPayment(new NewPayment(
            $payer,
            $plan->price(),
            LedgerPaymentMethod::Plugin,
            'sample.'.$invoice->public_id,
            $start,
            $this->reader->linesOf($invoice),
            pluginId: 'SamplePayments',
        )));

        return [$payment, $invoice];
    }

    /**
     * Settle the referrals that qualified, as the daily job does, as though the organization rewarded as given.
     *
     * @param  ReferralRewardType  $reward  The reward.
     * @return int How many it settled.
     */
    private function settle(ReferralRewardType $reward): int
    {
        return $this->app->make(ReferralSettling::class, ['settings' => new SampleSettingsOverlay($this->settings, [ReferralSettings::REWARD => $reward->value])])->settleDue();
    }

    /**
     * Stop at a refusal the set should never meet.
     *
     * @template TAnswer
     *
     * @param  TAnswer|Refusal  $answer  What a service answered.
     * @return TAnswer
     *
     * @throws \LogicException When it refused.
     */
    private static function accepted(mixed $answer): mixed
    {
        if ($answer instanceof Refusal) {
            throw new \LogicException("A sample referral was refused: {$answer->devMessage}");
        }

        return $answer;
    }
}
