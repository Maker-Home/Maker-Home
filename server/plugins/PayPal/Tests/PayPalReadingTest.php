<?php

declare(strict_types=1);

namespace Plugins\PayPal\Tests;

use App\Contracts\Capabilities\PaymentPageRequest;
use App\Contracts\Capabilities\PaymentPeriodRequest;
use App\Contracts\Capabilities\PaymentSettlement;
use App\Contracts\Capabilities\PaymentSettlementPage;
use App\Contracts\Capabilities\PluginProblem;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use PHPUnit\Framework\TestCase;
use Plugins\PayPal\PayPalReading;

/**
 * What the PayPal plugin reads as its payouts (docs/design.md PAY-14, PAY-51): each withdrawal of the
 * account's balance to the bank, made by hand or by PayPal's automatic sweep, with the payments, refunds,
 * chargebacks and fees it carried since the withdrawal before it, read from PayPal's transaction search
 * as recorded, the clock stopped. Each adds up, a balance left in the account is an adjustment, the records
 * before the period are read back in windows PayPal takes, and a period PayPal may not show whole yet is
 * read again later.
 */
final class PayPalReadingTest extends TestCase
{
    /** The plugin's world, fresh for each test. */
    private PayPalHarness $harness;

    /**
     * A fresh world.
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->harness = new PayPalHarness;
    }

    /**
     * A withdrawal is read with its payments a refund a chargeback and the fees and adds up.
     */
    public function test_a_withdrawal_is_read_with_its_payments_a_refund_a_chargeback_and_the_fees_and_adds_up(): void
    {
        $paypal = $this->harness->paypal;
        $paypal->transacts('T0400', $this->before(2), '-12.00');
        $first = $paypal->transacts('T0006', $this->within(1), '100.00', '-3.20');
        $second = $paypal->transacts('T0002', $this->within(2), '50.00', '-1.75');
        $paypal->transacts('T1107', $this->within(3), '-20.00', '0.50');
        $paypal->transacts('T1201', $this->within(4), '-30.00');
        $paypal->transacts('T0106', $this->within(5), '-20.00');
        $withdrawal = $paypal->transacts('T0400', $this->within(6), '-75.55');

        $page = $this->harness->plugin()->listSettlements($this->period());

        $this->assertInstanceOf(PaymentSettlementPage::class, $page);
        $this->assertCount(1, $page->settlements, 'The withdrawal before the period is not one of its payouts.');
        $payout = $page->settlements[0];
        $this->assertSame([$withdrawal, $this->within(6)->getTimestamp(), null], [$payout->providerReference, $payout->paidOutAt->getTimestamp(), $page->nextCursor]);
        $this->assertEquals([new Money(15000, 'USD'), new Money(5000, 'USD'), new Money(2445, 'USD'), null, new Money(7555, 'USD')], [$payout->gross, $payout->returned, $payout->fees, $payout->adjustments, $payout->net], 'A refund\'s fee given back is taken off the fees, and a chargeback\'s fee is a fee.');
        $this->assertSame([$first, $second], $payout->chargeProviderReferences);
        $searches = $paypal->searches();
        $this->assertCount(2, $searches, 'The period, then one window before it, where the withdrawal before is found.');
        $this->assertSame(['Y', 'transaction_info', '500', '1'], [$searches[0]['balance_affecting_records_only'] ?? null, $searches[0]['fields'] ?? null, $searches[0]['page_size'] ?? null, $searches[0]['page'] ?? null]);
        $this->assertSame([$this->format($this->period()->from), $this->format($this->period()->until)], [$searches[0]['start_date'] ?? null, $searches[0]['end_date'] ?? null], 'In UTC, with seconds.');
    }

