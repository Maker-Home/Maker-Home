<?php

declare(strict_types=1);

namespace Providers\PayPal\Tests;

use App\Contracts\Capabilities\CallProof;
use App\Contracts\Capabilities\IncomingCall;
use App\Contracts\Capabilities\ProcessedCall;
use App\Contracts\Capabilities\SubscriptionReport;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\CallProofVerdict;
use App\Enums\Integrations\SubscriptionReportKind;
use App\Support\Refusal;
use PHPUnit\Framework\TestCase;
use Providers\PayPal\PayPalApi;
use Providers\PayPal\PayPalSettings;

/**
 * PayPal's legacy notifications of the subscriptions it runs itself (docs/design.md PAY-54, PAY-56,
 * SEC-26, SEC-28, INT-16): stored unproven, proven by sending the message back exactly as it came to the
 * address the settings fix, checked as meant for the account in the settings, and only then translated
 * for the core, with PayPal's own time and the payment's id with its status.
 */
final class PayPalLegacyNoticeTest extends TestCase
{
    private PayPalHarness $harness;

    private \DateTimeImmutable $now;

    /**
     * Everything a test is given, fresh.
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->now = new \DateTimeImmutable('@1800000000');
        $this->harness = new PayPalHarness($this->now);
    }

    /**
     * A legacy notification is stored unproven and nobody is asked at the door.
     */
    public function test_a_legacy_notification_is_stored_unproven_and_nobody_is_asked_at_the_door(): void
    {
        $call = PayPalHarness::legacy(PayPalHarness::legacyBody(PayPalHarness::subscriptionPayment()), $this->now);

        $proof = $this->harness->provider()->prove($call);

        $this->assertInstanceOf(CallProof::class, $proof);
        $this->assertSame([CallProofVerdict::AskBack, 'I-3XV47BD5TPRA'], [$proof->verdict, $proof->recordKey]);
        $this->assertSame([], $this->harness->paypal->requests());
    }

    /**
     * It is proven by sending it back exactly as it came to the address the settings fix.
     */
    public function test_it_is_proven_by_sending_it_back_exactly_as_it_came_to_the_address_the_settings_fix(): void
    {
        $body = PayPalHarness::legacyBody(PayPalHarness::subscriptionPayment(['notify_url' => 'https://listener.example.org/confirm', 'item_name' => 'Monthly dues & more']));
        $this->harness->paypal->sends($body);

        $proof = $this->harness->provider()->askBack($this->stored($body));

        $this->assertInstanceOf(CallProof::class, $proof);
        $this->assertSame([CallProofVerdict::Proven, 'I-3XV47BD5TPRA'], [$proof->verdict, $proof->recordKey]);
        $asked = $this->harness->paypal->requests();
        $this->assertCount(1, $asked);
        $this->assertSame(PayPalSettings::LEGACY_CONFIRMATION[PayPalSettings::SANDBOX], $asked[0]->url(), 'The address asked is the settings\' and never one the message names.');
        $this->assertSame('cmd=_notify-validate&'.$body, $asked[0]->body());
        $this->assertSame([PayPalApi::USER_AGENT], $asked[0]->header('User-Agent'));
    }

    /**
     * The live environment asks PayPal's live address.
     */
    public function test_the_live_environment_asks_paypal_s_live_address(): void
    {
        $body = PayPalHarness::legacyBody(PayPalHarness::subscriptionPayment());

        $this->harness->provider(['environment' => PayPalSettings::LIVE])->askBack($this->stored($body));

        $this->assertSame('https://ipnpb.paypal.com/cgi-bin/webscr', $this->harness->paypal->requests()[0]->url());
    }

    /**
     * A message PayPal does not confirm is refused.
     */
    public function test_a_message_paypal_does_not_confirm_is_refused(): void
    {
        $sent = PayPalHarness::legacyBody(PayPalHarness::subscriptionPayment());
        $this->harness->paypal->sends($sent);
        $forged = PayPalHarness::legacyBody(PayPalHarness::subscriptionPayment(['mc_gross' => '4500.00']));

        $proof = $this->harness->provider()->askBack($this->stored($forged));

        $this->assertInstanceOf(CallProof::class, $proof);
        $this->assertSame(CallProofVerdict::Refused, $proof->verdict, 'The core discards a refused message and counts it (SEC-28).');
    }

