<?php

declare(strict_types=1);

namespace Providers\PayPal\Tests;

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
        $provider = $this->harness->provider();

        $proof = $provider->prove($call);
        $processed = $provider->process($this->stored($call));

        $this->assertInstanceOf(CallProof::class, $proof);
        $this->assertSame([CallProofVerdict::Proven, '2GG279541U471931P', 'WH-58D329510W468432D-8HN650336L201105X'], [$proof->verdict, $proof->recordKey, $proof->senderCallId]);
        $this->assertInstanceOf(ProcessedCall::class, $processed);
        $this->assertCount(1, $processed->reports);
        $report = $processed->reports[0];
        $this->assertInstanceOf(PaymentReport::class, $report);
        $this->assertSame([PaymentReportKind::Charge, '2GG279541U471931P', 'chk:Qm7aXz2Lp9Rt4Vb1Nc8D', PaymentOutcome::Succeeded, 1800], [$report->kind, $report->providerReference, $report->reference, $report->outcome, $report->amount?->amount]);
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
            $proof = $this->harness->provider()->prove($call);

            $this->assertInstanceOf(CallProof::class, $proof);
            $this->assertSame(CallProofVerdict::Refused, $proof->verdict);
        }
    }

    /**
     * A notification sent longer ago than the window is refused.
     */
    public function test_a_notification_sent_longer_ago_than_the_window_is_refused(): void
    {
        $event = PayPalHarness::captureEvent('WH-1AB23456CD789012E-3FG45678HI901234K', 'PAYMENT.CAPTURE.COMPLETED', '2GG279541U471931P', 'COMPLETED', null);

        $late = $this->harness->provider()->prove(PayPalHarness::signed($event, $this->now->modify('-601 seconds'), $this->now));
        $inTime = $this->harness->provider()->prove(PayPalHarness::signed($event, $this->now->modify('-600 seconds'), $this->now));

        $this->assertInstanceOf(CallProof::class, $late);
        $this->assertSame(CallProofVerdict::Refused, $late->verdict);
        $this->assertInstanceOf(CallProof::class, $inTime);
        $this->assertSame(CallProofVerdict::Proven, $inTime->verdict);
    }

    /**
     * The certificate is fetched from the environment's host once and kept.
     */
    public function test_the_certificate_is_fetched_from_the_environment_s_host_once_and_kept(): void
    {
        $event = PayPalHarness::captureEvent('WH-1AB23456CD789012E-3FG45678HI901234L', 'PAYMENT.CAPTURE.PENDING', '2GG279541U471931P', 'PENDING', null);

        $this->harness->provider()->prove(PayPalHarness::signed($event, $this->now, $this->now));
        $this->harness->provider()->prove(PayPalHarness::signed($event, $this->now->modify('+5 seconds'), $this->now->modify('+5 seconds')));

        $fetched = $this->harness->paypal->requestsTo('GET', 'https://api.sandbox.paypal.com/v1/notifications/certs/');
        $this->assertCount(1, $fetched);
        $this->assertSame(PayPalHarness::CERTIFICATE_ADDRESS, $fetched[0]->url());
    }

    /**
     * A certificate on another host of PayPal's cannot be proven now and any other host is refused.
     */
    public function test_a_certificate_on_another_host_of_paypal_s_cannot_be_proven_now_and_any_other_host_is_refused(): void
    {
        $event = PayPalHarness::captureEvent('WH-1AB23456CD789012E-3FG45678HI901234M', 'PAYMENT.CAPTURE.COMPLETED', '2GG279541U471931P', 'COMPLETED', null);
        $paypals = PayPalHarness::signed($event, $this->now, $this->now, ['paypal-cert-url' => 'https://api-m.sandbox.paypal.com/v1/notifications/certs/CERT-360caa42-fca2a594-a5cafa77']);
        $stranger = PayPalHarness::signed($event, $this->now, $this->now, ['paypal-cert-url' => 'https://certs.example.org/v1/notifications/certs/CERT-360caa42-fca2a594-a5cafa77']);

        $notNow = $this->harness->provider()->prove($paypals);
        $refused = $this->harness->provider()->prove($stranger);

        $this->assertInstanceOf(Refusal::class, $notNow);
        $this->assertSame(RefusalCode::Unavailable, $notNow->code);
        $this->assertTrue($this->harness->log->has('error', 'A PayPal notification names its certificate on a host the provider does not fetch from'));
        $this->assertInstanceOf(CallProof::class, $refused);
        $this->assertSame(CallProofVerdict::Refused, $refused->verdict);
        $this->assertSame([], $this->harness->paypal->requests(), 'Neither address was fetched.');
    }

    /**
     * No notification is proven until the webhook's id is set.
     */
    public function test_no_notification_is_proven_until_the_webhook_s_id_is_set(): void
    {
        $event = PayPalHarness::captureEvent('WH-1AB23456CD789012E-3FG45678HI901234N', 'PAYMENT.CAPTURE.COMPLETED', '2GG279541U471931P', 'COMPLETED', null);

        $proof = $this->harness->provider(['webhookId' => null])->prove(PayPalHarness::signed($event, $this->now, $this->now));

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
        $provider = $this->harness->provider();

        $proof = $provider->prove($call);
        $report = $provider->process($this->stored($call))->reports[0] ?? null;

        $this->assertInstanceOf(CallProof::class, $proof);
        $this->assertSame('2GG279541U471931P', $proof->recordKey, 'A refund is ordered with the other calls about its charge.');
        $this->assertInstanceOf(PaymentReport::class, $report);
        $this->assertSame([PaymentReportKind::Refund, '1JU08902781691411', 'ref:Ab12Cd34Ef56Gh78', '2GG279541U471931P', PaymentOutcome::Succeeded, 1000], [$report->kind, $report->providerReference, $report->reference, $report->chargeProviderReference, $report->outcome, $report->amount?->amount]);
    }

    /**
     * A denied capture and a dispute are each reported as themselves.
     */
    public function test_a_denied_capture_and_a_dispute_are_each_reported_as_themselves(): void
    {
        $denied = PayPalHarness::signed(PayPalHarness::captureEvent('WH-1AB23456CD789012E-3FG45678HI901234Q', 'PAYMENT.CAPTURE.DENIED', '2GG279541U471931P', 'DECLINED', null), $this->now, $this->now);
        $provider = $this->harness->provider();

        $charge = $provider->process($this->stored($denied))->reports[0] ?? null;
        $disputed = $provider->process($this->stored($this->dispute('WH-1AB23456CD789012E-3FG45678HI901234R', 'CUSTOMER.DISPUTE.CREATED', 'OPEN')))->reports[0] ?? null;

        $this->assertInstanceOf(PaymentReport::class, $charge);
        $this->assertSame([PaymentReportKind::Charge, PaymentOutcome::Failed, PaymentFailureReason::PayerMustAct], [$charge->kind, $charge->outcome, $charge->failureReason]);
        $this->assertInstanceOf(PaymentReport::class, $disputed);
        $this->assertSame([PaymentReportKind::Dispute, 'PP-D-27803', '2GG279541U471931P', 1800, PaymentDisputeStatus::Opened], [$disputed->kind, $disputed->providerReference, $disputed->chargeProviderReference, $disputed->amount?->amount, $disputed->disputeStatus]);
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
        $provider = $this->harness->provider();
        foreach ($cases as $case => [$type, $status, $outcome, $standing]) {
            $report = $provider->process($this->stored($this->dispute('WH-DISPUTE-'.md5($case), $type, $status, $outcome)))->reports[0] ?? null;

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
            $processed = $this->harness->provider()->process($this->stored($this->dispute('WH-DISPUTE-'.md5($case), 'CUSTOMER.DISPUTE.RESOLVED', 'RESOLVED', $outcome)));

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

        $processed = $this->harness->provider()->process($this->stored($call));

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
     * A call as it is stored: its body and its type, and no headers.
     *
     * @param  IncomingCall  $call  The call as it arrived.
     */
    private function stored(IncomingCall $call): IncomingCall
    {
        return new IncomingCall($call->body, $call->contentType, [], $call->receivedAt, 'incoming-'.bin2hex(random_bytes(4)));
    }
}