    /**
     * An automatic sweep and a manual withdrawal are each a payout of what came before it.
     */
    public function test_an_automatic_sweep_and_a_manual_withdrawal_are_each_a_payout_of_what_came_before_it(): void
    {
        $paypal = $this->harness->paypal;
        $paypal->transacts('T0403', $this->before(1), '-5.00');
        $first = $paypal->transacts('T0006', $this->within(1), '40.00', '-1.46');
        $sweep = $paypal->transacts('T0401', $this->within(2), '-38.54');
        $second = $paypal->transacts('T0006', $this->within(3), '25.00', '-1.03');
        $manual = $paypal->transacts('T0403', $this->within(4), '-23.97');

        $page = $this->harness->plugin()->listSettlements($this->period());

        $this->assertInstanceOf(PaymentSettlementPage::class, $page);
        $this->assertSame([$sweep, $manual], self::ids($page->settlements));
        $this->assertEquals([[new Money(4000, 'USD'), new Money(146, 'USD'), new Money(3854, 'USD'), [$first]], [new Money(2500, 'USD'), new Money(103, 'USD'), new Money(2397, 'USD'), [$second]]],
            array_map(static fn (PaymentSettlement $payout): array => [$payout->gross, $payout->fees, $payout->net, $payout->chargeProviderReferences], $page->settlements));
    }

    /**
     * A partial withdrawal leaves its balance as an adjustment of it and of the next.
     */
    public function test_a_partial_withdrawal_leaves_its_balance_as_an_adjustment_of_it_and_of_the_next(): void
    {
        $paypal = $this->harness->paypal;
        $paypal->transacts('T0400', $this->before(1), '-1.00');
        $paypal->transacts('T0006', $this->within(1), '100.00');
        $partial = $paypal->transacts('T0403', $this->within(2), '-60.00');
        $paypal->transacts('T0006', $this->within(3), '50.00');
        $next = $paypal->transacts('T0400', $this->within(4), '-90.00');

        $page = $this->harness->plugin()->listSettlements($this->period());

        $this->assertInstanceOf(PaymentSettlementPage::class, $page);
        $this->assertSame([$partial, $next], self::ids($page->settlements));
        $this->assertEquals([[new Money(10000, 'USD'), new Money(-4000, 'USD'), new Money(6000, 'USD')], [new Money(5000, 'USD'), new Money(4000, 'USD'), new Money(9000, 'USD')]],
            array_map(static fn (PaymentSettlement $payout): array => [$payout->gross, $payout->adjustments, $payout->net], $page->settlements), 'The 40.00 left in the balance is taken off the one and added to the next.');
    }

    /**
     * A payout that took back more than it carried pays out below nothing.
     */
    public function test_a_payout_that_took_back_more_than_it_carried_pays_out_below_nothing(): void
    {
        $paypal = $this->harness->paypal;
        $paypal->transacts('T0400', $this->before(1), '-1.00');
        $small = $paypal->transacts('T0006', $this->within(1), '10.00');
        $paypal->transacts('T1107', $this->within(2), '-50.00');
        $back = $paypal->transacts('T0400', $this->within(3), '40.00');

        $page = $this->harness->plugin()->listSettlements($this->period());

        $this->assertInstanceOf(PaymentSettlementPage::class, $page);
        $payout = $page->settlements[0];
        $this->assertSame([$back, [$small]], [$payout->providerReference, $payout->chargeProviderReferences]);
        $this->assertEquals([new Money(1000, 'USD'), new Money(5000, 'USD'), new Money(0, 'USD'), null, new Money(-4000, 'USD')], [$payout->gross, $payout->returned, $payout->fees, $payout->adjustments, $payout->net], 'The money that came into the balance under the withdrawal is what it paid out, below nothing.');
    }

    /**
     * What a withdrawal carried is read back across two windows before the period.
     */
    public function test_what_a_withdrawal_carried_is_read_back_across_two_windows_before_the_period(): void
    {
        $paypal = $this->harness->paypal;
        $paypal->transacts('T0006', $this->before(45), '7.00');
        $paypal->transacts('T0400', $this->before(40), '-7.00');
        $older = $paypal->transacts('T0006', $this->before(35), '20.00');
        $recent = $paypal->transacts('T0006', $this->before(10), '30.00');
        $withdrawal = $paypal->transacts('T0400', $this->within(1), '-50.00');

        $page = $this->harness->plugin()->listSettlements($this->period());

        $this->assertInstanceOf(PaymentSettlementPage::class, $page);
        $payout = $page->settlements[0];
        $this->assertSame([$withdrawal, [$older, $recent]], [$payout->providerReference, $payout->chargeProviderReferences]);
        $this->assertEquals([new Money(5000, 'USD'), null, new Money(5000, 'USD')], [$payout->gross, $payout->adjustments, $payout->net]);
        $searches = $paypal->searches();
        $this->assertCount(3, $searches, 'The period and two windows before it.');
        $this->assertSame([$this->format($this->period()->from->modify('-62 days')), $this->format($this->period()->from->modify('-31 days'))], [$searches[2]['start_date'] ?? null, $searches[2]['end_date'] ?? null]);
    }