    /**
     * A message PayPal confirms for another account is refused.
     */
    public function test_a_message_paypal_confirms_for_another_account_is_refused(): void
    {
        $byId = PayPalHarness::legacyBody(PayPalHarness::subscriptionPayment(['receiver_id' => 'ZZZZZZZZZZZZZ']));
        $fields = PayPalHarness::subscriptionPayment(['receiver_email' => 'someone-else@example.org', 'business' => 'someone-else@example.org']);
        unset($fields['receiver_id']);
        $byAddress = PayPalHarness::legacyBody($fields);
        $this->harness->paypal->sends($byId);
        $this->harness->paypal->sends($byAddress);

        foreach ([$byId, $byAddress] as $body) {
            $proof = $this->harness->provider()->askBack($this->stored($body));

            $this->assertInstanceOf(CallProof::class, $proof);
            $this->assertSame(CallProofVerdict::Refused, $proof->verdict);
        }
    }

    /**
     * A message with no merchant id is meant for the account by its address.
     */
    public function test_a_message_with_no_merchant_id_is_meant_for_the_account_by_its_address(): void
    {
        $fields = PayPalHarness::subscriptionPayment(['receiver_email' => 'Payments@Example.org']);
        unset($fields['receiver_id']);
        $body = PayPalHarness::legacyBody($fields);
        $this->harness->paypal->sends($body);

        $proof = $this->harness->provider()->askBack($this->stored($body));

        $this->assertInstanceOf(CallProof::class, $proof);
        $this->assertSame(CallProofVerdict::Proven, $proof->verdict);
    }

    /**
     * Settings with no account to check against tell nothing now and ask nobody.
     */
    public function test_settings_with_no_account_to_check_against_tell_nothing_now_and_ask_nobody(): void
    {
        $body = PayPalHarness::legacyBody(PayPalHarness::subscriptionPayment());
        $unset = $this->harness->provider(['merchantId' => null, 'accountEmail' => null])->askBack($this->stored($body));
        $this->assertSame([], $this->harness->paypal->requests());

        $this->assertInstanceOf(Refusal::class, $unset);
        $this->assertSame(RefusalCode::Unavailable, $unset->code);
    }

    /**
     * A payment received is reported with PayPal's time and the payment's id with its status.
     */
    public function test_a_payment_received_is_reported_with_paypal_s_time_and_the_payment_s_id_with_its_status(): void
    {
        $processed = $this->harness->provider()->process($this->stored(PayPalHarness::legacyBody(PayPalHarness::subscriptionPayment())));

        $this->assertInstanceOf(ProcessedCall::class, $processed);
        $report = $processed->reports[0] ?? null;
        $this->assertInstanceOf(SubscriptionReport::class, $report);
        $this->assertSame(
            [SubscriptionReportKind::PaymentReceived, 'I-3XV47BD5TPRA', '61E67681CH3238416', 'Completed', 4500, 'USD', 'member@example.org'],
            [$report->kind, $report->subscriptionKey, $report->paymentReference, $report->providerStatus, $report->amount?->amount, $report->amount?->currency, $report->payerAddress],
        );
        $this->assertSame('2027-01-14T16:30:00+00:00', $report->at->setTimezone(new \DateTimeZone('UTC'))->format('c'), 'PayPal writes its time in its own zone.');
    }

    /**
     * Each kind of message is translated as itself.
     */
    public function test_each_kind_of_message_is_translated_as_itself(): void
    {
        $cases = [
            'failed' => [['txn_type' => 'subscr_failed', 'payment_status' => 'Failed'], SubscriptionReportKind::PaymentFailed, '61E67681CH3238416'],
            'skipped' => [['txn_type' => 'recurring_payment_skipped', 'txn_id' => '', 'payment_status' => ''], SubscriptionReportKind::PaymentFailed, 'a2c3d1f0b9e8a'],
            'denied' => [['payment_status' => 'Denied'], SubscriptionReportKind::PaymentFailed, '61E67681CH3238416'],
            'canceled' => [['txn_type' => 'subscr_cancel', 'txn_id' => '', 'payment_status' => '', 'subscr_date' => '10:00:00 Feb 01, 2027 PST', 'payment_date' => ''], SubscriptionReportKind::Ended, null],
            'expired' => [['txn_type' => 'subscr_eot', 'txn_id' => '', 'payment_status' => ''], SubscriptionReportKind::Ended, null],
            'refunded' => [['txn_type' => '', 'payment_status' => 'Refunded', 'mc_gross' => '-45.00', 'txn_id' => '7MS51296C8217391L', 'parent_txn_id' => '61E67681CH3238416'], SubscriptionReportKind::Refunded, '61E67681CH3238416'],
            'pending' => [['payment_status' => 'Pending'], SubscriptionReportKind::Other, '61E67681CH3238416'],
            'signed up' => [['txn_type' => 'subscr_signup', 'txn_id' => '', 'payment_status' => '', 'mc_gross' => '', 'mc_amount3' => '45.00', 'period3' => '1 M'], SubscriptionReportKind::Other, null],
        ];
        foreach ($cases as $name => [$changes, $kind, $payment]) {
            $fields = array_filter(PayPalHarness::subscriptionPayment($changes), static fn (string $value): bool => $value !== '');
            $harness = new PayPalHarness($this->now);

            $report = $harness->provider()->process($this->stored(PayPalHarness::legacyBody($fields)))->reports[0] ?? null;

            $this->assertInstanceOf(SubscriptionReport::class, $report, $name);
            $this->assertSame([$kind, $payment], [$report->kind, $report->paymentReference], $name);
        }
    }

