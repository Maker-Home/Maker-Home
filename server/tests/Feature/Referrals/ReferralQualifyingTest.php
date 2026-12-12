<?php

declare(strict_types=1);

namespace Tests\Feature\Referrals;

use App\Contracts\Memberships\FreeMonths;
use App\Contracts\Memberships\MembershipRepository;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerAdjustmentType;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Enums\Referrals\ReferralDetail;
use App\Enums\Referrals\ReferralRewardType;
use App\Enums\Referrals\ReferralSettlement;
use App\Enums\Referrals\ReferralStatus;
use App\Models\Ledger\Credit;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceAdjustment;
use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\Payment;
use App\Models\Ledger\Refund;
use App\Models\Memberships\FreeMonthGrant;
use App\Models\Memberships\Membership;
use App\Models\Referrals\Referral;
use App\Support\ActedBy;
use App\Support\Billing\BillingDay;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\NewInvoice;
use App\Support\Ledger\NewRefund;
use App\Support\Ledger\PricedLine;
use App\Support\Ledger\RefundPart;
use App\Support\Memberships\MembershipDetails;
use App\Support\Referrals\ReferralSettings;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Psr\Log\LoggerInterface;
use Tests\Support\MemoryLogger;

/**
 * When a referral qualifies, and when it never can (docs/design.md REF-3, REF-4, PAY-73, P6): a term line
 * counts only where it was paid in full, charged something, and nothing of it was voided or refunded; a
 * line that charged nothing neither counts nor breaks the run; an annual referral earns nothing where its
 * membership ended or lapsed before its day; a run broken by a gap earns nothing as a lapse; and the daily
 * job's guards: one referral's fault leaves the others settled, and a giver's refusal settles nothing. A
 * payment, so the full set, with the clock stopped.
 */
final class ReferralQualifyingTest extends ReferralSettlingTestCase
{
    public function test_an_annual_membership_ended_before_its_day_earns_nothing(): void
    {
        $start = CarbonImmutable::now()->subDays(30);
        $this->travelTo($start);
        $referrer = $this->referrer();
        $referral = $this->referralOf($referrer);
        $this->annualTerm($referral);
        $this->travelTo($start->addDays(10));
        [$admin] = $this->signedIn();
        $this->assertInstanceOf(Membership::class, $this->app->make(MembershipRepository::class)->end($this->stored(Membership::class)->whereKey($referral->membership_id)->sole(), null, 'Moved away.', ActedBy::person($admin)));

        $this->travelTo($start->addDays(30));
        $this->settle();

        $this->assertNothingEarned($referral, ReferralDetail::Ended);
    }

    public function test_an_annual_term_whose_unused_part_was_voided_and_refunded_before_its_day_earns_nothing(): void
    {
        $start = CarbonImmutable::now()->subDays(30);
        $this->travelTo($start);
        $referral = $this->referralOf($this->referrer());
        $term = $this->annualTerm($referral);
        $this->travelTo($start->addDays(10));
        $this->assertInstanceOf(InvoiceAdjustment::class, $this->ledger()->adjust($term['invoice'], $term['line'], LedgerAdjustmentType::Void, 2000, 'The unused days of the term.', ActedBy::system()));
        $credit = $this->stored(Credit::class)->where('given_back_of_line_id', $term['line']->id)->sole();
        $this->assertNotNull($term['payment']);
        $this->assertInstanceOf(Refund::class, $this->ledger()->refundAsMade($term['payment'], 'refund.'.$this->unknownId()->value, 'The unused days of the term.', 2000, by: ActedBy::system(), credit: $credit));

        $this->travelTo($start->addDays(30));
        $this->settle();

        $this->assertNothingEarned($referral, ReferralDetail::Refunded);
    }