    /**
     * A withdrawal with none before it in thirteen windows carries what they hold and is logged.
     */
    public function test_a_withdrawal_with_none_before_it_in_thirteen_windows_carries_what_they_hold_and_is_logged(): void
    {
        $paypal = $this->harness->paypal;
        $paypal->transacts('T0400', $this->before(PayPalReading::WINDOWS_BACK * PayPalReading::WINDOW_DAYS + 2), '-5.00');
        $old = $paypal->transacts('T0006', $this->before(300), '15.00');
        $withdrawal = $paypal->transacts('T0400', $this->within(1), '-15.00');

        $page = $this->harness->plugin()->listSettlements($this->period());

        $this->assertInstanceOf(PaymentSettlementPage::class, $page);
        $this->assertSame([$withdrawal, [$old], null], [$page->settlements[0]->providerReference, $page->settlements[0]->chargeProviderReferences, $page->settlements[0]->adjustments]);
        $this->assertCount(1 + PayPalReading::WINDOWS_BACK, $paypal->searches(), 'No further back than thirteen windows.');
        $logged = array_values(array_filter($this->harness->log->entries(), static fn (array $entry): bool => $entry['level'] === 'info' && ($entry['context']['withdrawalId'] ?? null) === $withdrawal));
        $this->assertCount(1, $logged);
    }

    /**
     * A period that ended within three hours is refused and nothing is asked.
     */
    public function test_a_period_that_ended_within_three_hours_is_refused_and_nothing_is_asked(): void
    {
        $now = $this->harness->clock->now();
        $this->harness->paypal->transacts('T0400', $now->modify('-4 hours'), '-10.00');

        $late = $this->harness->plugin()->listSettlements(new PaymentPeriodRequest($now->modify('-1 day'), $now->modify('-'.(PayPalReading::SHOWN_AFTER_SECONDS - 60).' seconds')));
        $asked = count($this->harness->paypal->searches());
        $settled = $this->harness->plugin()->listSettlements(new PaymentPeriodRequest($now->modify('-1 day'), $now->modify('-'.PayPalReading::SHOWN_AFTER_SECONDS.' seconds')));

        $this->assertInstanceOf(Refusal::class, $late);
        $this->assertSame([RefusalCode::Unavailable, 'PayPal shows a transaction up to three hours after it, so the period is read again later.'], [$late->code, $late->message]);
        $this->assertSame(0, $asked, 'Nothing is asked of PayPal for it.');
        $this->assertInstanceOf(PaymentSettlementPage::class, $settled, 'Three hours after its end, the period is read.');
        $this->assertCount(1, $settled->settlements);
    }

    /**
     * Pages follow the cursor and a cursor it did not give is refused.
     */
    public function test_pages_follow_the_cursor_and_a_cursor_it_did_not_give_is_refused(): void
    {
        $paypal = $this->harness->paypal;
        $paypal->transacts('T0400', $this->before(1), '-1.00');
        $payment = $paypal->transacts('T0006', $this->within(1), '10.00');
        $withdrawals = [
            $paypal->transacts('T0400', $this->within(2), '-10.00'),
            $paypal->transacts('T0401', $this->within(3), '-0.00'),
            $paypal->transacts('T0403', $this->within(4), '-0.00'),
        ];
        $plugin = $this->harness->plugin();
        $period = $this->period();

        $first = $plugin->listSettlements(new PaymentPeriodRequest($period->from, $period->until, new PaymentPageRequest(null, 2)));
        $this->assertInstanceOf(PaymentSettlementPage::class, $first);
        $second = $plugin->listSettlements(new PaymentPeriodRequest($period->from, $period->until, new PaymentPageRequest($first->nextCursor, 2)));
        $foreign = $plugin->listSettlements(new PaymentPeriodRequest($period->from, $period->until, new PaymentPageRequest($payment, 2)));

        $this->assertSame([[$withdrawals[0], $withdrawals[1]], $withdrawals[2]], [self::ids($first->settlements), $first->nextCursor]);
        $this->assertInstanceOf(PaymentSettlementPage::class, $second);
        $this->assertSame([[$withdrawals[2]], null], [self::ids($second->settlements), $second->nextCursor]);
        $this->assertInstanceOf(Refusal::class, $foreign);
        $this->assertSame(RefusalCode::InvalidArgument, $foreign->code, 'A payment\'s id is no withdrawal of the period.');
    }

