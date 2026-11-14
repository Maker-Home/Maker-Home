<?php

declare(strict_types=1);

namespace Plugins\PayPal\Tests;

use App\Contracts\Capabilities\CallProof;
use App\Contracts\Capabilities\IncomingCall;
use App\Contracts\Capabilities\PaymentReport;
use App\Contracts\Capabilities\ProcessedCall;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\CallProofVerdict;
use App\Enums\Integrations\PaymentDisputeStatus;
use App\Enums\Integrations\PaymentFailureReason;
use App\Enums\Integrations\PaymentOutcome;
use App\Enums\Integrations\PaymentReportKind;
use App\Support\Refusal;
use PHPUnit\Framework\TestCase;
use Plugins\PayPal\KeptNotice;

/**
 * PayPal's signed notifications (docs/design.md SEC-26, INT-9, INT-16, R102, R205): each is proven at the
 * door by PayPal's signature for the webhook in the settings, with the certificate fetched only from the
 * environment's own host and kept, named by PayPal's own id for it, and translated into a report of a
 * charge, a refund, a dispute with where it stands, or a removed account, which processing answers for
 * the core to take.
 */
final class PayPalSignedNoticeTest extends TestCase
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
     * A capture notification signed for the webhook is proven and handed over as a charge.
     */
    public function test_a_capture_notification_signed_for_the_webhook_is_proven_and_handed_over_as_a_charge(): void
    {
        $call = PayPalHarness::signed(PayPalHarness::captureEvent('WH-58D329510W468432D-8HN650336L201105X', 'PAYMENT.CAPTURE.COMPLETED', '2GG279541U471931P', 'COMPLETED', 'chk,Qm7aXz2Lp9Rt4Vb1Nc8D'), $this->now->modify('-3 seconds'), $this->now);
        $plugin = $this->harness->plugin();

        $proof = $plugin->prove($call);
        $processed = $plugin->process($this->stored($call));

        $this->assertInstanceOf(CallProof::class, $proof);
        $this->assertSame([CallProofVerdict::Proven, '2GG279541U471931P', 'WH-58D329510W468432D-8HN650336L201105X'], [$proof->verdict, $proof->recordKey, $proof->senderCallId]);
        $this->assertInstanceOf(ProcessedCall::class, $processed);
        $this->assertCount(1, $processed->reports);
        $report = $processed->reports[0];
        $this->assertInstanceOf(PaymentReport::class, $report);
        $this->assertSame([PaymentReportKind::Charge, '2GG279541U471931P', 'chk:Qm7aXz2Lp9Rt4Vb1Nc8D', PaymentOutcome::Succeeded, 1800], [$report->kind, $report->companyReference, $report->reference, $report->outcome, $report->amount?->amount]);
        $this->assertSame('2027-01-15T08:00:01+00:00', $report->at->format('c'));
    }

    /**
     * A notification signed for another webhook or changed on the way is refused.
     */
    public function test_a_notification_signed_for_another_webhook_or_changed_on_the_way_is_refused(): void
    {
        $event = PayPalHarness::captureEvent('WH-1AB23456CD789012E-3FG45678HI901234J', 'PAYMENT.CAPTURE.COMPLETED', '2GG279541U471931P', 'COMPLETED', null);
        $other = PayPalHarness::signed($event, $this->now, $this->now, [], 'WEBHOOKOFANOTHERAPP0001');
        $genuine = PayPalHarness::signed($event, $this->now, $this->now);
        $changed = new IncomingCall(str_replace('18.00', '1.00', $genuine->body), $genuine->contentType, $genuine->headers, $genuine->receivedAt);

        foreach ([$other, $changed] as $call) {
            $proof = $this->harness->plugin()->prove($call);

            $this->assertInstanceOf(CallProof::class, $proof);
            $this->assertSame(CallProofVerdict::Refused, $proof->verdict);
        }
    }

    /**
     * A notification sent longer ago than the three days paypal retries over is refused.
     */
    public function test_a_notification_sent_longer_ago_than_the_three_days_paypal_retries_over_is_refused(): void
    {
        $event = PayPalHarness::captureEvent('WH-1AB23456CD789012E-3FG45678HI901234K', 'PAYMENT.CAPTURE.COMPLETED', '2GG279541U471931P', 'COMPLETED', null);

        $late = $this->harness->plugin()->prove(PayPalHarness::signed($event, $this->now->modify('-3 days -1 second'), $this->now));
        $retried = $this->harness->plugin()->prove(PayPalHarness::signed($event, $this->now->modify('-3 days'), $this->now));
        $ahead = $this->harness->plugin()->prove(PayPalHarness::signed($event, $this->now->modify('+3 days +1 second'), $this->now));

        $this->assertInstanceOf(CallProof::class, $late);
        $this->assertSame(CallProofVerdict::Refused, $late->verdict);
        $this->assertInstanceOf(CallProof::class, $retried);
        $this->assertSame([CallProofVerdict::Proven, 'WH-1AB23456CD789012E-3FG45678HI901234K'], [$retried->verdict, $retried->senderCallId], 'A retry that keeps its first time is still taken, and its event\'s id stops a second arrival.');
        $this->assertInstanceOf(CallProof::class, $ahead);
        $this->assertSame(CallProofVerdict::Refused, $ahead->verdict);
    }

    /**
     * The certificate is fetched from the environment's host once and kept.
     */
    public function test_the_certificate_is_fetched_from_the_environment_s_host_once_and_kept(): void
    {
        $event = PayPalHarness::captureEvent('WH-1AB23456CD789012E-3FG45678HI901234L', 'PAYMENT.CAPTURE.PENDING', '2GG279541U471931P', 'PENDING', null);

        $this->harness->plugin()->prove(PayPalHarness::signed($event, $this->now, $this->now));
        $this->harness->plugin()->prove(PayPalHarness::signed($event, $this->now->modify('+5 seconds'), $this->now->modify('+5 seconds')));

        $fetched = $this->harness->paypal->requestsTo('GET', 'https://api.sandbox.paypal.com/v1/notifications/certs/');
        $this->assertCount(1, $fetched);
        $this->assertSame(PayPalHarness::CERTIFICATE_ADDRESS, $fetched[0]->url());
    }

    /**
     * A certificate on the other environment's host cannot be proven now and any other host is refused.
     */
    public function test_a_certificate_on_the_other_environment_s_host_cannot_be_proven_now_and_any_other_host_is_refused(): void
    {
        $event = PayPalHarness::captureEvent('WH-1AB23456CD789012E-3FG45678HI901234M', 'PAYMENT.CAPTURE.COMPLETED', '2GG279541U471931P', 'COMPLETED', null);
        $live = PayPalHarness::signed($event, $this->now, $this->now, ['paypal-cert-url' => 'https://api.paypal.com/v1/notifications/certs/CERT-360caa42-fca2a594-a5cafa77']);
        $others = [
            'another host of PayPal\'s' => PayPalHarness::signed($event, $this->now, $this->now, ['paypal-cert-url' => 'https://api-m.sandbox.paypal.com/v1/notifications/certs/CERT-360caa42-fca2a594-a5cafa77']),
            'a host that only ends as PayPal\'s' => PayPalHarness::signed($event, $this->now, $this->now, ['paypal-cert-url' => 'https://anyone.paypal.com/v1/notifications/certs/CERT-360caa42-fca2a594-a5cafa77']),
            'a stranger\'s host' => PayPalHarness::signed($event, $this->now, $this->now, ['paypal-cert-url' => 'https://certs.example.org/v1/notifications/certs/CERT-360caa42-fca2a594-a5cafa77']),
        ];
        $plugin = $this->harness->plugin();

        $notNow = $plugin->prove($live);
        $notNowAgain = $plugin->prove($live);
        foreach ($others as $case => $call) {
            $refused = $plugin->prove($call);

            $this->assertInstanceOf(CallProof::class, $refused, $case);
            $this->assertSame(CallProofVerdict::Refused, $refused->verdict, "{$case}: counted as any forged call is.");
        }

        foreach ([$notNow, $notNowAgain] as $answer) {
            $this->assertInstanceOf(Refusal::class, $answer, 'The environment in the settings may be out of date, so PayPal is to send it again (R102).');
            $this->assertSame(RefusalCode::Unavailable, $answer->code);
        }
        $errors = array_values(array_filter($this->harness->log->entries(), static fn (array $entry): bool => $entry['level'] === 'error'));
        $this->assertCount(1, $errors, 'One error says so, at most once in a while, and no other host raises one.');
        $this->assertSame('A PayPal notification names its certificate on the host of PayPal\'s other environment', $errors[0]['message']);
        $this->assertSame([], $this->harness->paypal->requests(), 'No address was fetched.');
    }

    /**
     * Calls naming certificates nobody has make one fetch.
     */
    public function test_calls_naming_certificates_nobody_has_make_one_fetch(): void
    {
        $plugin = $this->harness->plugin();
        $answers = [];
        foreach (['CERT-00000000-forged01', 'CERT-00000000-forged02', 'CERT-00000000-forged01'] as $index => $certificate) {
            $event = PayPalHarness::captureEvent('WH-FORGED-'.$index.'-3FG45678HI901234', 'PAYMENT.CAPTURE.COMPLETED', '2GG279541U471931P', 'COMPLETED', null);
            $answers[] = $plugin->prove(PayPalHarness::signed($event, $this->now, $this->now, ['paypal-cert-url' => 'https://api.sandbox.paypal.com/v1/notifications/certs/'.$certificate]));
        }

        foreach ($answers as $answer) {
            $this->assertInstanceOf(Refusal::class, $answer);
            $this->assertSame(RefusalCode::Unavailable, $answer->code);
        }
        $this->assertCount(1, $this->harness->paypal->requestsTo('GET', 'https://api.sandbox.paypal.com/v1/notifications/certs/'), 'A claim for the plugin bounds the calls out, and an id that gave nothing is remembered.');
        $this->harness->clock->advance(61);
        $plugin->prove(PayPalHarness::signed(PayPalHarness::captureEvent('WH-GENUINE-3FG45678HI901234', 'PAYMENT.CAPTURE.COMPLETED', '2GG279541U471931P', 'COMPLETED', null), $this->harness->clock->now(), $this->harness->clock->now()));
        $this->assertCount(2, $this->harness->paypal->requestsTo('GET', 'https://api.sandbox.paypal.com/v1/notifications/certs/'), 'Once the claim runs out a certificate is fetched again.');
    }

    /**
     * No notification is proven until the webhook's id is set.
     */
    public function test_no_notification_is_proven_until_the_webhook_s_id_is_set(): void
    {
        $event = PayPalHarness::captureEvent('WH-1AB23456CD789012E-3FG45678HI901234N', 'PAYMENT.CAPTURE.COMPLETED', '2GG279541U471931P', 'COMPLETED', null);

        $proof = $this->harness->plugin(['webhookId' => null])->prove(PayPalHarness::signed($event, $this->now, $this->now));

        $this->assertInstanceOf(Refusal::class, $proof);
        $this->assertSame(RefusalCode::Unavailable, $proof->code);
    }

    /**
     * A refund notification reports the refund and is about its capture.
     */
    public function test_a_refund_notification_reports_the_refund_and_is_about_its_capture(): void
    {
        $event = [
            'id' => 'WH-1AB23456CD789012E-3FG45678HI901234P',
            'create_time' => '2027-01-15T09:00:05.000Z',
            'resource_type' => 'refund',
            'event_type' => 'PAYMENT.CAPTURE.REFUNDED',
            'resource' => [
                'id' => '1JU08902781691411',
                'amount' => ['currency_code' => 'USD', 'value' => '10.00'],
                'status' => 'COMPLETED',
                'custom_id' => 'ref,Ab12Cd34Ef56Gh78',
                'create_time' => '2027-01-15T09:00:00Z',
                'update_time' => '2027-01-15T09:00:01Z',
                'links' => [
                    ['href' => 'https://api.sandbox.paypal.com/v2/payments/refunds/1JU08902781691411', 'rel' => 'self', 'method' => 'GET'],
                    ['href' => 'https://api.sandbox.paypal.com/v2/payments/captures/2GG279541U471931P', 'rel' => 'up', 'method' => 'GET'],
                ],
            ],
        ];
        $call = PayPalHarness::signed($event, $this->now, $this->now);
        $plugin = $this->harness->plugin();

        $proof = $plugin->prove($call);
        $report = $plugin->process($this->stored($call))->reports[0] ?? null;

        $this->assertInstanceOf(CallProof::class, $proof);
        $this->assertSame('2GG279541U471931P', $proof->recordKey, 'A refund is ordered with the other calls about its charge.');
        $this->assertInstanceOf(PaymentReport::class, $report);
        $this->assertSame([PaymentReportKind::Refund, '1JU08902781691411', 'ref:Ab12Cd34Ef56Gh78', '2GG279541U471931P', PaymentOutcome::Succeeded, 1000], [$report->kind, $report->companyReference, $report->reference, $report->chargeCompanyReference, $report->outcome, $report->amount?->amount]);
    }

    /**
     * A denied capture and a dispute are each reported as themselves.
     */
    public function test_a_denied_capture_and_a_dispute_are_each_reported_as_themselves(): void
    {
        $denied = PayPalHarness::signed(PayPalHarness::captureEvent('WH-1AB23456CD789012E-3FG45678HI901234Q', 'PAYMENT.CAPTURE.DENIED', '2GG279541U471931P', 'DECLINED', null), $this->now, $this->now);
        $plugin = $this->harness->plugin();

        $charge = $plugin->process($this->stored($denied))->reports[0] ?? null;
        $disputed = $plugin->process($this->stored($this->dispute('WH-1AB23456CD789012E-3FG45678HI901234R', 'CUSTOMER.DISPUTE.CREATED', 'OPEN')))->reports[0] ?? null;

        $this->assertInstanceOf(PaymentReport::class, $charge);
        $this->assertSame([PaymentReportKind::Charge, PaymentOutcome::Failed, PaymentFailureReason::PayerMustAct], [$charge->kind, $charge->outcome, $charge->failureReason]);
        $this->assertInstanceOf(PaymentReport::class, $disputed);
        $this->assertSame([PaymentReportKind::Dispute, 'PP-D-27803', '2GG279541U471931P', 1800, PaymentDisputeStatus::Opened], [$disputed->kind, $disputed->companyReference, $disputed->chargeCompanyReference, $disputed->amount?->amount, $disputed->disputeStatus]);
    }

    /**
     * A dispute says where it stands, opened until PayPal resolves it and then won or lost.
     */
    public function test_a_dispute_says_where_it_stands_opened_until_paypal_resolves_it_and_then_won_or_lost(): void
    {
        $cases = [
            'waiting on the account' => ['CUSTOMER.DISPUTE.UPDATED', 'WAITING_FOR_SELLER_RESPONSE', null, PaymentDisputeStatus::Opened],
            'under review' => ['CUSTOMER.DISPUTE.UPDATED', 'UNDER_REVIEW', null, PaymentDisputeStatus::Opened],
            'found for the payer' => ['CUSTOMER.DISPUTE.RESOLVED', 'RESOLVED', 'RESOLVED_BUYER_FAVOUR', PaymentDisputeStatus::Lost],
            'accepted' => ['CUSTOMER.DISPUTE.RESOLVED', 'RESOLVED', 'ACCEPTED', PaymentDisputeStatus::Lost],
            'found for the account' => ['CUSTOMER.DISPUTE.RESOLVED', 'RESOLVED', 'RESOLVED_SELLER_FAVOUR', PaymentDisputeStatus::Won],
            'withdrawn by the payer' => ['CUSTOMER.DISPUTE.RESOLVED', 'RESOLVED', 'CANCELED_BY_BUYER', PaymentDisputeStatus::Won],
            'resolved on an update' => ['CUSTOMER.DISPUTE.UPDATED', 'RESOLVED', 'RESOLVED_BUYER_FAVOUR', PaymentDisputeStatus::Lost],
        ];
        $plugin = $this->harness->plugin();
        foreach ($cases as $case => [$type, $status, $outcome, $standing]) {
            $report = $plugin->process($this->stored($this->dispute('WH-DISPUTE-'.md5($case), $type, $status, $outcome)))->reports[0] ?? null;

            $this->assertInstanceOf(PaymentReport::class, $report, $case);
            $this->assertSame($standing, $report->disputeStatus, $case);
        }
    }

    /**
     * A resolved dispute whose outcome PayPal does not document reports nothing and says so.
     */
    public function test_a_resolved_dispute_whose_outcome_paypal_does_not_document_reports_nothing_and_says_so(): void
    {
        foreach (['an outcome not documented' => 'SPLIT_THE_DIFFERENCE', 'no outcome' => null] as $case => $outcome) {
            $processed = $this->harness->plugin()->process($this->stored($this->dispute('WH-DISPUTE-'.md5($case), 'CUSTOMER.DISPUTE.RESOLVED', 'RESOLVED', $outcome)));

            $this->assertInstanceOf(ProcessedCall::class, $processed, $case);
            $this->assertSame([], $processed->reports, $case);
            $this->assertStringContainsString('not of its documented shape', $processed->summary, $case);
        }
    }

    /**
     * An event that reports nothing is processed and hands nothing over.
     */
    public function test_an_event_that_reports_nothing_is_processed_and_hands_nothing_over(): void
    {
        $call = PayPalHarness::signed([
            'id' => 'WH-1AB23456CD789012E-3FG45678HI901234S',
            'create_time' => '2027-01-15T08:00:05.000Z',
            'event_type' => 'CHECKOUT.ORDER.APPROVED',
            'resource' => ['id' => '5O190127TN364715T', 'status' => 'APPROVED', 'create_time' => '2027-01-15T07:59:00Z'],
        ], $this->now, $this->now);

        $processed = $this->harness->plugin()->process($this->stored($call));

        $this->assertInstanceOf(ProcessedCall::class, $processed);
        $this->assertSame([], $processed->reports);
    }

    /**
     * A dispute's notification, signed, as PayPal's webhooks write it.
     *
     * @param  string  $eventId  The event's id.
     * @param  string  $type  Its type.
     * @param  string  $status  The dispute's status.
     * @param  ?string  $outcome  Its outcome code, once resolved.
     */
    private function dispute(string $eventId, string $type, string $status, ?string $outcome = null): IncomingCall
    {
        return PayPalHarness::signed([
            'id' => $eventId,
            'create_time' => '2027-01-16T10:00:05.000Z',
            'event_type' => $type,
            'resource' => array_filter([
                'dispute_id' => 'PP-D-27803',
                'create_time' => '2027-01-16T10:00:00.000Z',
                'update_time' => '2027-01-16T10:00:00.000Z',
                'disputed_transactions' => [['seller_transaction_id' => '2GG279541U471931P']],
                'reason' => 'MERCHANDISE_OR_SERVICE_NOT_RECEIVED',
                'status' => $status,
                'dispute_amount' => ['currency_code' => 'USD', 'value' => '18.00'],
                'dispute_outcome' => $outcome === null ? null : ['outcome_code' => $outcome],
            ], static fn (mixed $value): bool => $value !== null),
        ], $this->now, $this->now);
    }

    /**
     * A call as it is stored: what is kept of its body, its type, and no headers.
     *
     * @param  IncomingCall  $call  The call as it arrived.
     */
    private function stored(IncomingCall $call): IncomingCall
    {
        return new IncomingCall(KeptNotice::of($call), $call->contentType, [], $call->receivedAt, 'incoming-'.bin2hex(random_bytes(4)));
    }
}
