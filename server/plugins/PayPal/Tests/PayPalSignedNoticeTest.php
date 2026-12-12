<?php

declare(strict_types=1);

namespace Plugins\PayPal\Tests;

use App\Contracts\Capabilities\IncomingWebhook;
use App\Contracts\Capabilities\PaymentReport;
use App\Contracts\Capabilities\WebhookResult;
use App\Contracts\Capabilities\WebhookVerification;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\PaymentDisputeState;
use App\Enums\Integrations\PaymentFailureReason;
use App\Enums\Integrations\PaymentOutcome;
use App\Enums\Integrations\PaymentReportType;
use App\Enums\Integrations\WebhookVerificationStatus;
use App\Support\Refusal;
use PHPUnit\Framework\TestCase;
use Plugins\PayPal\PayPalTranslation;
use Plugins\PayPal\SignedNoticeProof;

/**
 * PayPal's signed notifications (docs/design.md SEC-26, INT-9, INT-16, R102, R205): each is proven at the
 * door by PayPal's signature for the webhook in the settings, with the certificate fetched only from the
 * environment's own host and kept, named by PayPal's own id for it, and translated, as PayPal shows the
 * thing it names when it is read back, into a report of a charge, a refund, a dispute with where it
 * stands, or a removed account, which processing answers for the core to take.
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
        $event = PayPalHarness::captureEvent('WH-58D329510W468432D-8HN650336L201105X', 'PAYMENT.CAPTURE.COMPLETED', '2GG279541U471931P', 'COMPLETED', 'chk,Qm7aXz2Lp9Rt4Vb1Nc8D');
        $this->harness->paypal->shows('capture', $event['resource']);
        $call = PayPalHarness::signed($event, $this->now->modify('-3 seconds'), $this->now);
        $plugin = $this->harness->plugin();

        $proof = $plugin->verify($call);
        $processed = $plugin->handle($this->stored($call));

        $this->assertInstanceOf(WebhookVerification::class, $proof);
        $this->assertSame([WebhookVerificationStatus::Verified, '2GG279541U471931P', 'WH-58D329510W468432D-8HN650336L201105X'], [$proof->status, $proof->recordKey, $proof->eventId]);
        $this->assertInstanceOf(WebhookResult::class, $processed);
        $this->assertCount(1, $processed->reports);
        $report = $processed->reports[0];
        $this->assertInstanceOf(PaymentReport::class, $report);
        $this->assertSame([PaymentReportType::Charge, '2GG279541U471931P', 'chk:Qm7aXz2Lp9Rt4Vb1Nc8D', PaymentOutcome::Succeeded, 1800], [$report->type, $report->providerReference, $report->referenceId, $report->outcome, $report->amount?->amount]);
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
        $changed = new IncomingWebhook(str_replace('18.00', '1.00', $genuine->body), $genuine->contentType, $genuine->headers, $genuine->receivedAt);

        foreach ([$other, $changed] as $call) {
            $proof = $this->harness->plugin()->verify($call);

            $this->assertInstanceOf(WebhookVerification::class, $proof);
            $this->assertSame(WebhookVerificationStatus::Refused, $proof->status);
        }
    }

    /**
     * A notification sent longer ago than the three days paypal retries over is refused.
     */
    public function test_a_notification_sent_longer_ago_than_the_three_days_paypal_retries_over_is_refused(): void
    {
        $event = PayPalHarness::captureEvent('WH-1AB23456CD789012E-3FG45678HI901234K', 'PAYMENT.CAPTURE.COMPLETED', '2GG279541U471931P', 'COMPLETED', null);

        $late = $this->harness->plugin()->verify(PayPalHarness::signed($event, $this->now->modify('-3 days -1 second'), $this->now));
        $retried = $this->harness->plugin()->verify(PayPalHarness::signed($event, $this->now->modify('-3 days'), $this->now));
        $ahead = $this->harness->plugin()->verify(PayPalHarness::signed($event, $this->now->modify('+3 days +1 second'), $this->now));

        $this->assertInstanceOf(WebhookVerification::class, $late);
        $this->assertSame(WebhookVerificationStatus::Refused, $late->status);
        $this->assertInstanceOf(WebhookVerification::class, $retried);
        $this->assertSame([WebhookVerificationStatus::Verified, 'WH-1AB23456CD789012E-3FG45678HI901234K'], [$retried->status, $retried->eventId], 'A retry that keeps its first time is still taken, and its event\'s id stops a second arrival.');
        $this->assertInstanceOf(WebhookVerification::class, $ahead);
        $this->assertSame(WebhookVerificationStatus::Refused, $ahead->status);
    }

    /**
     * The certificate is fetched from the environment's host once and kept.
     */
    public function test_the_certificate_is_fetched_from_the_environment_s_host_once_and_kept(): void
    {
        $event = PayPalHarness::captureEvent('WH-1AB23456CD789012E-3FG45678HI901234L', 'PAYMENT.CAPTURE.PENDING', '2GG279541U471931P', 'PENDING', null);

        $first = $this->harness->plugin()->verify(PayPalHarness::signed($event, $this->now, $this->now));
        $this->harness->clock->advance(SignedNoticeProof::FETCH_EVERY_SECONDS + 1);
        $later = $this->harness->clock->now();
        $second = $this->harness->plugin()->verify(PayPalHarness::signed($event, $later, $later));

        foreach ([$first, $second] as $proof) {
            $this->assertInstanceOf(WebhookVerification::class, $proof, 'Past the fetch claim, a certificate not kept would be fetched again.');
            $this->assertSame(WebhookVerificationStatus::Verified, $proof->status);
        }
        $fetched = $this->harness->paypal->requestsTo('GET', 'https://api.sandbox.paypal.com/v1/notifications/certs/');
        $this->assertCount(1, $fetched);
        $this->assertSame(PayPalHarness::CERTIFICATE_ADDRESS, $fetched[0]->url());
    }

    /**
     * A certificate is kept for as long as it goes on verifying calls.
     */
    public function test_a_certificate_is_kept_for_as_long_as_it_goes_on_verifying_calls(): void
    {
        $plugin = $this->harness->plugin();
        for ($day = 0; $day < 3; $day++) {
            $at = $this->harness->clock->now();
            $event = PayPalHarness::captureEvent('WH-1AB23456CD789012E-3FG45678HI90123'.$day, 'PAYMENT.CAPTURE.COMPLETED', '2GG279541U471931P', 'COMPLETED', null);

            $proof = $plugin->verify(PayPalHarness::signed($event, $at, $at));

            $this->assertInstanceOf(WebhookVerification::class, $proof);
            $this->assertSame(WebhookVerificationStatus::Verified, $proof->status);
            $this->harness->clock->advance(SignedNoticeProof::KEPT_SECONDS - 3600);
        }

        $this->assertCount(1, $this->harness->paypal->requestsTo('GET', 'https://api.sandbox.paypal.com/v1/notifications/certs/'), 'Each call it verifies keeps it another day.');
    }

    /**
     * Forged calls naming new certificates never hold the fetch of one that verified before.
     */
    public function test_forged_calls_naming_new_certificates_never_hold_the_fetch_of_one_that_verified_before(): void
    {
        $plugin = $this->harness->plugin();
        $event = PayPalHarness::captureEvent('WH-1AB23456CD789012E-3FG45678HI901234V', 'PAYMENT.CAPTURE.COMPLETED', '2GG279541U471931P', 'COMPLETED', null);
        $before = $plugin->verify(PayPalHarness::signed($event, $this->now, $this->now));
        $this->assertInstanceOf(WebhookVerification::class, $before);
        $this->assertSame(WebhookVerificationStatus::Verified, $before->status);
        $this->harness->clock->advance(SignedNoticeProof::KEPT_SECONDS + 3600);
        $at = $this->harness->clock->now();

        $forged = $plugin->verify(PayPalHarness::signed($event, $at, $at, ['paypal-cert-url' => 'https://api.sandbox.paypal.com/v1/notifications/certs/CERT-00000000-forged09']));
        $genuine = $plugin->verify(PayPalHarness::signed($event, $at, $at));

        $this->assertInstanceOf(Refusal::class, $forged, 'The forged call took the claim for ids never seen.');
        $this->assertSame(RefusalCode::Unavailable, $forged->code);
        $this->assertInstanceOf(WebhookVerification::class, $genuine, 'An id that verified before is fetched under a claim of its own.');
        $this->assertSame(WebhookVerificationStatus::Verified, $genuine->status);
        $this->assertCount(3, $this->harness->paypal->requestsTo('GET', 'https://api.sandbox.paypal.com/v1/notifications/certs/'));
    }

    /**
     * A notification whose signature verified and whose body does not read is proven and processed to nothing.
     */
    public function test_a_notification_whose_signature_verified_and_whose_body_does_not_read_is_proven_and_processed_to_nothing(): void
    {
        $call = PayPalHarness::signed(['id' => 'NOT-OF-THE-WH-FORM', 'event_type' => 'PAYMENT.CAPTURE.COMPLETED', 'resource' => 'not an object'], $this->now, $this->now);
        $plugin = $this->harness->plugin();

        $proof = $plugin->verify($call);
        $processed = $plugin->handle($this->stored($call));

        $this->assertInstanceOf(WebhookVerification::class, $proof);
        $transmission = $call->header('paypal-transmission-id');
        $this->assertSame([WebhookVerificationStatus::Verified, $transmission, $transmission], [$proof->status, $proof->recordKey, $proof->eventId], 'PayPal signed it, so it is never counted against PayPal\'s address as forged.');
        $this->assertInstanceOf(WebhookResult::class, $processed);
        $this->assertSame([], $processed->reports);
        $this->assertStringContainsString('nothing was done', $processed->summary);
    }

    /**
     * A signed call sent as a form is kept and processed as a signed notification.
     */
    public function test_a_signed_call_sent_as_a_form_is_kept_and_processed_as_a_signed_notification(): void
    {
        $event = PayPalHarness::captureEvent('WH-1AB23456CD789012E-3FG45678HI901234F', 'PAYMENT.CAPTURE.COMPLETED', '2GG279541U471931P', 'COMPLETED', null);
        $this->harness->paypal->shows('capture', $event['resource']);
        $signed = PayPalHarness::signed(PayPalHarness::withCardAsSent($event), $this->now, $this->now);
        $call = new IncomingWebhook($signed->body, 'application/x-www-form-urlencoded', $signed->headers, $this->now);
        $plugin = $this->harness->plugin();

        $proof = $plugin->verify($call);
        $kept = $plugin->redact($call);
        $processed = $plugin->handle($this->stored($call));

        $this->assertInstanceOf(WebhookVerification::class, $proof);
        $this->assertSame(WebhookVerificationStatus::Verified, $proof->status);
        foreach (PayPalHarness::neverKept() as $detail) {
            $this->assertStringNotContainsString($detail, $kept, 'A call carrying PayPal\'s signature is kept as a signed one, whatever its type.');
        }
        $this->assertInstanceOf(WebhookResult::class, $processed);
        $this->assertCount(1, $processed->reports, 'Processing takes it for the type proving and keeping took it for.');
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

        $notNow = $plugin->verify($live);
        $notNowAgain = $plugin->verify($live);
        foreach ($others as $case => $call) {
            $refused = $plugin->verify($call);

            $this->assertInstanceOf(WebhookVerification::class, $refused, $case);
            $this->assertSame(WebhookVerificationStatus::Refused, $refused->status, "{$case}: counted as any forged call is.");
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
            $answers[] = $plugin->verify(PayPalHarness::signed($event, $this->now, $this->now, ['paypal-cert-url' => 'https://api.sandbox.paypal.com/v1/notifications/certs/'.$certificate]));
        }

        foreach ($answers as $answer) {
            $this->assertInstanceOf(Refusal::class, $answer);
            $this->assertSame(RefusalCode::Unavailable, $answer->code);
        }
        $this->assertCount(1, $this->harness->paypal->requestsTo('GET', 'https://api.sandbox.paypal.com/v1/notifications/certs/'), 'A claim for the plugin bounds the calls out, and an id that gave nothing is remembered.');
        $this->harness->clock->advance(61);
        $plugin->verify(PayPalHarness::signed(PayPalHarness::captureEvent('WH-GENUINE-3FG45678HI901234', 'PAYMENT.CAPTURE.COMPLETED', '2GG279541U471931P', 'COMPLETED', null), $this->harness->clock->now(), $this->harness->clock->now()));
        $this->assertCount(2, $this->harness->paypal->requestsTo('GET', 'https://api.sandbox.paypal.com/v1/notifications/certs/'), 'Once the claim runs out a certificate is fetched again.');
    }

    /**
     * No notification is proven until the webhook's id is set.
     */
    public function test_no_notification_is_proven_until_the_webhook_s_id_is_set(): void
    {
        $event = PayPalHarness::captureEvent('WH-1AB23456CD789012E-3FG45678HI901234N', 'PAYMENT.CAPTURE.COMPLETED', '2GG279541U471931P', 'COMPLETED', null);

        $proof = $this->harness->plugin(['webhookId' => null])->verify(PayPalHarness::signed($event, $this->now, $this->now));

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
        $this->harness->paypal->shows('refund', $event['resource']);
        $call = PayPalHarness::signed($event, $this->now, $this->now);
        $plugin = $this->harness->plugin();

        $proof = $plugin->verify($call);
        $report = $plugin->handle($this->stored($call))->reports[0] ?? null;

        $this->assertInstanceOf(WebhookVerification::class, $proof);
        $this->assertSame('2GG279541U471931P', $proof->recordKey, 'A refund is ordered with the other calls about its charge.');
        $this->assertInstanceOf(PaymentReport::class, $report);
        $this->assertSame([PaymentReportType::Refund, '1JU08902781691411', 'ref:Ab12Cd34Ef56Gh78', '2GG279541U471931P', PaymentOutcome::Succeeded, 1000], [$report->type, $report->providerReference, $report->referenceId, $report->chargeProviderReference, $report->outcome, $report->amount?->amount]);
    }

    /**
     * A denied capture and a dispute are each reported as themselves.
     */
    public function test_a_denied_capture_and_a_dispute_are_each_reported_as_themselves(): void
    {
        $event = PayPalHarness::captureEvent('WH-1AB23456CD789012E-3FG45678HI901234Q', 'PAYMENT.CAPTURE.DENIED', '2GG279541U471931P', 'DECLINED', null);
        $this->harness->paypal->shows('capture', $event['resource']);
        $denied = PayPalHarness::signed($event, $this->now, $this->now);
        $plugin = $this->harness->plugin();

        $charge = $plugin->handle($this->stored($denied))->reports[0] ?? null;
        $disputed = $plugin->handle($this->stored($this->dispute('WH-1AB23456CD789012E-3FG45678HI901234R', 'CUSTOMER.DISPUTE.CREATED', 'OPEN')))->reports[0] ?? null;

        $this->assertInstanceOf(PaymentReport::class, $charge);
        $this->assertSame([PaymentReportType::Charge, PaymentOutcome::Failed, PaymentFailureReason::PayerMustAct], [$charge->type, $charge->outcome, $charge->failureReason]);
        $this->assertInstanceOf(PaymentReport::class, $disputed);
        $this->assertSame([PaymentReportType::Dispute, 'PP-D-27803', '2GG279541U471931P', 1800, PaymentDisputeState::Opened], [$disputed->type, $disputed->providerReference, $disputed->chargeProviderReference, $disputed->amount?->amount, $disputed->disputeStatus]);
    }

    /**
     * A declined capture's notification reads the bank's codes as a declined capture's answer does.
     */
    public function test_a_declined_capture_s_notification_reads_the_bank_s_codes_as_a_declined_capture_s_answer_does(): void
    {
        $cases = [
            'funds short' => [['response_code' => '5120'], PaymentFailureReason::TryAgainLater],
            'PayPal\'s systems' => [['response_code' => '8000'], PaymentFailureReason::CompanyFault],
            'an expired card' => [['response_code' => '5400'], PaymentFailureReason::PayerMustAct],
            'a stolen card' => [['response_code' => '9520'], PaymentFailureReason::NeverWorks],
            'funds short, with an advice to stop' => [['response_code' => '5120', 'payment_advice_code' => '21'], PaymentFailureReason::NeverWorks],
            'a code PayPal does not document' => [['response_code' => 'ZZZZ'], PaymentFailureReason::NeverWorks],
            'no code' => [null, PaymentFailureReason::NeverWorks],
        ];
        $plugin = $this->harness->plugin();
        $index = 0;
        foreach ($cases as $case => [$codes, $reason]) {
            $event = PayPalHarness::captureEvent(sprintf('WH-1AB23456CD789012E-3FG45678HI9012%02d', $index++), 'PAYMENT.CAPTURE.DECLINED', '2GG279541U471931P', 'DECLINED', 'chk,Qm7aXz2Lp9Rt4Vb1Nc8D');
            if ($codes !== null) {
                $event['resource']['processor_response'] = [...$codes, 'avs_code' => 'G', 'cvv_code' => 'P'];
            }
            $this->harness->paypal->shows('capture', $event['resource']);
            $call = PayPalHarness::signed($event, $this->now, $this->now);
            $kept = $plugin->redact($call);

            $report = $plugin->handle($this->stored($call))->reports[0] ?? null;

            $this->assertInstanceOf(PaymentReport::class, $report, $case);
            $this->assertSame([PaymentReportType::Charge, PaymentOutcome::Failed, $reason], [$report->type, $report->outcome, $report->failureReason], $case);
            $this->assertSame($reason, PayPalTranslation::declineReason($event['resource']), $case.': the answer to a capture reads it alike.');
            $this->assertStringNotContainsString('cvv_code', $kept, $case.': the security code\'s check is not kept.');
            $this->assertStringNotContainsString('avs_code', $kept, $case.': the address check is not kept.');
        }
    }

    /**
     * A dispute says where it stands, opened until PayPal resolves it and then won or lost.
     */
    public function test_a_dispute_says_where_it_stands_opened_until_paypal_resolves_it_and_then_won_or_lost(): void
    {
        $cases = [
            'waiting on the account' => ['CUSTOMER.DISPUTE.UPDATED', 'WAITING_FOR_SELLER_RESPONSE', null, PaymentDisputeState::Opened],
            'under review' => ['CUSTOMER.DISPUTE.UPDATED', 'UNDER_REVIEW', null, PaymentDisputeState::Opened],
            'found for the payer' => ['CUSTOMER.DISPUTE.RESOLVED', 'RESOLVED', 'RESOLVED_BUYER_FAVOUR', PaymentDisputeState::Lost],
            'accepted' => ['CUSTOMER.DISPUTE.RESOLVED', 'RESOLVED', 'ACCEPTED', PaymentDisputeState::Lost],
            'found for the account' => ['CUSTOMER.DISPUTE.RESOLVED', 'RESOLVED', 'RESOLVED_SELLER_FAVOUR', PaymentDisputeState::Won],
            'withdrawn by the payer' => ['CUSTOMER.DISPUTE.RESOLVED', 'RESOLVED', 'CANCELED_BY_BUYER', PaymentDisputeState::Won],
            'resolved on an update' => ['CUSTOMER.DISPUTE.UPDATED', 'RESOLVED', 'RESOLVED_BUYER_FAVOUR', PaymentDisputeState::Lost],
        ];
        $plugin = $this->harness->plugin();
        foreach ($cases as $case => [$type, $status, $outcome, $standing]) {
            $report = $plugin->handle($this->stored($this->dispute('WH-DISPUTE-'.md5($case), $type, $status, $outcome)))->reports[0] ?? null;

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
            $processed = $this->harness->plugin()->handle($this->stored($this->dispute('WH-DISPUTE-'.md5($case), 'CUSTOMER.DISPUTE.RESOLVED', 'RESOLVED', $outcome)));

            $this->assertInstanceOf(WebhookResult::class, $processed, $case);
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

        $processed = $this->harness->plugin()->handle($this->stored($call));

        $this->assertInstanceOf(WebhookResult::class, $processed);
        $this->assertSame([], $processed->reports);
    }

    /**
     * A dispute's notification, signed, as PayPal's webhooks write it, and the dispute as PayPal shows it
     * when it is read back.
     *
     * @param  string  $eventId  The event's id.
     * @param  string  $type  Its type.
     * @param  string  $status  The dispute's status.
     * @param  ?string  $outcome  Its outcome code, once resolved.
     */
    private function dispute(string $eventId, string $type, string $status, ?string $outcome = null): IncomingWebhook
    {
        $resource = array_filter([
            'dispute_id' => 'PP-D-27803',
            'create_time' => '2027-01-16T10:00:00.000Z',
            'update_time' => '2027-01-16T10:00:00.000Z',
            'disputed_transactions' => [['seller_transaction_id' => '2GG279541U471931P']],
            'reason' => 'MERCHANDISE_OR_SERVICE_NOT_RECEIVED',
            'status' => $status,
            'dispute_amount' => ['currency_code' => 'USD', 'value' => '18.00'],
            'dispute_outcome' => $outcome === null ? null : ['outcome_code' => $outcome],
        ], static fn (mixed $value): bool => $value !== null);
        $this->harness->paypal->shows('dispute', $resource);

        return PayPalHarness::signed(['id' => $eventId, 'create_time' => '2027-01-16T10:00:05.000Z', 'event_type' => $type, 'resource' => $resource], $this->now, $this->now);
    }

    /**
     * A call as it is stored: what is kept of its body, its type, and the headers its manifest keeps.
     *
     * @param  IncomingWebhook  $call  The call as it arrived.
     */
    private function stored(IncomingWebhook $call): IncomingWebhook
    {
        return new IncomingWebhook($this->harness->plugin()->redact($call), $call->contentType, array_intersect_key($call->headers, array_flip(PayPalHarness::KEPT_HEADERS)), $call->receivedAt, 'incoming-'.bin2hex(random_bytes(4)));
    }
}