    /**
     * A refund names the payment it gives back and its amount without a sign.
     */
    public function test_a_refund_names_the_payment_it_gives_back_and_its_amount_without_a_sign(): void
    {
        $fields = PayPalHarness::subscriptionPayment(['payment_status' => 'Reversed', 'mc_gross' => '-45.00', 'txn_id' => '7MS51296C8217391L', 'parent_txn_id' => '61E67681CH3238416']);
        unset($fields['txn_type']);

        $report = $this->harness->provider()->process($this->stored(PayPalHarness::legacyBody($fields)))->reports[0] ?? null;

        $this->assertInstanceOf(SubscriptionReport::class, $report);
        $this->assertSame([SubscriptionReportKind::Refunded, '61E67681CH3238416', 'Reversed', 4500], [$report->kind, $report->paymentReference, $report->providerStatus, $report->amount?->amount]);
    }

    /**
     * A sign up carries its amount and interval.
     */
    public function test_a_sign_up_carries_its_amount_and_interval(): void
    {
        $fields = array_filter(PayPalHarness::subscriptionPayment(['txn_type' => 'subscr_signup', 'txn_id' => '', 'payment_status' => '', 'mc_gross' => '', 'mc_amount3' => '450.00', 'period3' => '1 Y', 'subscr_date' => '10:00:00 Feb 01, 2027 PST', 'payment_date' => '']), static fn (string $value): bool => $value !== '');

        $report = $this->harness->provider()->process($this->stored(PayPalHarness::legacyBody($fields)))->reports[0] ?? null;

        $this->assertInstanceOf(SubscriptionReport::class, $report);
        $this->assertSame([SubscriptionReportKind::Other, 45000, 12], [$report->kind, $report->amount?->amount, $report->intervalMonths]);
        $this->assertSame('2027-02-01T18:00:00+00:00', $report->at->setTimezone(new \DateTimeZone('UTC'))->format('c'));
    }

    /**
     * Values are read in the character set PayPal names.
     */
    public function test_values_are_read_in_the_character_set_paypal_names(): void
    {
        $body = PayPalHarness::legacyBody(PayPalHarness::subscriptionPayment(['payer_email' => 'member@example.org'])).'&memo=Caf%E9';

        $processed = $this->harness->provider()->process($this->stored($body));

        $this->assertInstanceOf(ProcessedCall::class, $processed);
        $this->assertCount(1, $processed->reports);
    }

    /**
     * A message about no subscription records nothing.
     */
    public function test_a_message_about_no_subscription_records_nothing(): void
    {
        $fields = PayPalHarness::subscriptionPayment(['txn_type' => 'web_accept']);
        unset($fields['subscr_id']);
        $body = PayPalHarness::legacyBody($fields);

        $proof = $this->harness->provider()->prove(PayPalHarness::legacy($body, $this->now));
        $processed = $this->harness->provider()->process($this->stored($body));

        $this->assertInstanceOf(CallProof::class, $proof);
        $this->assertSame('payment:61E67681CH3238416', $proof->recordKey);
        $this->assertInstanceOf(ProcessedCall::class, $processed);
        $this->assertSame([], $processed->reports);
    }

    /**
     * A call that is neither kind of notification is refused at the door.
     */
    public function test_a_call_that_is_neither_kind_of_notification_is_refused_at_the_door(): void
    {
        $proof = $this->harness->provider()->prove(new IncomingCall('hello', 'text/plain', [], $this->now));

        $this->assertInstanceOf(CallProof::class, $proof);
        $this->assertSame(CallProofVerdict::Refused, $proof->verdict);
    }

    /**
     * A legacy notification as it is stored: its body and its type, and no headers.
     *
     * @param  string  $body  Its body.
     */
    private function stored(string $body): IncomingCall
    {
        return new IncomingCall($body, 'application/x-www-form-urlencoded', [], $this->now, 'incoming-'.bin2hex(random_bytes(4)));
    }
}