    /**
     * PayPal not allowing the search asks an admin to set it and settings not complete are refused before it.
     */
    public function test_paypal_not_allowing_the_search_asks_an_admin_to_set_it_and_settings_not_complete_are_refused_before_it(): void
    {
        $this->harness->paypal->refusesSearch();

        $refused = $this->harness->plugin()->listSettlements($this->period());
        $unset = $this->harness->plugin(['clientSecret' => null])->listSettlements($this->period());

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame([RefusalCode::SettingsNeeded, 'PayPal does not let the plugin search the account\'s transactions. Turn on Transaction search for the account\'s REST app.'], [$refused->code, $refused->message], 'An admin must act, so it is not read as a payout on its way.');
        $this->assertInstanceOf(Refusal::class, $unset);
        $this->assertCount(1, $this->harness->paypal->searches(), 'Settings not complete send nothing.');
    }

    /**
     * A reading PayPal refuses until an admin acts is a problem on the plugin's page until it answers again.
     */
    public function test_a_reading_paypal_refuses_until_an_admin_acts_is_a_problem_on_its_page_until_it_answers_again(): void
    {
        $plugin = $this->harness->plugin();
        $this->harness->paypal->refusesSearch();

        $plugin->listSettlements($this->period());
        $problems = $plugin->problems();
        $this->harness->paypal->allowsSearch();
        $plugin->listSettlements($this->period());

        $this->assertEquals([new PluginProblem(
            'Payouts can\'t be read',
            'PayPal does not let the plugin search the account\'s transactions. Turn on Transaction search for the account\'s REST app.',
            $this->harness->clock->now(),
        )], $problems);
        $this->assertSame([], $plugin->problems(), 'Once the reading answers, the problem is gone.');
    }

    /**
     * PayPal failing on its side is read again later.
     */
    public function test_paypal_failing_on_its_side_is_read_again_later(): void
    {
        $this->harness->paypal->refusesSearch(503);

        $refused = $this->harness->plugin()->listSettlements($this->period());

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(RefusalCode::Unavailable, $refused->code);
    }

    /**
     * A hold and its release in two payouts are no money returned in either.
     */
    public function test_a_hold_and_its_release_in_two_payouts_are_no_money_returned_in_either(): void
    {
        $paypal = $this->harness->paypal;
        $paypal->transacts('T0400', $this->before(1), '-1.00');
        $paypal->transacts('T0006', $this->within(1), '100.00');
        $paypal->transacts('T1110', $this->within(2), '-30.00');
        $paypal->transacts('T0400', $this->within(3), '-70.00');
        $paypal->transacts('T1111', $this->within(4), '30.00');
        $paypal->transacts('T0400', $this->within(5), '-30.00');

        $page = $this->harness->plugin()->listSettlements($this->period());

        $this->assertInstanceOf(PaymentSettlementPage::class, $page);
        $this->assertEquals([[null, new Money(-3000, 'USD')], [null, new Money(3000, 'USD')]],
            array_map(static fn (PaymentSettlement $payout): array => [$payout->returned, $payout->adjustments], $page->settlements), 'A dispute\'s hold and its release are adjustments.');
    }

    /**
     * A refund beside a withdrawal the bank sent back is the money returned.
     */
    public function test_a_refund_beside_a_withdrawal_the_bank_sent_back_is_the_money_returned(): void
    {
        $paypal = $this->harness->paypal;
        $paypal->transacts('T0400', $this->before(1), '-1.00');
        $paypal->transacts('T0006', $this->within(1), '100.00');
        $paypal->transacts('T1107', $this->within(2), '-20.00');
        $paypal->transacts('T1101', $this->within(3), '50.00');
        $paypal->transacts('T0400', $this->within(4), '-130.00');

        $page = $this->harness->plugin()->listSettlements($this->period());

        $this->assertInstanceOf(PaymentSettlementPage::class, $page);
        $payout = $page->settlements[0];
        $this->assertEquals([new Money(10000, 'USD'), new Money(2000, 'USD'), new Money(5000, 'USD'), new Money(13000, 'USD')], [$payout->gross, $payout->returned, $payout->adjustments, $payout->net], 'The withdrawal sent back is an adjustment.');
    }