    public function test_an_annual_join_moved_down_on_its_second_day_with_most_given_back_earns_nothing(): void
    {
        $start = CarbonImmutable::now()->subDays(30);
        $this->travelTo($start);
        $referral = $this->referralOf($this->referrer());
        $term = $this->annualTerm($referral);
        $this->travelTo($start->addDays(2));
        $membership = $this->stored(Membership::class)->whereKey($referral->membership_id)->sole();
        $change = $this->ledger()->raise(new NewInvoice($this->holderOf($membership), LedgerInvoiceType::PlanChange, [
            new PricedLine(new DueItem(InvoiceLineType::PlanChangeCredit, $membership->public_id, 'The unused days of the year', $this->ledgerRows->money(-2300), givesBackTaxes: [], givesBackLineId: $term['line']->public_id)),
            new PricedLine(new DueItem(InvoiceLineType::PlanChangeCharge, $membership->public_id, 'The days left at the new plan', $this->ledgerRows->money(200))),
        ], $this->fixture->day(0)));
        $this->assertInstanceOf(Invoice::class, $change);

        $this->travelTo($start->addDays(30));
        $this->settle();

        $this->assertNothingEarned($referral, ReferralDetail::Refunded);
    }

    public function test_a_month_a_discount_code_took_the_whole_price_of_neither_counts_nor_breaks_the_run(): void
    {
        $this->assertNothingChargedNeitherCountsNorBreaks('discount');
    }

    public function test_a_month_of_a_plan_priced_at_nothing_neither_counts_nor_breaks_the_run(): void
    {
        $this->assertNothingChargedNeitherCountsNorBreaks('nothingPriced');
    }

    public function test_a_month_whose_whole_price_was_waived_neither_counts_nor_breaks_the_run(): void
    {
        $this->assertNothingChargedNeitherCountsNorBreaks('waived');
    }

    public function test_a_first_yearly_term_a_discount_code_took_the_whole_price_of_earns_nothing(): void
    {
        $this->assertFirstYearChargingNothingEarnsNothing('discount');
    }

    public function test_a_first_yearly_term_of_a_plan_priced_at_nothing_earns_nothing(): void
    {
        $this->assertFirstYearChargingNothingEarnsNothing('nothingPriced');
    }

    public function test_a_first_yearly_term_whose_whole_price_was_waived_earns_nothing(): void
    {
        $this->assertFirstYearChargingNothingEarnsNothing('waived');
    }

    public function test_a_lapse_and_a_return_on_a_new_term_leave_a_gap_that_earns_nothing(): void
    {
        $referral = $this->referralOf($this->referrer());
        $from = $this->fixture->day(-100);
        $terms = $this->monthlyTerms($referral, [true, false], $from);
        $this->assertInstanceOf(InvoiceAdjustment::class, $this->ledger()->voidWhileOwed($terms[1]['invoice'], $terms[1]['line'], 'Lapsed: the unpaid term.'));
        $this->monthlyTerms($referral, [true, true], $this->fixture->day(-10));

        $this->settle();

        $this->assertNothingEarned($referral, ReferralDetail::Lapsed);
    }

    public function test_a_part_refund_inside_the_run_earns_nothing(): void
    {
        $referral = $this->referralOf($this->referrer());
        $terms = $this->monthlyTerms($referral, [true, true, true]);
        $payment = $terms[1]['payment'];
        $this->assertNotNull($payment);
        $this->assertInstanceOf(Refund::class, $this->ledger()->refund(new NewRefund($payment, 'refund.'.$this->unknownId()->value, 'Part back.', [new RefundPart($terms[1]['line'], 500)])));

        $this->settle();

        $this->assertNothingEarned($referral, ReferralDetail::Refunded);
    }

    public function test_a_dispute_lost_inside_the_run_earns_nothing(): void
    {
        $referral = $this->referralOf($this->referrer());
        $terms = $this->monthlyTerms($referral, [true, true, true]);
        $payment = $terms[1]['payment'];
        $this->assertNotNull($payment);
        // A lost dispute is recorded as a refund the payment company made, of the payment, naming no line.
        $this->assertInstanceOf(Refund::class, $this->ledger()->refundAsMade($payment, 'dispute.'.$this->unknownId()->value, 'Taken back by the payment company: a dispute lost.', self::PRICE, by: ActedBy::system()));

        $this->settle();

        $this->assertNothingEarned($referral, ReferralDetail::Refunded);
    }

