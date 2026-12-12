<?php

declare(strict_types=1);

namespace Tests\Feature\Metrics;

use App\Enums\Ledger\LedgerExternalMethod;
use App\Models\Ledger\CreditPayout;
use App\Models\Ledger\CreditPayoutOrder;
use App\Models\Ledger\Refund;
use App\Models\PaymentReports\RefundOrder;
use App\Services\Ledger\LedgerPeriods;
use App\Services\Memberships\MembershipDays;
use App\Services\PaymentReports\RefundWorker;
use App\Services\Reports\Money\IncomeByTypeReport;
use App\Services\Reports\Money\PaymentsCollectedMetric;
use App\Support\ActedBy;
use App\Support\Ledger\NewRefund;
use App\Support\Ledger\RefundPart;
use App\Support\Memberships\Money;
use App\Support\Metrics\MetricValue;
use App\Support\Refusal;
use App\Support\Reports\ReportQuery;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Feature\PaymentReports\PaymentReportsTestCase;

/**
 * The metric of the money collected this month (docs/design.md REP-1, REP-4, QUE-1, PAY-41, D310, P6),
 * the clock stopped at each moment a test needs, in a time zone behind UTC that changes its clocks: a
 * payment counts on the day it was received, a refund on the day an admin recorded, else the day the
 * payment company gave, else the day it was recorded, whole, of lines, of credit and of what nothing could
 * take, and a payout of credit on the day it was confirmed, each in its month and not the one beside; the
 * ledger's refunds and its months give each refund the same day in each of the three cases. Money
 * of another currency is left out, the value before is the month before's, the value is the net income by
 * type gives for the same days, and a reading runs no more statements than the source states.
 *
 * The run's database keeps what other tests left, so each figure is read before and after what a test
 * writes, and only the difference is held to.
 */