    /**
     * A fee refunded lowers the fees.
     */
    public function test_a_fee_refunded_lowers_the_fees(): void
    {
        $paypal = $this->harness->paypal;
        $paypal->transacts('T0400', $this->before(1), '-1.00');
        $paypal->transacts('T0006', $this->within(1), '100.00', '-3.00');
        $paypal->transacts('T1109', $this->within(2), '1.00');
        $paypal->transacts('T0400', $this->within(3), '-98.00');

        $page = $this->harness->plugin()->listSettlements($this->period());

        $this->assertInstanceOf(PaymentSettlementPage::class, $page);
        $payout = $page->settlements[0];
        $this->assertEquals([new Money(200, 'USD'), null, null], [$payout->fees, $payout->returned, $payout->adjustments]);
    }

    /**
     * A read of three pages asks one access token.
     */
    public function test_a_read_of_three_pages_asks_one_access_token(): void
    {
        $paypal = $this->harness->paypal;
        $paypal->searchesInPagesOf(2);
        $paypal->transacts('T0400', $this->before(1), '-1.00');
        foreach ([1, 2, 3, 4] as $hours) {
            $paypal->transacts('T0006', $this->within($hours), '10.00');
        }
        $paypal->transacts('T0400', $this->within(5), '-40.00');
        $before = $paypal->tokensAsked();

        $page = $this->harness->plugin()->listSettlements($this->period());

        $this->assertInstanceOf(PaymentSettlementPage::class, $page);
        $this->assertCount(4, $paypal->searches(), 'Three pages of the period, and the window before it.');
        $this->assertSame(1, $paypal->tokensAsked() - $before);
        $this->assertEquals(new Money(4000, 'USD'), $page->settlements[0]->gross);
    }

    /**
     * A token run out asks one new one and a second refusal asks an admin.
     */
    public function test_a_token_run_out_asks_one_new_one_and_a_second_refusal_asks_an_admin(): void
    {
        $paypal = $this->harness->paypal;
        $paypal->transacts('T0400', $this->within(1), '-1.00');
        $before = $paypal->tokensAsked();
        $paypal->searchTokenRunsOut();

        $page = $this->harness->plugin()->listSettlements($this->period());
        $asked = $paypal->tokensAsked() - $before;
        $paypal->searchTokenRunsOut(2);
        $refused = $this->harness->plugin()->listSettlements($this->period());

        $this->assertInstanceOf(PaymentSettlementPage::class, $page);
        $this->assertSame(2, $asked, 'One for the read, and one new one after the 401.');
        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(RefusalCode::SettingsNeeded, $refused->code);
    }

    /**
     * The same record given on two pages is counted once.
     */
    public function test_the_same_record_given_on_two_pages_is_counted_once(): void
    {
        $paypal = $this->harness->paypal;
        $paypal->searchesInPagesOf(2, true);
        $paypal->transacts('T0400', $this->before(1), '-1.00');
        $payment = $paypal->transacts('T0006', $this->within(2), '10.00');
        $other = $paypal->transacts('T0006', $this->within(3), '15.00');
        $withdrawal = $paypal->transacts('T0400', $this->within(4), '-25.00');

        $page = $this->harness->plugin()->listSettlements($this->period());

        $this->assertInstanceOf(PaymentSettlementPage::class, $page);
        $this->assertCount(3, $paypal->searches(), 'Two pages of the period, and the window before it.');
        $payout = $page->settlements[0];
        $this->assertSame([$withdrawal, [$payment, $other]], [$payout->providerReference, $payout->chargeProviderReferences]);
        $this->assertEquals([new Money(2500, 'USD'), null], [$payout->gross, $payout->adjustments]);
        $this->assertSame([], $this->warnings(), 'A record given again as it was is no clash.');
    }