    public function test_a_change_of_plan_inside_the_run_neither_counts_nor_breaks_it(): void
    {
        $referral = $this->referralOf($this->referrer());
        $terms = $this->monthlyTerms($referral, [true, true, false]);
        $membership = $this->stored(Membership::class)->whereKey($referral->membership_id)->sole();
        $change = $this->ledger()->raise(new NewInvoice($this->holderOf($membership), LedgerInvoiceType::PlanChange, [
            new PricedLine(new DueItem(InvoiceLineType::PlanChangeCredit, $membership->public_id, 'The unused days of the old plan', $this->ledgerRows->money(-1000), givesBackTaxes: [], givesBackLineId: $terms[1]['line']->public_id)),
            new PricedLine(new DueItem(InvoiceLineType::PlanChangeCharge, $membership->public_id, 'The days left at the new plan', $this->ledgerRows->money(1600))),
        ], $this->fixture->day(0)));
        $this->assertInstanceOf(Invoice::class, $change);
        $this->ledgerRows->pay($change, 600);
        $this->settle();
        $this->assertSame(ReferralStatus::Pending, $this->getStatus($referral)->status, 'The change\'s lines are not terms.');

        $this->pay($terms[2]);
        $this->settle();

        $this->assertSame(ReferralSettlement::Rewarded, $this->fresh($referral)->settlement, 'The term the change gave back part of still counts.');
    }

    public function test_one_referral_that_fails_leaves_the_others_settled(): void
    {
        $this->settings->set(ReferralSettings::REWARD, ReferralRewardType::Credit->value);
        $log = $this->logged();
        $referrer = $this->referrer();
        $failing = $this->referralOf($referrer);
        $kept = $this->referralOf($referrer);
        $this->monthlyTerms($failing, [true, true, true]);
        $this->monthlyTerms($kept, [true, true, true]);
        // A credit of another amount already names the failing referral, which the ledger refuses as a fault.
        $this->assertInstanceOf(Credit::class, $this->ledger()->giveCredit($this->people->person(), $this->ledgerRows->money(1), 'Another credit.', 'referral:'.$failing->public_id));

        $this->settle();

        $this->assertFalse($this->fresh($failing)->isSettled());
        $this->assertSame(ReferralSettlement::Rewarded, $this->fresh($kept)->settlement, 'The next referral is settled.');
        $this->assertTrue($log->has('error', 'A referral could not be settled; it is tried again on the next run'));
        $this->settings->set(ReferralSettings::REWARD, ReferralRewardType::FreeMonths->value);
    }

    public function test_a_givers_refusal_settles_nothing_and_the_next_run_tries_again(): void
    {
        $log = $this->logged();
        $referral = $this->referralOf($this->referrer());
        $this->monthlyTerms($referral, [true, true, true]);
        $real = $this->app->make(FreeMonths::class);
        $this->swap(FreeMonths::class, new class($real) implements FreeMonths
        {
            /**
             * @param  FreeMonths  $real  The giver whose counts it answers.
             */
            public function __construct(private readonly FreeMonths $real) {}

            /**
             * Refuse every grant, as a giver refuses for a reason that settles nothing.
             */
            #[\Override]
            public function grant(Membership $membership, int $months, string $reason, ActedBy $grantedBy, ?string $sourceRecord): Refusal
            {
                return new Refusal(RefusalCode::OwnRecord, 'Refused.', 'Refused by the test.');
            }

            /**
             * The months left, as the real giver counts them.
             *
             * @param  list<Membership>  $memberships  The memberships.
             * @return array<int, int>
             */
            #[\Override]
            public function getMonthsLeftByMembership(array $memberships): array
            {
                return $this->real->getMonthsLeftByMembership($memberships);
            }
        });

        $this->settle();

        $this->assertFalse($this->fresh($referral)->isSettled(), 'A refusal settles nothing.');
        $this->assertSame(0, $this->stored(FreeMonthGrant::class)->where('source_record', 'referral:'.$referral->public_id)->count());
        $this->assertTrue($log->has('error', 'The free months of a referral were refused; it is tried again on the next run'));

        $this->swap(FreeMonths::class, $real);
        $this->settle();

        $this->assertSame(ReferralSettlement::Rewarded, $this->fresh($referral)->settlement, 'The next run gives it.');
    }