final class PaymentsCollectedMetricTest extends PaymentReportsTestCase
{
    /** A zone behind UTC that changes its clocks, so a local month's bounds are not UTC's. */
    private const string ZONE = 'America/Los_Angeles';

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->settings->set(SystemSettings::ORGANIZATION_TIME_ZONE, self::ZONE);
    }

    public function test_a_payment_at_a_months_first_and_last_moment_counts_in_that_month_and_as_the_value_before_of_the_next(): void
    {
        [$first, $last, $next] = $this->month();
        $before = $this->collected($first);
        $nextBefore = $this->collected($next);

        $this->at($first.' 00:00:00');
        $this->ledgerRows->pay($this->ledgerRows->invoice(amounts: [1200]));
        $this->at($last.' 23:59:59');
        $this->ledgerRows->pay($this->ledgerRows->invoice(amounts: [800]));

        $after = $this->collected($first);
        $this->assertSame(2000, $after->value - $before->value);
        $this->assertSame([$first, $last, self::CURRENCY, null, false], [$after->from, $after->until, $after->currency, $after->total, $after->valueIsMore]);
        $nextAfter = $this->collected($next);
        $this->assertSame(0, $nextAfter->value - $nextBefore->value, 'Nothing of the next month.');
        $this->assertSame(2000, (int) $nextAfter->previousValue - (int) $nextBefore->previousValue, 'The month before is the whole of the month.');
    }

    public function test_a_refund_counts_whole_on_the_day_an_admin_recorded_or_else_the_day_it_was_recorded(): void
    {
        [$first, $last, $next] = $this->month();
        $before = [$this->collected($first)->value, $this->collected($next)->value];

        // 6000 paid of a 5000 fee at the month's first moment: 1000 is left as credit.
        $this->at($first.' 00:00:00');
        $invoice = $this->ledgerRows->invoice(amounts: [5000]);
        [$fee] = $this->linesOf($invoice);
        $payment = $this->ledgerRows->pay($invoice, 6000);
        // At its last moment 1000 of the fee goes back, recorded then and so counted then.
        $this->at($last.' 23:59:59');
        $this->assertInstanceOf(Refund::class, $this->ledger()->refund(new NewRefund($payment, 'refund.'.$this->unknownId()->value, 'Part of the fee back.', [new RefundPart($fee, 1000)])));
        // At the next month's first moment an admin records 400 handed back on the month's last day: it
        // takes the credit first, and counts on the day the admin gave.
        $this->at($next.' 00:00:00');
        $this->assertInstanceOf(Refund::class, $this->ledger()->recordExternalRefund($payment, $this->ledgerRows->money(400), $last, 'Cash handed back.', null, ActedBy::system()));
        // And 300 more of the credit goes back then, counted then.
        $this->assertInstanceOf(Refund::class, $this->ledger()->refund(new NewRefund($payment, 'refund.'.$this->unknownId()->value, 'Credit back.', [], fromCredit: 300)));

        $this->assertSame([6000 - 1000 - 400, -300], [$this->collected($first)->value - $before[0], $this->collected($next)->value - $before[1]]);
    }

    public function test_a_refund_ordered_here_counts_on_the_day_the_payment_company_gave(): void
    {
        [, $last, $next] = $this->month();
        $before = [$this->collected($last)->value, $this->collected($next)->value];

        $this->at($last.' 00:30:00');
        $paid = $this->paid([1800], refunds: 'pending');
        $order = $this->confirmed($paid['payment'], 700);
        $this->work();
        // A day and more later, in the next month, an admin settles it by hand as given back on the last day.
        $this->at($next.' 01:00:00');
        $settled = DB::transaction(fn (): RefundOrder|Refusal => $this->app->make(RefundWorker::class)->settleByHand($this->fresh($order), 'fake-re-'.$this->unknownId()->value, $last));
        $this->assertInstanceOf(RefundOrder::class, $settled);
        $refund = $this->stored(Refund::class)->where('reference', $order->public_id)->sole();
        $this->assertNull($refund->given_back_on);
        $this->assertSame($next, $this->app->make(MembershipDays::class)->dayOf($refund->created_at), 'Recorded in the next month.');

        $this->assertSame([1800 - 700, 0], [$this->collected($last)->value - $before[0], $this->collected($next)->value - $before[1]]);
    }

    public function test_the_ledgers_refunds_and_its_months_give_a_refund_the_same_day_in_each_case(): void
    {
        [$first, $last, $next] = $this->month();
        $periods = $this->app->make(LedgerPeriods::class);
        $before = $periods->totalsByMonth($first, $next);

        // Ordered here and given back by the payment company on the last day, recorded in the next month.
        $this->at($first.' 00:30:00');
        $paid = $this->paid([1800], refunds: 'pending');
        $order = $this->confirmed($paid['payment'], 700);
        $this->work();
        $this->at($first.' 01:00:00');
        $payment = $this->ledgerRows->pay($this->ledgerRows->invoice(amounts: [5000]), 6000);
        // Recorded at the last day's last moment, with no day given.
        $this->at($last.' 23:59:59');
        $onLast = $this->ledger()->refund(new NewRefund($payment, 'refund.'.$this->unknownId()->value, 'Credit back.', [], fromCredit: 300));
        // Recorded at the next month's first moment: one with the last day an admin gave, one with no day.
        $this->at($next.' 00:00:00');
        $byHand = $this->ledger()->recordExternalRefund($payment, $this->ledgerRows->money(400), $last, 'Cash handed back.', null, ActedBy::system());
        $onNext = $this->ledger()->refund(new NewRefund($payment, 'refund.'.$this->unknownId()->value, 'More credit back.', [], fromCredit: 200));
        $this->at($next.' 01:00:00');
        $this->assertInstanceOf(RefundOrder::class, DB::transaction(fn (): RefundOrder|Refusal => $this->app->make(RefundWorker::class)->settleByHand($this->fresh($order), 'fake-re-'.$this->unknownId()->value, $last)));
        $ordered = $this->stored(Refund::class)->where('reference', $order->public_id)->sole();
        $this->assertInstanceOf(Refund::class, $onLast);
        $this->assertInstanceOf(Refund::class, $byHand);
        $this->assertInstanceOf(Refund::class, $onNext);

        $days = [];
        foreach ($periods->refunds($first, $next) as $given) {
            $days[$given['refund']->id] = $given['day'];
        }
        $ours = [$ordered->id => 700, $onLast->id => 300, $byHand->id => 400, $onNext->id => 200];
        $this->assertSame([$last, $last, $last, $next], array_map(static fn (int $id): ?string => $days[$id] ?? null, array_keys($ours)));
        $byMonth = [];
        foreach ($ours as $id => $amount) {
            $month = substr($days[$id], 0, 7);
            $byMonth[$month] = ($byMonth[$month] ?? 0) + $amount;
        }
        $after = $periods->totalsByMonth($first, $next);
        foreach ([substr($first, 0, 7), substr($next, 0, 7)] as $month) {
            $this->assertSame($byMonth[$month] ?? 0, ($after[$month][self::CURRENCY]['refunded'] ?? 0) - ($before[$month][self::CURRENCY]['refunded'] ?? 0), "The month {$month}.");
        }
    }

    public function test_what_nothing_could_take_is_refunded_with_the_rest(): void
    {
        [$first] = $this->month();
        $this->at($first.' 12:00:00');
        $before = $this->collected($first)->value;
        $payer = $this->people->person();
        $invoice = $this->ledgerRows->invoice($payer, [5000]);
        $payment = $this->ledgerRows->pay($invoice, 6000);
        // The 1000 left as credit is spent on another invoice, so a refund of the whole payment finds 5000
        // of the fee and keeps 1000 as what nothing could take.
        $this->assertSame(1000, $this->ledger()->spendCredit($this->ledgerRows->invoice($payer, [1000])));

        $refund = $this->ledger()->recordExternalRefund($payment, $this->ledgerRows->money(6000), $first, 'All of it back.', null, ActedBy::system());

        $this->assertInstanceOf(Refund::class, $refund);
        $this->assertSame(1000, $refund->unapplied_amount);
        $this->assertSame(0, $this->collected($first)->value - $before, 'All that came in went back.');
    }

    public function test_a_payout_of_credit_counts_on_the_day_it_was_confirmed(): void
    {
        [$first, $last, $next] = $this->month();
        $before = [$this->collected($first)->value, $this->collected($next)->value];
        $this->at($first.' 12:00:00');
        $payer = $this->people->person();
        $this->ledgerRows->pay($this->ledgerRows->invoice($payer, [5000]), 6000);
        $admin = $this->people->person();

        $this->at($last.' 23:59:59');
        $order = $this->ledger()->orderPayout($payer, $this->ledgerRows->money(1000), LedgerExternalMethod::Check, null, ActedBy::person($admin));
        $this->assertInstanceOf(CreditPayoutOrder::class, $order);
        $this->at($next.' 00:00:00');
        $this->assertInstanceOf(CreditPayout::class, $this->ledger()->confirmPayout($order, ActedBy::person($admin)));

        $this->assertSame([6000, -1000], [$this->collected($first)->value - $before[0], $this->collected($next)->value - $before[1]]);
    }

    public function test_money_of_another_currency_is_left_out_and_never_added(): void
    {
        [$first] = $this->month();
        $this->at($first.' 12:00:00');
        $before = $this->collected($first)->value;

        $this->settings->set(SystemSettings::ORGANIZATION_CURRENCY, 'CAD');
        $other = $this->ledgerRows->pay($this->ledgerRows->invoice(amounts: [9000]));
        $this->settings->set(SystemSettings::ORGANIZATION_CURRENCY, self::CURRENCY);
        $this->ledgerRows->pay($this->ledgerRows->invoice(amounts: [500]));

        $this->assertSame('CAD', $other->currency);
        $after = $this->collected($first);
        $this->assertSame([500, self::CURRENCY], [$after->value - $before, $after->currency]);
    }

    public function test_the_value_is_the_net_income_by_type_gives_for_the_same_days(): void
    {
        [$first, $last, $next] = $this->month();
        $this->at($first.' 09:00:00');
        $payer = $this->people->person();
        $invoice = $this->ledgerRows->invoice($payer, [10000, 2500], taxes: [0 => [['State tax', 60000, 600]]]);
        [$taxed] = $this->linesOf($invoice);
        $payment = $this->ledgerRows->pay($invoice, 15000);
        $this->at($first.' 20:00:00');
        $this->assertSame(1500, $this->ledger()->spendCredit($this->ledgerRows->invoice($payer, [1500])));
        $this->assertInstanceOf(Refund::class, $this->ledger()->refund(new NewRefund($payment, 'refund.'.$this->unknownId()->value, 'Half back.', [new RefundPart($taxed, 5300)], fromCredit: 100)));
        $admin = $this->people->person();
        $order = $this->ledger()->orderPayout($payer, $this->ledgerRows->money(200), LedgerExternalMethod::Check, null, ActedBy::person($admin));
        $this->assertInstanceOf(CreditPayoutOrder::class, $order);
        $this->assertInstanceOf(CreditPayout::class, $this->ledger()->confirmPayout($order, ActedBy::person($admin)));
        // Recorded in the month after the next, 400 handed back on the next month's first day counts in that
        // month, and in neither of the others.
        $lastOfNext = CarbonImmutable::parse($next)->endOfMonth()->format('Y-m-d');
        $this->at(CarbonImmutable::parse($next)->addMonthNoOverflow()->format('Y-m-d').' 09:00:00');
        $this->assertInstanceOf(Refund::class, $this->ledger()->recordExternalRefund($payment, $this->ledgerRows->money(400), $next, 'Cash handed back.', null, ActedBy::system()));

        foreach ([[$first, $last], [$next, $lastOfNext]] as [$from, $to]) {
            $net = array_values(array_filter($this->app->make(IncomeByTypeReport::class)->moneyTotals(new ReportQuery($from, $to, $this->app->make(MembershipDays::class)->momentOf($to)))['net'], static fn (Money $money): bool => $money->currency === self::CURRENCY));
            $this->assertCount(1, $net);
            $this->assertSame($net[0]->amount, $this->collected($from)->value, "The month of {$from}.");
        }
    }

    public function test_a_reading_runs_no_more_statements_than_the_source_states(): void
    {
        [$first] = $this->month();
        $this->at($first.' 12:00:00');
        $payment = $this->ledgerRows->pay($this->ledgerRows->invoice(amounts: [1000]), 1500);
        $this->assertInstanceOf(Refund::class, $this->ledger()->refund(new NewRefund($payment, 'refund.'.$this->unknownId()->value, 'Credit back.', [], fromCredit: 500)));
        $source = $this->app->make(PaymentsCollectedMetric::class);

        $statements = 0;
        DB::listen(static function () use (&$statements): void {
            $statements++;
        });
        $this->collected($first);

        $this->assertGreaterThan(0, $statements);
        $this->assertLessThanOrEqual($source->statements(), $statements);
    }

    /**
     * A month two from now in the organization's days, its last day and the next month's first.
     *
     * @return array{0: string, 1: string, 2: string} Each `Y-m-d`.
     */
    private function month(): array
    {
        $start = CarbonImmutable::now(self::ZONE)->addMonthsNoOverflow(2)->startOfMonth();

        return [$start->format('Y-m-d'), $start->endOfMonth()->format('Y-m-d'), $start->addMonthNoOverflow()->format('Y-m-d')];
    }

    /**
     * Stop the clock at a moment in the organization's time zone.
     *
     * @param  string  $moment  `Y-m-d H:i:s` there.
     */
    private function at(string $moment): void
    {
        $this->travelTo(CarbonImmutable::parse($moment, self::ZONE));
    }

    /**
     * The metric as it is worked out at noon of a day, in the organization's time zone.
     *
     * @param  string  $day  The day, `Y-m-d`.
     */
    private function collected(string $day): MetricValue
    {
        $values = $this->app->make(PaymentsCollectedMetric::class)->read([PaymentsCollectedMetric::KEY], CarbonImmutable::parse($day.' 12:00:00', self::ZONE)->toDateTimeImmutable());
        $this->assertCount(1, $values);

        return $values[0];
    }
}