    /**
     * A window past the pages one read takes asks an admin.
     */
    public function test_a_window_past_the_pages_one_read_takes_asks_an_admin(): void
    {
        $paypal = $this->harness->paypal;
        $paypal->searchesInPagesOf(1);
        for ($hours = 1; $hours <= 21; $hours++) {
            $paypal->transacts('T0006', $this->within($hours), '1.00');
        }

        $refused = $this->harness->plugin()->listSettlements($this->period());

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(RefusalCode::SettingsNeeded, $refused->code);
        $this->assertCount(20, $paypal->searches());
    }

    /**
     * A record at the period's start is in exactly one payout where the window read back meets the period.
     */
    public function test_a_record_at_the_period_s_start_is_in_exactly_one_payout_where_the_window_read_back_meets_the_period(): void
    {
        $paypal = $this->harness->paypal;
        $paypal->transacts('T0400', $this->before(3), '-1.00');
        $edge = $paypal->transacts('T0006', $this->period()->from, '10.00');
        $paypal->transacts('T0400', $this->within(1), '-10.00');

        $page = $this->harness->plugin()->listSettlements($this->period());

        $this->assertInstanceOf(PaymentSettlementPage::class, $page);
        $this->assertCount(2, $paypal->searches(), 'The period, then the window before it, which ends where the period starts.');
        $this->assertSame([$edge], $page->settlements[0]->chargeProviderReferences);
        $this->assertEquals([new Money(1000, 'USD'), null], [$page->settlements[0]->gross, $page->settlements[0]->adjustments]);
    }

    /**
     * A withdrawal with nothing since the one before has the whole of it as its adjustment.
     */
    public function test_a_withdrawal_with_nothing_since_the_one_before_has_the_whole_of_it_as_its_adjustment(): void
    {
        $paypal = $this->harness->paypal;
        $paypal->transacts('T0400', $this->within(1), '-10.00');
        $paypal->transacts('T0400', $this->within(2), '-25.00');

        $page = $this->harness->plugin()->listSettlements($this->period());

        $this->assertInstanceOf(PaymentSettlementPage::class, $page);
        $payout = $page->settlements[1];
        $this->assertEquals([new Money(0, 'USD'), new Money(0, 'USD'), null, new Money(2500, 'USD'), new Money(2500, 'USD'), []], [$payout->gross, $payout->fees, $payout->returned, $payout->adjustments, $payout->net, $payout->chargeProviderReferences]);
    }

    /**
     * A currency with no minor unit adds up.
     */
    public function test_a_currency_with_no_minor_unit_adds_up(): void
    {
        $paypal = $this->harness->paypal;
        $paypal->transacts('T0400', $this->before(1), '-1', null, 'JPY');
        $payment = $paypal->transacts('T0006', $this->within(1), '1000', '-40', 'JPY');
        $paypal->transacts('T0400', $this->within(2), '-960', null, 'JPY');

        $page = $this->harness->plugin()->listSettlements($this->period());

        $this->assertInstanceOf(PaymentSettlementPage::class, $page);
        $payout = $page->settlements[0];
        $this->assertEquals([new Money(1000, 'JPY'), new Money(40, 'JPY'), null, new Money(960, 'JPY'), [$payment]], [$payout->gross, $payout->fees, $payout->adjustments, $payout->net, $payout->chargeProviderReferences]);
    }

    /**
     * What does not fit is said once for the read by event code and status alone.
     */
    public function test_what_does_not_fit_is_said_once_for_the_read_by_event_code_and_status_alone(): void
    {
        $paypal = $this->harness->paypal;
        $paypal->transacts('T0400', $this->before(1), '-1.00');
        $paypal->transacts('T0006', $this->within(1), '40.00', '1.00');
        $paypal->transacts('T0006', $this->within(2), '30.00', '2.00');
        $pending = $paypal->transacts('T0006', $this->within(3), '12.00', null, 'USD', 'P');
        $twice = $paypal->transacts('T0006', $this->within(4), '20.00');
        $paypal->transacts('T1107', $this->within(4), '-20.00', null, 'USD', 'S', $twice);
        $paypal->transacts('T0400', $this->within(5), '-105.00');

        $page = $this->harness->plugin()->listSettlements($this->period());

        $this->assertInstanceOf(PaymentSettlementPage::class, $page);
        $payout = $page->settlements[0];
        $this->assertNotContains($pending, $payout->chargeProviderReferences, 'A payment not completed is no charge.');
        $this->assertEquals([new Money(9000, 'USD'), new Money(0, 'USD'), new Money(1500, 'USD')], [$payout->gross, $payout->fees, $payout->adjustments], 'The fees given back where kept ones were expected are kept in the arithmetic.');
        $warnings = $this->warnings();
        $this->assertCount(3, $warnings, 'One for each thing, for the whole read.');
        $this->assertSame([['eventCodes' => ['T0006']], ['eventCodes' => ['T0006 and T1107']], ['statuses' => ['P' => 1]]], array_map(static fn (array $entry): array => $entry['context'], $warnings));
        $this->assertStringNotContainsString($twice, (string) json_encode($warnings), 'No id is logged.');
    }

