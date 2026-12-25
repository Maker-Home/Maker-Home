<?php

declare(strict_types=1);

namespace Plugins\PayPal\Tests;

use App\Contracts\Capabilities\IncomingWebhook;
use App\Contracts\Capabilities\PaymentReport;
use App\Contracts\Capabilities\PluginFailure;
use App\Contracts\Capabilities\PluginNonsense;
use App\Contracts\Capabilities\WebhookResult;
use App\Contracts\Capabilities\WebhookVerification;
use App\Enums\Integrations\PaymentDisputeState;
use App\Enums\Integrations\PaymentReportType;
use App\Enums\Integrations\PaymentStatus;
use App\Enums\Integrations\WebhookVerificationStatus;
use Illuminate\Http\Client\Request;
use PHPUnit\Framework\TestCase;
use Plugins\PayPal\SignedNoticeReadBack;

/**
 * A signed PayPal notification is a prompt, since PayPal's signature covers only a checksum of the body:
 * before a refund, a dispute or a removed account is reported, the plugin reads it from PayPal and reports
 * what PayPal answers, reports what PayPal does not show as nothing and logs it as an error, leaves the call
 * unprocessed while PayPal cannot be asked, and takes a delivery once, by its transmission's id as well as by
 * its event's (INT-16, INT-9, PAY-54).
 */
final class PayPalReadBackTest extends TestCase
{
    /** The capture the refunds and the dispute are of. */
    private const string CAPTURE = '2GG279541U471931P';

    /** The refund the notifications name. */
    private const string REFUND = '1JU08902781691411';

    /** The error a body PayPal does not confirm is logged with. */
    private const string FORGED = SignedNoticeReadBack::NOT_SHOWN;

    private PayPalHarness $harness;