    /**
     * Assert that a month that charged nothing, by a route, neither counts toward the run nor breaks it:
     * a paid month, that month, and a paid month are pending, and the next paid month qualifies.
     *
     * @param  string  $route  How the month charged nothing ({@see term()}).
     */
    private function assertNothingChargedNeitherCountsNorBreaks(string $route): void
    {
        $referral = $this->referralOf($this->referrer());
        $from = $this->fixture->day(-70);
        $terms = $this->monthlyTerms($referral, [true, $route, true, false], $from);

        $this->settle();
        $pending = $this->getStatus($referral);
        $this->assertSame([ReferralStatus::Pending, max((new BillingDay($from))->monthsAfter($from, 3), $this->fixture->day(0))], [$pending->status, $pending->qualifiesOn], 'The month that charged nothing is not counted.');

        $this->pay($terms[3]);
        $this->settle();

        $this->assertSame(ReferralSettlement::Rewarded, $this->fresh($referral)->settlement, 'It did not break the run.');
    }

    /**
     * Assert that an annual referral whose first yearly term charged nothing, by a route, is no payment: on
     * the day a payment would have qualified it, it earns nothing as not charged, and the job gives nothing.
     *
     * @param  string  $route  How the term charged nothing ({@see term()}).
     */
    private function assertFirstYearChargingNothingEarnsNothing(string $route): void
    {
        $start = CarbonImmutable::now()->subDays(30);
        $this->travelTo($start);
        $referral = $this->referralOf($this->referrer());
        $this->annualTerm($referral, $route);

        $this->travelTo($start->addDays(30));
        $this->settle();

        $this->assertNothingEarned($referral, ReferralDetail::NotCharged);
    }

    /**
     * A yearly term line of a referral's membership from today, paid, or charging nothing by a route.
     *
     * @param  Referral  $referral  The referral.
     * @param  bool|string  $paid  As {@see term()} takes it.
     * @return array{invoice: Invoice, line: InvoiceLine, payment: ?Payment}
     */
    private function annualTerm(Referral $referral, bool|string $paid = true): array
    {
        $today = $this->fixture->day(0);

        return $this->term($referral, $today, MembershipDetails::addDays((new BillingDay($today))->monthsAfter($today, 12), -1), $paid);
    }

    /**
     * Assert that a referral earned nothing, with its detail, is not settled, and gave no reward.
     *
     * @param  Referral  $referral  The referral.
     * @param  ReferralDetail  $detail  Why.
     */
    private function assertNothingEarned(Referral $referral, ReferralDetail $detail): void
    {
        $standing = $this->getStatus($referral);
        $this->assertSame([ReferralStatus::NoReward, $detail, null, null, false], [$standing->status, $standing->detail, $standing->qualifiesOn, $standing->reward, $standing->qualified]);
        $this->assertFalse($this->fresh($referral)->isSettled());
        $this->assertSame(0, $this->stored(FreeMonthGrant::class)->where('source_record', 'referral:'.$referral->public_id)->count(), 'Nothing is given.');
    }

    /**
     * Keep what the job logs, for the run that follows.
     */
    private function logged(): MemoryLogger
    {
        $log = new MemoryLogger;
        $this->swap(LoggerInterface::class, $log);

        return $log;
    }
}