    /**
     * Records of the same second fall in order by their id on every read.
     */
    public function test_records_of_the_same_second_fall_in_order_by_their_id(): void
    {
        $paypal = $this->harness->paypal;
        $paypal->transacts('T0400', $this->before(1), '-1.00');
        $ids = [$paypal->transacts('T0400', $this->within(1), '-0.00'), $paypal->transacts('T0400', $this->within(1), '-0.00'), $paypal->transacts('T0400', $this->within(1), '-0.00')];
        $sorted = $ids;
        sort($sorted, SORT_STRING);

        $page = $this->harness->plugin()->listSettlements($this->period());

        $this->assertInstanceOf(PaymentSettlementPage::class, $page);
        $this->assertSame($sorted, self::ids($page->settlements));
    }

    /**
     * A record of another currency is left out of a withdrawal.
     */
    public function test_a_record_of_another_currency_is_left_out_of_a_withdrawal(): void
    {
        $paypal = $this->harness->paypal;
        $paypal->transacts('T0400', $this->before(1), '-1.00');
        $paypal->transacts('T0400', $this->before(1), '-1.00', null, 'EUR');
        $dollars = $paypal->transacts('T0006', $this->within(1), '30.00', '-1.17');
        $paypal->transacts('T0006', $this->within(2), '80.00', '-2.67', 'EUR');
        $paypal->transacts('T1107', $this->within(3), '-10.00', null, 'EUR');
        $withdrawal = $paypal->transacts('T0400', $this->within(4), '-28.83');

        $page = $this->harness->plugin()->listSettlements($this->period());

        $this->assertInstanceOf(PaymentSettlementPage::class, $page);
        $this->assertSame([$withdrawal], self::ids($page->settlements));
        $payout = $page->settlements[0];
        $this->assertEquals([new Money(3000, 'USD'), null, new Money(117, 'USD'), null, new Money(2883, 'USD'), [$dollars]], [$payout->gross, $payout->returned, $payout->fees, $payout->adjustments, $payout->net, $payout->chargeProviderReferences]);
    }

    /**
     * The warnings the plugin logged.
     *
     * @return list<array<string, mixed>>
     */
    private function warnings(): array
    {
        return array_values(array_filter($this->harness->log->entries(), static fn (array $entry): bool => $entry['level'] === 'warning'));
    }

    /**
     * The period read: the week that ended a day before now.
     */
    private function period(): PaymentPeriodRequest
    {
        $now = $this->harness->clock->now();

        return new PaymentPeriodRequest($now->modify('-8 days'), $now->modify('-1 day'));
    }

    /**
     * A moment some hours into the period.
     *
     * @param  int  $hours  How many hours after its start.
     */
    private function within(int $hours): \DateTimeImmutable
    {
        return $this->period()->from->modify("+{$hours} hours");
    }

    /**
     * A moment some days before the period.
     *
     * @param  int  $days  How many days before its start.
     */
    private function before(int $days): \DateTimeImmutable
    {
        return $this->period()->from->modify("-{$days} days");
    }

    /**
     * A moment as the search is asked for it.
     *
     * @param  \DateTimeImmutable  $at  The moment.
     */
    private function format(\DateTimeImmutable $at): string
    {
        return $at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }

    /**
     * The ids of some payouts, in order.
     *
     * @param  list<PaymentSettlement>  $settlements  The payouts.
     * @return list<string>
     */
    private static function ids(array $settlements): array
    {
        return array_map(static fn (PaymentSettlement $settlement): string => $settlement->providerReference, $settlements);
    }
}
