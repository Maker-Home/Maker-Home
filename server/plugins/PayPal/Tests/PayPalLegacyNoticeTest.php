<?php

declare(strict_types=1);

namespace Plugins\PayPal\Tests;

use App\Contracts\Capabilities\IncomingWebhook;
use App\Contracts\Capabilities\SubscriptionReport;
use App\Contracts\Capabilities\WebhookResult;
use App\Contracts\Capabilities\WebhookVerification;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\SubscriptionReportType;
use App\Enums\Integrations\WebhookVerificationStatus;
use App\Support\Refusal;
use PHPUnit\Framework\TestCase;
use Plugins\PayPal\PayPalApi;
use Plugins\PayPal\PayPalSettings;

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

        $proof = $this->harness->plugin()->verify($call);

        $this->assertInstanceOf(WebhookVerification::class, $proof);
        $this->assertSame([WebhookVerificationStatus::VerifyWithSender, 'I-3XV47BD5TPRA'], [$proof->status, $proof->recordKey]);
        $this->assertSame([], $this->harness->paypal->requests());
    }

    /**
     * It is proven by sending it back exactly as it came to the address the settings fix.
     */
    public function test_it_is_proven_by_sending_it_back_exactly_as_it_came_to_the_address_the_settings_fix(): void
    {
        $body = PayPalHarness::legacyBody(PayPalHarness::subscriptionPayment(['notify_url' => 'https://listener.example.org/confirm', 'item_name' => 'Monthly dues & more']));
        $this->harness->paypal->sends($body);

        $proof = $this->harness->plugin()->verifyWithSender($this->stored($body));

        $this->assertInstanceOf(WebhookVerification::class, $proof);
        $this->assertSame([WebhookVerificationStatus::Verified, 'I-3XV47BD5TPRA'], [$proof->status, $proof->recordKey]);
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

        $this->harness->plugin([PayPalSettings::SANDBOX_SETTING => false])->verifyWithSender($this->stored($body));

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

        $proof = $this->harness->plugin()->verifyWithSender($this->stored($forged));

        $this->assertInstanceOf(WebhookVerification::class, $proof);
        $this->assertSame(WebhookVerificationStatus::Refused, $proof->status, 'The core discards a refused message and counts it (SEC-28).');
    }

    /**
     * A message PayPal confirms for another account is proven and reports nothing.
     */
    public function test_a_message_paypal_confirms_for_another_account_is_proven_and_reports_nothing(): void
    {
        $byId = PayPalHarness::legacyBody(PayPalHarness::subscriptionPayment(['receiver_id' => 'ZZZZZZZZZZZZZ']));
        $fields = PayPalHarness::subscriptionPayment(['receiver_email' => 'someone-else@example.org', 'business' => 'someone-else@example.org']);
        unset($fields['receiver_id']);
        $byAddress = PayPalHarness::legacyBody($fields);
        $others = [$byId, $byAddress];
        for ($sent = 0; $sent < 10; $sent++) {
            $others[] = PayPalHarness::legacyBody(PayPalHarness::subscriptionPayment(['receiver_id' => 'ZZZZZZZZZZZZZ', 'txn_id' => sprintf('OTHERACCOUNT%05d', $sent)]));
        }
        $plugin = $this->harness->plugin();

        foreach ($others as $body) {
            $this->harness->paypal->sends($body);
            $proof = $plugin->verifyWithSender($this->stored($body));
            $processed = $plugin->handle($this->stored($body));

            $this->assertInstanceOf(WebhookVerification::class, $proof);
            $this->assertSame(WebhookVerificationStatus::Verified, $proof->status, 'PayPal says it is genuine, so nothing is counted against PayPal\'s own address (SEC-28).');
            $this->assertInstanceOf(WebhookResult::class, $processed);
            $this->assertSame([], $processed->reports);
            $this->assertStringContainsString('another account', $processed->summary);
        }
    }

    /**
     * A message posted again is named alike and a notice of no payment by its type and its body.
     */
    public function test_a_message_posted_again_is_named_alike_and_a_notice_of_no_payment_by_its_type_and_its_body(): void
    {
        $payment = PayPalHarness::legacyBody(PayPalHarness::subscriptionPayment());
        $ended = array_filter(PayPalHarness::subscriptionPayment(['txn_type' => 'subscr_eot', 'txn_id' => '', 'payment_status' => '', 'payment_date' => '']), static fn (string $value): bool => $value !== '');
        $endedBody = PayPalHarness::legacyBody($ended);
        $endedOther = PayPalHarness::legacyBody([...$ended, 'ipn_track_id' => 'b7d4e2a1c0f9b']);
        foreach ([$payment, $endedBody, $endedOther] as $body) {
            $this->harness->paypal->sends($body);
        }
        $plugin = $this->harness->plugin();

        [$first, $again, $endedFirst, $endedAgain, $endedNext] = array_map(fn (string $body): ?string => $this->eventId($plugin->verifyWithSender($this->stored($body))), [$payment, $payment, $endedBody, $endedBody, $endedOther]);

        $this->assertSame('payment:61E67681CH3238416:Completed', $first, 'A payment is named by its id with its status (PAY-54 step 4).');
        $this->assertSame($first, $again, 'A message posted again is the same call, so the worker sets it aside.');
        $this->assertNotNull($endedFirst);
        $this->assertStringStartsWith('notice:subscr_eot:I-3XV47BD5TPRA:', $endedFirst, 'A notice of no payment is named by its type, its subscription and a digest of its body.');
        $this->assertSame($endedFirst, $endedAgain);
        $this->assertNotSame($endedFirst, $endedNext, 'Another notice of the same type is another call.');
    }

    /**
     * A message with no merchant id is meant for the account by its address.
     */
    public function test_a_message_with_no_merchant_id_is_meant_for_the_account_by_its_address(): void
    {
        $byReceiver = PayPalHarness::subscriptionPayment(['receiver_email' => 'Payments@Example.org', 'business' => 'someone-else@example.org']);
        unset($byReceiver['receiver_id']);
        $byBusiness = PayPalHarness::subscriptionPayment(['business' => 'PAYMENTS@example.ORG']);
        unset($byBusiness['receiver_id'], $byBusiness['receiver_email']);

        foreach (['receiver_email' => $byReceiver, 'business' => $byBusiness] as $case => $fields) {
            $body = PayPalHarness::legacyBody($fields);
            $this->harness->paypal->sends($body);

            $proof = $this->harness->plugin()->verifyWithSender($this->stored($body));
            $processed = $this->harness->plugin()->handle($this->stored($body));

            $this->assertInstanceOf(WebhookVerification::class, $proof, $case);
            $this->assertSame(WebhookVerificationStatus::Verified, $proof->status, $case);
            $this->assertInstanceOf(WebhookResult::class, $processed, $case);
            $this->assertCount(1, $processed->reports, "{$case}: the address, in any case of letters, says the message is the account's own.");
            $this->assertSame(SubscriptionReportType::PaymentReceived, $processed->reports[0]->type, $case);
        }
    }

    /**
     * A message of paypal's other environment than the settings' cannot be proven now and says so once.
     */
    public function test_a_message_of_paypal_s_other_environment_than_the_settings_cannot_be_proven_now_and_says_so_once(): void
    {
        $sandbox = PayPalHarness::legacyBody(PayPalHarness::subscriptionPayment());
        $fields = PayPalHarness::subscriptionPayment();
        unset($fields['test_ipn']);
        $live = PayPalHarness::legacyBody($fields);
        $cases = [
            'a sandbox message, the settings live' => [false, $sandbox],
            'a live message, the settings sandbox' => [true, $live],
        ];

        foreach ($cases as $case => [$sandboxOn, $body]) {
            $harness = new PayPalHarness($this->now);
            $plugin = $harness->plugin([PayPalSettings::SANDBOX_SETTING => $sandboxOn]);

            $answers = [$plugin->verify(PayPalHarness::legacy($body, $this->now)), $plugin->verify(PayPalHarness::legacy($body, $this->now))];

            foreach ($answers as $result) {
                $this->assertInstanceOf(Refusal::class, $result, "{$case}: the other environment would answer INVALID to a genuine message.");
                $this->assertSame(RefusalCode::Unavailable, $result->code, "{$case}: so PayPal sends it again.");
            }
            $this->assertSame(['A PayPal legacy notification is of PayPal\'s other environment than the one in the settings'], $harness->log->messages('error'), "{$case}: one error, under a claim.");
            $this->assertSame([], $harness->paypal->requests(), $case);
        }
        $same = $this->harness->plugin([PayPalSettings::SANDBOX_SETTING => false])->verify(PayPalHarness::legacy($live, $this->now));
        $this->assertInstanceOf(WebhookVerification::class, $same, 'A live message with the settings live is asked back.');
        $this->assertSame(WebhookVerificationStatus::VerifyWithSender, $same->status);
    }

    /**
     * Two part refunds of one payment are reported apart.
     */
    public function test_two_part_refunds_of_one_payment_are_reported_apart(): void
    {
        $refund = static fn (string $id): array => PayPalHarness::subscriptionPayment(['txn_type' => '', 'payment_status' => 'Refunded', 'mc_gross' => '-10.00', 'txn_id' => $id, 'parent_txn_id' => '61E67681CH3238416']);

        $reports = array_map(fn (string $id): mixed => $this->harness->plugin()->handle($this->stored(PayPalHarness::legacyBody(array_filter($refund($id), static fn (string $value): bool => $value !== ''))))->reports[0] ?? null, ['7MS51296C8217391L', '8NT62307D9328402M']);

        foreach ($reports as $report) {
            $this->assertInstanceOf(SubscriptionReport::class, $report);
            $this->assertSame([SubscriptionReportType::Refunded, '61E67681CH3238416', 'Refunded'], [$report->type, $report->paymentReference, $report->providerStatus]);
        }
        $this->assertSame(['7MS51296C8217391L', '8NT62307D9328402M'], array_map(static fn (mixed $report): ?string => $report instanceof SubscriptionReport ? $report->refundReference : null, $reports), 'Each carries the refund\'s own id, so the second is not taken for the first sent again.');
    }

    /**
     * Settings with either half of the account missing tell nothing now and ask nobody.
     */
    public function test_settings_with_either_half_of_the_account_missing_tell_nothing_now_and_ask_nobody(): void
    {
        $withId = PayPalHarness::legacyBody(PayPalHarness::subscriptionPayment());
        $fields = PayPalHarness::subscriptionPayment();
        unset($fields['receiver_id']);
        $withoutId = PayPalHarness::legacyBody($fields);
        $settings = ['the merchant id alone' => ['accountEmail' => null], 'the address alone' => ['merchantId' => null], 'neither' => ['merchantId' => null, 'accountEmail' => null]];

        foreach ($settings as $case => $changes) {
            foreach (['with a merchant id' => $withId, 'without one' => $withoutId] as $message => $body) {
                $this->harness->paypal->sends($body);
                $plugin = $this->harness->plugin($changes);

                $atTheDoor = $plugin->verify(PayPalHarness::legacy($body, $this->now));
                $askedBack = $plugin->verifyWithSender($this->stored($body));

                foreach (['at the door' => $atTheDoor, 'asked back' => $askedBack] as $where => $result) {
                    $this->assertInstanceOf(Refusal::class, $result, "{$case}, {$message}, {$where}: a genuine message is never refused for a setting missing.");
                    $this->assertSame(RefusalCode::Unavailable, $result->code, 'So PayPal sends it again (R357).');
                }
            }
        }
        $this->assertSame([], $this->harness->paypal->requests());
    }

    /**
     * A payment received is reported with PayPal's time and the payment's id with its status.
     */
    public function test_a_payment_received_is_reported_with_paypal_s_time_and_the_payment_s_id_with_its_status(): void
    {
        $processed = $this->harness->plugin()->handle($this->stored(PayPalHarness::legacyBody(PayPalHarness::subscriptionPayment())));

        $this->assertInstanceOf(WebhookResult::class, $processed);
        $report = $processed->reports[0] ?? null;
        $this->assertInstanceOf(SubscriptionReport::class, $report);
        $this->assertSame(
            [SubscriptionReportType::PaymentReceived, 'I-3XV47BD5TPRA', '61E67681CH3238416', 'Completed', 4500, 'USD', 'member@example.org'],
            [$report->type, $report->subscriptionKey, $report->paymentReference, $report->providerStatus, $report->amount?->amount, $report->amount?->currency, $report->payerAddress],
        );
        $this->assertSame('2027-01-14T16:30:00+00:00', $report->at->setTimezone(new \DateTimeZone('UTC'))->format('c'), 'PayPal writes its time in its own zone.');
    }

    /**
     * Each type of message is translated as itself.
     */
    public function test_each_type_of_message_is_translated_as_itself(): void
    {
        $cases = [
            'failed' => [['txn_type' => 'subscr_failed', 'payment_status' => 'Failed'], SubscriptionReportType::PaymentFailed, '61E67681CH3238416'],
            'skipped' => [['txn_type' => 'recurring_payment_skipped', 'txn_id' => '', 'payment_status' => ''], SubscriptionReportType::PaymentFailed, 'a2c3d1f0b9e8a'],
            'denied' => [['payment_status' => 'Denied'], SubscriptionReportType::PaymentFailed, '61E67681CH3238416'],
            'canceled' => [['txn_type' => 'subscr_cancel', 'txn_id' => '', 'payment_status' => '', 'subscr_date' => '10:00:00 Feb 01, 2027 PST', 'payment_date' => ''], SubscriptionReportType::Ended, null],
            'expired' => [['txn_type' => 'subscr_eot', 'txn_id' => '', 'payment_status' => ''], SubscriptionReportType::Ended, null],
            'refunded' => [['txn_type' => '', 'payment_status' => 'Refunded', 'mc_gross' => '-45.00', 'txn_id' => '7MS51296C8217391L', 'parent_txn_id' => '61E67681CH3238416'], SubscriptionReportType::Refunded, '61E67681CH3238416'],
            'pending' => [['payment_status' => 'Pending'], SubscriptionReportType::Other, '61E67681CH3238416'],
            'outstanding payment' => [['txn_type' => 'recurring_payment_outstanding_payment'], SubscriptionReportType::PaymentReceived, '61E67681CH3238416'],
            'outstanding payment failed' => [['txn_type' => 'recurring_payment_outstanding_payment_failed', 'payment_status' => 'Failed'], SubscriptionReportType::PaymentFailed, '61E67681CH3238416'],
            'signed up' => [['txn_type' => 'subscr_signup', 'txn_id' => '', 'payment_status' => '', 'mc_gross' => '', 'mc_amount3' => '45.00', 'period3' => '1 M'], SubscriptionReportType::Other, null],
        ];
        foreach ($cases as $name => [$changes, $type, $payment]) {
            $fields = array_filter(PayPalHarness::subscriptionPayment($changes), static fn (string $value): bool => $value !== '');
            $harness = new PayPalHarness($this->now);

            $report = $harness->plugin()->handle($this->stored(PayPalHarness::legacyBody($fields)))->reports[0] ?? null;

            $this->assertInstanceOf(SubscriptionReport::class, $report, $name);
            $this->assertSame([$type, $payment], [$report->type, $report->paymentReference], $name);
        }
    }

    /**
     * A refund names the payment it gives back and its amount without a sign.
     */
    public function test_a_refund_names_the_payment_it_gives_back_and_its_amount_without_a_sign(): void
    {
        $fields = PayPalHarness::subscriptionPayment(['payment_status' => 'Reversed', 'mc_gross' => '-45.00', 'txn_id' => '7MS51296C8217391L', 'parent_txn_id' => '61E67681CH3238416']);
        unset($fields['txn_type']);

        $report = $this->harness->plugin()->handle($this->stored(PayPalHarness::legacyBody($fields)))->reports[0] ?? null;

        $this->assertInstanceOf(SubscriptionReport::class, $report);
        $this->assertSame([SubscriptionReportType::Refunded, '61E67681CH3238416', 'Reversed', 4500], [$report->type, $report->paymentReference, $report->providerStatus, $report->amount?->amount]);
    }

    /**
     * A sign up carries its amount and interval.
     */
    public function test_a_sign_up_carries_its_amount_and_interval(): void
    {
        $fields = array_filter(PayPalHarness::subscriptionPayment(['txn_type' => 'subscr_signup', 'txn_id' => '', 'payment_status' => '', 'mc_gross' => '', 'mc_amount3' => '450.00', 'period3' => '1 Y', 'subscr_date' => '10:00:00 Feb 01, 2027 PST', 'payment_date' => '']), static fn (string $value): bool => $value !== '');

        $report = $this->harness->plugin()->handle($this->stored(PayPalHarness::legacyBody($fields)))->reports[0] ?? null;

        $this->assertInstanceOf(SubscriptionReport::class, $report);
        $this->assertSame([SubscriptionReportType::Other, 45000, 12], [$report->type, $report->amount?->amount, $report->intervalMonths]);
        $this->assertSame('2027-02-01T18:00:00+00:00', $report->at->setTimezone(new \DateTimeZone('UTC'))->format('c'));
    }

    /**
     * What is reported is the same whatever character set the message names.
     */
    public function test_what_is_reported_is_the_same_whatever_character_set_the_message_names(): void
    {
        $reports = [];
        foreach (['windows-1252' => '&memo=Caf%E9', 'UTF-8' => '&memo=Caf%C3%A9', 'ISO-8859-1' => '&memo=%FF%FE'] as $charset => $memo) {
            $body = PayPalHarness::legacyBody(PayPalHarness::subscriptionPayment(['charset' => $charset])).$memo;

            $report = $this->harness->plugin()->handle($this->stored($body))->reports[0] ?? null;

            $this->assertInstanceOf(SubscriptionReport::class, $report, $charset);
            $reports[$charset] = [$report->type, $report->subscriptionKey, $report->paymentReference, $report->providerStatus, $report->amount?->amount, $report->payerAddress];
        }

        $this->assertSame([[SubscriptionReportType::PaymentReceived, 'I-3XV47BD5TPRA', '61E67681CH3238416', 'Completed', 4500, 'member@example.org']], array_values(array_unique($reports, SORT_REGULAR)), 'Only plain values are reported, and none depends on the character set.');
    }

    /**
     * A body of more variables than PHP reads is read whole and faults nothing.
     */
    public function test_a_body_of_more_variables_than_php_reads_is_read_whole_and_faults_nothing(): void
    {
        $pairs = implode('&', array_map(static fn (int $index): string => 'v'.$index.'=1', range(0, 1000)));
        $notice = PayPalHarness::legacyBody(PayPalHarness::subscriptionPayment()).'&'.$pairs;

        $junk = $this->harness->plugin()->verify(PayPalHarness::legacy($pairs, $this->now));
        $read = $this->harness->plugin()->verify(PayPalHarness::legacy($notice, $this->now));

        $this->assertInstanceOf(WebhookVerification::class, $junk);
        $this->assertSame(WebhookVerificationStatus::Refused, $junk->status, 'Counted as any call with no proof is.');
        $this->assertInstanceOf(WebhookVerification::class, $read);
        $this->assertSame([WebhookVerificationStatus::VerifyWithSender, 'I-3XV47BD5TPRA'], [$read->status, $read->recordKey]);
        $this->assertSame([], $this->harness->log->entries());
    }

    /**
     * A body that repeats a variable or names one PHP would rewrite is refused before PayPal is asked.
     */
    public function test_a_body_that_repeats_a_variable_or_names_one_php_would_rewrite_is_refused_before_paypal_is_asked(): void
    {
        $body = PayPalHarness::legacyBody(PayPalHarness::subscriptionPayment(['receiver_id' => 'ZZZZZZZZZZZZZ']));
        $bodies = [
            'a second receiver_id' => $body.'&receiver_id='.PayPalHarness::MERCHANT_ID,
            'a name with a dot' => str_replace('receiver_id=ZZZZZZZZZZZZZ', 'receiver.id='.PayPalHarness::MERCHANT_ID, $body),
            'a name with a space' => str_replace('receiver_id=ZZZZZZZZZZZZZ', 'receiver+id='.PayPalHarness::MERCHANT_ID, $body),
            'a name with a bracket' => str_replace('receiver_id=ZZZZZZZZZZZZZ', 'receiver[id='.PayPalHarness::MERCHANT_ID, $body),
        ];
        foreach ($bodies as $case => $sent) {
            $this->harness->paypal->sends($sent);

            $atTheDoor = $this->harness->plugin()->verify(PayPalHarness::legacy($sent, $this->now));
            $askedBack = $this->harness->plugin()->verifyWithSender($this->stored($sent));

            foreach ([$atTheDoor, $askedBack] as $proof) {
                $this->assertInstanceOf(WebhookVerification::class, $proof, $case);
                $this->assertSame(WebhookVerificationStatus::Refused, $proof->status, $case);
            }
        }
        $this->assertSame([], $this->harness->paypal->requests(), 'Nothing PayPal might read otherwise than here is sent to it.');
    }

    /**
     * A message about no subscription records nothing.
     */
    public function test_a_message_about_no_subscription_records_nothing(): void
    {
        $fields = PayPalHarness::subscriptionPayment(['txn_type' => 'web_accept']);
        unset($fields['subscr_id']);
        $body = PayPalHarness::legacyBody($fields);

        $proof = $this->harness->plugin()->verify(PayPalHarness::legacy($body, $this->now));
        $processed = $this->harness->plugin()->handle($this->stored($body));

        $this->assertInstanceOf(WebhookVerification::class, $proof);
        $this->assertSame('payment:61E67681CH3238416', $proof->recordKey);
        $this->assertInstanceOf(WebhookResult::class, $processed);
        $this->assertSame([], $processed->reports);
    }

    /**
     * A call that is neither type of notification is refused at the door.
     */
    public function test_a_call_that_is_neither_type_of_notification_is_refused_at_the_door(): void
    {
        $proof = $this->harness->plugin()->verify(new IncomingWebhook('hello', 'text/plain', [], $this->now));

        $this->assertInstanceOf(WebhookVerification::class, $proof);
        $this->assertSame(WebhookVerificationStatus::Refused, $proof->status);
    }

    /**
     * The event id a verification names, once it is held to be a verified one.
     *
     * @param  WebhookVerification|Refusal  $proof  The verification.
     */
    private function eventId(WebhookVerification|Refusal $proof): ?string
    {
        $this->assertInstanceOf(WebhookVerification::class, $proof);
        $this->assertSame(WebhookVerificationStatus::Verified, $proof->status);

        return $proof->eventId;
    }

    /**
     * A legacy notification as it is stored: what is kept of its body, which is all of it, its type, and no headers.
     *
     * @param  string  $body  Its body.
     */
    private function stored(string $body): IncomingWebhook
    {
        $arrived = new IncomingWebhook($body, 'application/x-www-form-urlencoded', [], $this->now);

        return new IncomingWebhook($this->harness->plugin()->redact($arrived), $arrived->contentType, [], $this->now, 'incoming-'.bin2hex(random_bytes(4)));
    }
}