    private \DateTimeImmutable $now;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->now = new \DateTimeImmutable('@1800000000');
        $this->harness = new PayPalHarness($this->now);
    }

    public function test_a_refund_paypal_does_not_show_reports_nothing_is_processed_and_is_logged(): void
    {
        $call = PayPalHarness::signed($this->refundEvent('WH-4RF12345CD789012E-3FG45678HI901234A', '10.00'), $this->now, $this->now);
        $plugin = $this->harness->plugin();

        $proof = $plugin->verify($call);
        $processed = $plugin->handle($this->stored($call));

        $this->assertInstanceOf(WebhookVerification::class, $proof);
        $this->assertSame(WebhookVerificationStatus::Verified, $proof->status, 'The signature verifies.');
        $this->assertInstanceOf(WebhookResult::class, $processed, 'Answered as processed, so it holds nothing.');
        $this->assertSame([], $processed->reports, 'Nothing reaches the ledger.');
        $this->assertSame([self::FORGED], $this->errors());
        $this->assertCount(1, $this->harness->paypal->requestsTo('GET', 'https://api-m.sandbox.paypal.com/v2/payments/refunds/'.self::REFUND));
    }

    public function test_a_dispute_paypal_does_not_show_reports_nothing_is_processed_and_is_logged(): void
    {
        $call = PayPalHarness::signed([
            'id' => 'WH-4DS12345CD789012E-3FG45678HI901234B',
            'create_time' => '2027-01-16T10:00:05.000Z',
            'event_type' => 'CUSTOMER.DISPUTE.CREATED',
            'resource' => $this->disputeResource('OPEN'),
        ], $this->now, $this->now);

        $processed = $this->harness->plugin()->handle($this->stored($call));

        $this->assertInstanceOf(WebhookResult::class, $processed);
        $this->assertSame([], $processed->reports);
        $this->assertSame([self::FORGED], $this->errors());
        $this->assertCount(1, $this->harness->paypal->requestsTo('GET', 'https://api-m.sandbox.paypal.com/v1/customer/disputes/PP-D-27803'));
    }

    public function test_a_removed_account_paypal_still_holds_reports_nothing_is_processed_and_is_logged(): void
    {
        $token = $this->savedAccount();
        $call = PayPalHarness::signed($this->removalEvent('WH-4TK12345CD789012E-3FG45678HI901234C', $token), $this->now, $this->now);

        $processed = $this->harness->plugin()->handle($this->stored($call));

        $this->assertInstanceOf(WebhookResult::class, $processed);
        $this->assertSame([], $processed->reports, 'PayPal still holds the account, so it was not removed.');
        $this->assertSame([self::FORGED], $this->errors());
        $this->assertSame(1, $this->harness->paypal->methodsHeld());
    }

    public function test_a_removed_account_paypal_no_longer_holds_is_reported_removed(): void
    {
        $call = PayPalHarness::signed($this->removalEvent('WH-4TK12345CD789012E-3FG45678HI901234D', 'vtokSampleAccountA'), $this->now->modify('-2 seconds'), $this->now);

        $processed = $this->harness->plugin()->handle($this->stored($call));

        $this->assertInstanceOf(WebhookResult::class, $processed);
        $report = $processed->reports[0] ?? null;
        $this->assertInstanceOf(PaymentReport::class, $report);
        $this->assertSame([PaymentReportType::MethodRemoved, 'vtokSampleAccountA', $this->now->getTimestamp()], [$report->type, $report->providerReference, $report->at->getTimestamp()], 'The moment is when it arrived: PayPal keeps none for a token it no longer has.');
        $this->assertSame([], $this->errors());
    }

    public function test_a_true_refund_whose_body_lies_about_it_is_reported_as_paypal_shows_it(): void
    {
        $this->harness->paypal->shows('refund', [...$this->refundEvent('', '2.50')['resource'], 'update_time' => '2027-01-15T09:30:00Z']);
        $call = PayPalHarness::signed($this->refundEvent('WH-4RF12345CD789012E-3FG45678HI901234E', '18.00'), $this->now, $this->now);

        $processed = $this->harness->plugin()->handle($this->stored($call));

        $this->assertInstanceOf(WebhookResult::class, $processed);
        $report = $processed->reports[0] ?? null;
        $this->assertInstanceOf(PaymentReport::class, $report);
        $this->assertSame([PaymentReportType::Refund, self::REFUND, self::CAPTURE, PaymentStatus::Succeeded, 250, '2027-01-15T09:30:00+00:00'], [$report->type, $report->providerReference, $report->chargeProviderReference, $report->outcome, $report->amount?->amount, $report->at->format('c')], 'The amount and the moment are PayPal\'s, not the body\'s.');
        $this->assertSame([], $this->errors());
    }

    public function test_a_true_dispute_whose_body_lies_about_where_it_stands_is_reported_as_paypal_shows_it(): void
    {
        $this->harness->paypal->shows('dispute', $this->disputeResource('UNDER_REVIEW'));
        $call = PayPalHarness::signed([
            'id' => 'WH-4DS12345CD789012E-3FG45678HI901234F',
            'create_time' => '2027-01-16T10:00:05.000Z',
            'event_type' => 'CUSTOMER.DISPUTE.RESOLVED',
            'resource' => [...$this->disputeResource('RESOLVED'), 'dispute_outcome' => ['outcome_code' => 'RESOLVED_SELLER_FAVOUR'], 'dispute_amount' => ['currency_code' => 'USD', 'value' => '1.00']],
        ], $this->now, $this->now);

        $processed = $this->harness->plugin()->handle($this->stored($call));

        $this->assertInstanceOf(WebhookResult::class, $processed);
        $report = $processed->reports[0] ?? null;
        $this->assertInstanceOf(PaymentReport::class, $report);
        $this->assertSame([PaymentReportType::Dispute, 'PP-D-27803', self::CAPTURE, PaymentDisputeState::Opened, 1800], [$report->type, $report->providerReference, $report->chargeProviderReference, $report->disputeStatus, $report->amount?->amount]);
    }

    public function test_while_paypal_cannot_be_asked_the_call_faults_where_an_admin_sees_it_and_reports_once_replayed(): void
    {
        $this->harness->paypal->shows('refund', $this->refundEvent('', '10.00')['resource']);
        $stored = $this->stored(PayPalHarness::signed($this->refundEvent('WH-4RF12345CD789012E-3FG45678HI901234G', '10.00'), $this->now, $this->now));

        $faults = [];
        foreach (['unreachable', 'failing'] as $outage) {
            $this->harness->paypal->{$outage} = true;
            try {
                $this->harness->plugin()->handle($stored);
                $faults[] = 'processed';
            } catch (PluginFailure $fault) {
                $faults[] = $fault->getMessage();
            }
            $this->harness->paypal->{$outage} = false;
        }
        $again = $this->harness->plugin()->handle($stored);

        foreach ($faults as $fault) {
            $this->assertStringStartsWith('A signed notification could not be read back from PayPal', $fault, 'A fault the guard records for an admin to see: the call is not parked unseen.');
            $this->assertStringNotContainsString(self::REFUND, $fault, 'The fault carries no id.');
        }
        $this->assertCount(2, $faults);
        $this->assertInstanceOf(WebhookResult::class, $again);
        $this->assertCount(1, $again->reports, 'Replayed once PayPal answers, it reports what PayPal shows.');
        $this->assertSame([], $this->errors(), 'PayPal out of reach is never taken for a changed body.');
    }

    public function test_one_event_under_two_transmissions_is_taken_once_by_its_event(): void
    {
        $event = $this->refundEvent('WH-4RF12345CD789012E-3FG45678HI901234H', '10.00');
        $plugin = $this->harness->plugin();

        $first = $plugin->verify(PayPalHarness::signed($event, $this->now, $this->now, [], PayPalHarness::WEBHOOK_ID, 'a1b2c3d4-0001-11ee-a1b2-0242ac120002'));
        $second = $plugin->verify(PayPalHarness::signed($event, $this->now, $this->now, [], PayPalHarness::WEBHOOK_ID, 'a1b2c3d4-0002-11ee-a1b2-0242ac120002'));

        foreach ([$first, $second] as $proof) {
            $this->assertInstanceOf(WebhookVerification::class, $proof);
            $this->assertSame([WebhookVerificationStatus::Verified, 'WH-4RF12345CD789012E-3FG45678HI901234H'], [$proof->status, $proof->eventId], 'The door answers the second as taken by its event\'s id.');
        }
        $this->assertSame([], $this->errors());
    }

    public function test_two_events_under_one_transmission_are_taken_once_by_the_transmission(): void
    {
        $transmission = 'a1b2c3d4-0003-11ee-a1b2-0242ac120002';
        $plugin = $this->harness->plugin();

        $first = $plugin->verify(PayPalHarness::signed($this->refundEvent('WH-4RF12345CD789012E-3FG45678HI901234J', '10.00'), $this->now, $this->now, [], PayPalHarness::WEBHOOK_ID, $transmission));
        $rewritten = $plugin->verify(PayPalHarness::signed($this->refundEvent('WH-4RF12345CD789012E-3FG45678HI901234K', '10.00'), $this->now, $this->now, [], PayPalHarness::WEBHOOK_ID, $transmission));
        $unreadable = $plugin->verify(PayPalHarness::signed(['id' => 'NOT-OF-THE-WH-FORM'], $this->now, $this->now, [], PayPalHarness::WEBHOOK_ID, $transmission));

        $this->assertInstanceOf(WebhookVerification::class, $first);
        $this->assertSame('WH-4RF12345CD789012E-3FG45678HI901234J', $first->eventId);
        foreach ([$rewritten, $unreadable] as $proof) {
            $this->assertInstanceOf(WebhookVerification::class, $proof);
            $this->assertSame([WebhookVerificationStatus::Verified, 'WH-4RF12345CD789012E-3FG45678HI901234J'], [$proof->status, $proof->eventId], 'Named as the event its transmission carried first, so the door answers it as taken.');
        }
        $again = $plugin->verify(PayPalHarness::signed($this->refundEvent('WH-4RF12345CD789012E-3FG45678HI901234K', '10.00'), $this->now, $this->now, [], PayPalHarness::WEBHOOK_ID, $transmission));
        $this->assertInstanceOf(WebhookVerification::class, $again);
        $this->assertSame('WH-4RF12345CD789012E-3FG45678HI901234J', $again->eventId);
        $this->assertCount(1, array_filter($this->errors(), static fn (string $message): bool => str_contains($message, 'another event than its transmission carried before')), 'Said once for the transmission, however often it comes.');
        $this->assertSame(['event' => 'WH-4RF12345CD789012E-3FG45678HI901234J', 'at' => $this->now->getTimestamp(), 'logged' => true], $this->harness->store->get('transmission:'.$transmission), 'Kept with when it arrived.');
    }

    public function test_a_saved_account_s_read_answered_otherwise_than_found_or_paypal_s_not_found_reports_no_removal_and_faults(): void
    {
        $cases = [
            'failing on its side' => [500, '{"name":"INTERNAL_SERVER_ERROR","message":"An internal server error occurred."}', 'application/json'],
            'refusing the app' => [403, '{"name":"NOT_AUTHORIZED","details":[{"issue":"PERMISSION_DENIED"}]}', 'application/json'],
            'a 404 that is not PayPal\'s own' => [404, '<html>Not Found</html>', 'text/html'],
        ];
        foreach ($cases as $case => [$status, $body, $type]) {
            $this->harness->paypal->respondNext('GET', '#^/v3/vault/payment-tokens/#', $status, $body, $type);
            $stored = $this->stored(PayPalHarness::signed($this->removalEvent('WH-4TK12345CD789012E-'.md5($case), 'vtokSampleAccountA'), $this->now, $this->now));

            try {
                $answer = $this->harness->plugin()->handle($stored);
            } catch (PluginFailure) {
                $answer = 'fault';
            }

            $this->assertSame('fault', $answer, "{$case}: no removal is reported, and an admin sees it.");
        }
        $this->assertSame([], $this->errors());
    }

    public function test_paypal_s_answer_of_another_thing_than_was_asked_for_is_nonsense(): void
    {
        $other = [...$this->refundEvent('', '10.00')['resource'], 'id' => '9ZZ08902781691499'];
        $this->harness->paypal->respondNext('GET', '#^/v2/payments/refunds/#', 200, (string) json_encode($other));
        $stored = $this->stored(PayPalHarness::signed($this->refundEvent('WH-4RF12345CD789012E-3FG45678HI901234L', '10.00'), $this->now, $this->now));

        $this->expectException(PluginNonsense::class);
        $this->harness->plugin()->handle($stored);
    }

    public function test_a_capture_s_or_a_refund_s_read_that_fails_with_a_token_already_held_faults(): void
    {
        $this->harness->paypal->shows('refund', $this->refundEvent('', '10.00')['resource']);
        $capture = PayPalHarness::captureEvent('WH-4CP12345CD789012E-3FG45678HI901234M', 'PAYMENT.CAPTURE.COMPLETED', self::CAPTURE, 'COMPLETED', null);
        $this->harness->paypal->shows('capture', $capture['resource']);
        $plugin = $this->harness->plugin();
        $first = $plugin->handle($this->stored(PayPalHarness::signed($capture, $this->now, $this->now)));
        $this->assertInstanceOf(WebhookResult::class, $first);
        $this->assertCount(1, $first->reports, 'The token is held now.');

        $faults = 0;
        foreach ([['GET', '#^/v2/payments/captures/#', $capture], ['GET', '#^/v2/payments/refunds/#', $this->refundEvent('WH-4RF12345CD789012E-3FG45678HI901234N', '10.00')]] as [$method, $path, $event]) {
            $this->harness->paypal->respondNext($method, $path, 503, '{"name":"SERVICE_UNAVAILABLE","message":"Service unavailable."}');
            try {
                $plugin->handle($this->stored(PayPalHarness::signed($event, $this->now, $this->now)));
            } catch (PluginFailure) {
                $faults++;
            }
        }

        $this->assertSame(2, $faults);
        $this->assertCount(1, array_filter($this->harness->paypal->requests(), static fn (Request $request): bool => str_ends_with($request->url(), '/v1/oauth2/token')), 'Both failed with the token already held.');
    }

    public function test_a_dispute_paypal_shows_in_a_way_the_plugin_cannot_read_is_processed_with_an_error_and_reports_nothing(): void
    {
        $this->harness->paypal->shows('dispute', [...$this->disputeResource('RESOLVED'), 'dispute_outcome' => ['outcome_code' => 'NONE']]);
        $stored = $this->stored(PayPalHarness::signed(['id' => 'WH-4DS12345CD789012E-3FG45678HI901234P', 'create_time' => '2027-01-16T10:00:05.000Z', 'event_type' => 'CUSTOMER.DISPUTE.RESOLVED', 'resource' => $this->disputeResource('OPEN')], $this->now, $this->now));

        $first = $this->harness->plugin()->handle($stored);
        $again = $this->harness->plugin()->handle($stored);

        foreach ([$first, $again] as $processed) {
            $this->assertInstanceOf(WebhookResult::class, $processed, 'Processed, so a replay never fails on it again.');
            $this->assertSame([], $processed->reports);
        }
        $this->assertSame([SignedNoticeReadBack::NOT_READ, SignedNoticeReadBack::NOT_READ], $this->errors());
    }

    public function test_a_body_whose_id_is_not_of_paypal_s_form_is_read_for_nothing_and_reports_nothing(): void
    {
        $refund = $this->refundEvent('WH-4RF12345CD789012E-3FG45678HI901234Q', '10.00');
        $refund['resource']['id'] = '../../v1/customer/disputes/PP-D-27803';
        $dispute = ['id' => 'WH-4DS12345CD789012E-3FG45678HI901234R', 'create_time' => '2027-01-16T10:00:05.000Z', 'event_type' => 'CUSTOMER.DISPUTE.CREATED', 'resource' => [...$this->disputeResource('OPEN'), 'disputed_transactions' => [['seller_transaction_id' => 'any record at all']]]];

        foreach ([$refund, $dispute] as $event) {
            $call = PayPalHarness::signed($event, $this->now, $this->now);
            $proof = $this->harness->plugin()->verify($call);
            $processed = $this->harness->plugin()->handle($this->stored($call));

            $this->assertInstanceOf(WebhookVerification::class, $proof);
            $this->assertNotSame('any record at all', $proof->recordKey, 'A forged id holds no record it chose.');
            $this->assertInstanceOf(WebhookResult::class, $processed);
            $this->assertSame([], $processed->reports);
            $this->assertStringContainsString('not of its documented shape', $processed->summary);
        }
        $this->assertSame([], $this->harness->paypal->requestsTo('GET', 'https://api-m.sandbox.paypal.com/v'), 'Nothing was read.');
    }

    public function test_where_paypal_s_answer_gives_no_moment_the_report_s_is_when_the_call_arrived(): void
    {
        $this->harness->paypal->shows('refund', array_diff_key($this->refundEvent('', '10.00')['resource'], ['create_time' => true, 'update_time' => true]));
        $event = $this->refundEvent('WH-4RF12345CD789012E-3FG45678HI901234S', '10.00');
        $event['resource']['update_time'] = '2030-01-01T00:00:00Z';

        $report = $this->harness->plugin()->handle($this->stored(PayPalHarness::signed($event, $this->now, $this->now)))->reports[0] ?? null;

        $this->assertInstanceOf(PaymentReport::class, $report);
        $this->assertSame($this->now->getTimestamp(), $report->at->getTimestamp());
    }

    /**
     * A refund's notification as PayPal's webhooks write it, for the one refund of the capture.
     *
     * @param  string  $eventId  The event's id.
     * @param  string  $value  The amount it says.
     * @return array<string, mixed>
     */
    private function refundEvent(string $eventId, string $value): array
    {
        return [
            'id' => $eventId,
            'create_time' => '2027-01-15T09:00:05.000Z',
            'resource_type' => 'refund',
            'event_type' => 'PAYMENT.CAPTURE.REFUNDED',
            'resource' => [
                'id' => self::REFUND,
                'amount' => ['currency_code' => 'USD', 'value' => $value],
                'status' => 'COMPLETED',
                'custom_id' => 'ref,Ab12Cd34Ef56Gh78',
                'create_time' => '2027-01-15T09:00:00Z',
                'update_time' => '2027-01-15T09:00:01Z',
                'links' => [
                    ['href' => 'https://api.sandbox.paypal.com/v2/payments/refunds/'.self::REFUND, 'rel' => 'self', 'method' => 'GET'],
                    ['href' => 'https://api.sandbox.paypal.com/v2/payments/captures/'.self::CAPTURE, 'rel' => 'up', 'method' => 'GET'],
                ],
            ],
        ];
    }

    /**
     * A dispute of the capture as PayPal writes it.
     *
     * @param  string  $status  Its status.
     * @return array<string, mixed>
     */
    private function disputeResource(string $status): array
    {
        return [
            'dispute_id' => 'PP-D-27803',
            'create_time' => '2027-01-16T10:00:00.000Z',
            'update_time' => '2027-01-16T10:00:00.000Z',
            'disputed_transactions' => [['seller_transaction_id' => self::CAPTURE]],
            'reason' => 'MERCHANDISE_OR_SERVICE_NOT_RECEIVED',
            'status' => $status,
            'dispute_amount' => ['currency_code' => 'USD', 'value' => '18.00'],
        ];
    }

    /**
     * A saved account's removal as PayPal's webhooks write it.
     *
     * @param  string  $eventId  The event's id.
     * @param  string  $token  The vault's id for it.
     * @return array<string, mixed>
     */
    private function removalEvent(string $eventId, string $token): array
    {
        return [
            'id' => $eventId,
            'create_time' => '2027-01-15T10:00:05.000Z',
            'resource_type' => 'payment_token',
            'event_type' => 'VAULT.PAYMENT-TOKEN.DELETED',
            'resource' => ['id' => $token, 'create_time' => '2027-01-15T10:00:00Z'],
        ];
    }

    /**
     * An account saved in PayPal's vault through a checkout that only saves, as a payer approves it.
     *
     * @return string The vault's id for it.
     */
    private function savedAccount(): string
    {
        $begun = $this->harness->paypal->library();
        $setup = $begun('createSetupToken', ['body' => ['payment_source' => ['paypal' => ['experience_context' => ['return_url' => 'https://example.test/back', 'cancel_url' => 'https://example.test/cancel']]]]]);
        $id = json_decode((string) $setup->getBody(), true)['id'] ?? '';
        $this->harness->paypal->approve($id);
        $saved = $begun('createPaymentToken', ['body' => ['payment_source' => ['token' => ['id' => $id, 'type' => 'SETUP_TOKEN']]]]);

        return (string) (json_decode((string) $saved->getBody(), true)['id'] ?? '');
    }

    /**
     * The messages of the errors logged.
     *
     * @return list<string>
     */
    private function errors(): array
    {
        return array_values(array_map(static fn (array $entry): string => (string) $entry['message'], array_filter($this->harness->log->entries(), static fn (array $entry): bool => $entry['level'] === 'error')));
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
