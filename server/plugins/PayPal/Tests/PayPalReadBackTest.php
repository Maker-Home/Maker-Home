<?php

declare(strict_types=1);

namespace Plugins\PayPal\Tests;

use App\Contracts\Capabilities\CallProof;
use App\Contracts\Capabilities\IncomingCall;
use App\Contracts\Capabilities\PaymentReport;
use App\Contracts\Capabilities\ProcessedCall;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\CallProofVerdict;
use App\Enums\Integrations\PaymentDisputeState;
use App\Enums\Integrations\PaymentOutcome;
use App\Enums\Integrations\PaymentReportType;
use App\Support\Refusal;
use PHPUnit\Framework\TestCase;

/**
 * A signed PayPal notification is a prompt (docs/design.md INT-16, INT-9, R649): PayPal's signature covers
 * only a checksum of the body, so a body rewritten to the same checksum verifies. Each test here signs such
 * a body as PayPal's key would, and so stands for one. Before a refund, a dispute or a removed account is
 * reported, the plugin reads it from PayPal and reports what PayPal answers; what PayPal does not show is
 * reported as nothing, processed, and logged as an error; while PayPal cannot be asked the call is not
 * processed. A delivery is taken once, by its transmission's id as well as by its event's.
 */
final class PayPalReadBackTest extends TestCase
{
    /** The capture the refunds and the dispute are of. */
    private const string CAPTURE = '2GG279541U471931P';

    /** The refund the notifications name. */
    private const string REFUND = '1JU08902781691411';

    /** The error a body PayPal does not confirm is logged with. */
    private const string FORGED = 'A signed PayPal notification reports what PayPal does not show, so its body was changed and it reports nothing';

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
     * A refund PayPal does not show reports nothing is processed and is logged.
     */
    public function test_a_refund_paypal_does_not_show_reports_nothing_is_processed_and_is_logged(): void
    {
        $call = PayPalHarness::signed($this->refundEvent('WH-4RF12345CD789012E-3FG45678HI901234A', '10.00'), $this->now, $this->now);
        $plugin = $this->harness->plugin();

        $proof = $plugin->prove($call);
        $processed = $plugin->process($this->stored($call));

        $this->assertInstanceOf(CallProof::class, $proof);
        $this->assertSame(CallProofVerdict::Proven, $proof->verdict, 'The signature verifies.');
        $this->assertInstanceOf(ProcessedCall::class, $processed, 'Answered as processed, so it holds nothing.');
        $this->assertSame([], $processed->reports, 'Nothing reaches the ledger.');
        $this->assertSame([self::FORGED], $this->errors());
        $this->assertCount(1, $this->harness->paypal->requestsTo('GET', 'https://api-m.sandbox.paypal.com/v2/payments/refunds/'.self::REFUND));
    }

    /**
     * A dispute PayPal does not show reports nothing is processed and is logged.
     */
    public function test_a_dispute_paypal_does_not_show_reports_nothing_is_processed_and_is_logged(): void
    {
        $call = PayPalHarness::signed([
            'id' => 'WH-4DS12345CD789012E-3FG45678HI901234B',
            'create_time' => '2027-01-16T10:00:05.000Z',
            'event_type' => 'CUSTOMER.DISPUTE.CREATED',
            'resource' => $this->disputeResource('OPEN'),
        ], $this->now, $this->now);

        $processed = $this->harness->plugin()->process($this->stored($call));

        $this->assertInstanceOf(ProcessedCall::class, $processed);
        $this->assertSame([], $processed->reports);
        $this->assertSame([self::FORGED], $this->errors());
        $this->assertCount(1, $this->harness->paypal->requestsTo('GET', 'https://api-m.sandbox.paypal.com/v1/customer/disputes/PP-D-27803'));
    }

    /**
     * A removed account PayPal still holds reports nothing is processed and is logged.
     */
    public function test_a_removed_account_paypal_still_holds_reports_nothing_is_processed_and_is_logged(): void
    {
        $token = $this->savedAccount();
        $call = PayPalHarness::signed($this->removalEvent('WH-4TK12345CD789012E-3FG45678HI901234C', $token), $this->now, $this->now);

        $processed = $this->harness->plugin()->process($this->stored($call));

        $this->assertInstanceOf(ProcessedCall::class, $processed);
        $this->assertSame([], $processed->reports, 'PayPal still holds the account, so it was not removed.');
        $this->assertSame([self::FORGED], $this->errors());
        $this->assertSame(1, $this->harness->paypal->methodsHeld());
    }

    /**
     * A removed account PayPal no longer holds is reported removed.
     */
    public function test_a_removed_account_paypal_no_longer_holds_is_reported_removed(): void
    {
        $call = PayPalHarness::signed($this->removalEvent('WH-4TK12345CD789012E-3FG45678HI901234D', 'vtokSampleAccountA'), $this->now->modify('-2 seconds'), $this->now);

        $processed = $this->harness->plugin()->process($this->stored($call));

        $this->assertInstanceOf(ProcessedCall::class, $processed);
        $report = $processed->reports[0] ?? null;
        $this->assertInstanceOf(PaymentReport::class, $report);
        $this->assertSame([PaymentReportType::MethodRemoved, 'vtokSampleAccountA', $this->now->getTimestamp()], [$report->type, $report->companyReference, $report->at->getTimestamp()], 'The moment is when it arrived: PayPal keeps none for a token it no longer has.');
        $this->assertSame([], $this->errors());
    }

    /**
     * A true refund whose body lies about it is reported as PayPal shows it.
     */
    public function test_a_true_refund_whose_body_lies_about_it_is_reported_as_paypal_shows_it(): void
    {
        $this->harness->paypal->shows('refund', [...$this->refundEvent('', '2.50')['resource'], 'update_time' => '2027-01-15T09:30:00Z']);
        $call = PayPalHarness::signed($this->refundEvent('WH-4RF12345CD789012E-3FG45678HI901234E', '18.00'), $this->now, $this->now);

        $processed = $this->harness->plugin()->process($this->stored($call));

        $this->assertInstanceOf(ProcessedCall::class, $processed);
        $report = $processed->reports[0] ?? null;
        $this->assertInstanceOf(PaymentReport::class, $report);
        $this->assertSame([PaymentReportType::Refund, self::REFUND, self::CAPTURE, PaymentOutcome::Succeeded, 250, '2027-01-15T09:30:00+00:00'], [$report->type, $report->companyReference, $report->chargeCompanyReference, $report->outcome, $report->amount?->amount, $report->at->format('c')], 'The amount and the moment are PayPal\'s, not the body\'s.');
        $this->assertSame([], $this->errors());
    }

    /**
     * A true dispute whose body lies about where it stands is reported as PayPal shows it.
     */
    public function test_a_true_dispute_whose_body_lies_about_where_it_stands_is_reported_as_paypal_shows_it(): void
    {
        $this->harness->paypal->shows('dispute', $this->disputeResource('UNDER_REVIEW'));
        $call = PayPalHarness::signed([
            'id' => 'WH-4DS12345CD789012E-3FG45678HI901234F',
            'create_time' => '2027-01-16T10:00:05.000Z',
            'event_type' => 'CUSTOMER.DISPUTE.RESOLVED',
            'resource' => [...$this->disputeResource('RESOLVED'), 'dispute_outcome' => ['outcome_code' => 'RESOLVED_SELLER_FAVOUR'], 'dispute_amount' => ['currency_code' => 'USD', 'value' => '1.00']],
        ], $this->now, $this->now);

        $processed = $this->harness->plugin()->process($this->stored($call));

        $this->assertInstanceOf(ProcessedCall::class, $processed);
        $report = $processed->reports[0] ?? null;
        $this->assertInstanceOf(PaymentReport::class, $report);
        $this->assertSame([PaymentReportType::Dispute, 'PP-D-27803', self::CAPTURE, PaymentDisputeState::Opened, 1800], [$report->type, $report->companyReference, $report->chargeCompanyReference, $report->disputeStatus, $report->amount?->amount]);
    }

    /**
     * While PayPal cannot be asked nothing is reported and the call is not processed until it is tried again.
     */
    public function test_while_paypal_cannot_be_asked_nothing_is_reported_and_the_call_is_not_processed_until_it_is_tried_again(): void
    {
        $this->harness->paypal->shows('refund', $this->refundEvent('', '10.00')['resource']);
        $stored = $this->stored(PayPalHarness::signed($this->refundEvent('WH-4RF12345CD789012E-3FG45678HI901234G', '10.00'), $this->now, $this->now));

        $this->harness->paypal->unreachable = true;
        $unreachable = $this->harness->plugin()->process($stored);
        $this->harness->paypal->unreachable = false;
        $this->harness->paypal->failing = true;
        $failing = $this->harness->plugin()->process($stored);
        $this->harness->paypal->failing = false;
        $again = $this->harness->plugin()->process($stored);

        foreach ([$unreachable, $failing] as $answer) {
            $this->assertInstanceOf(Refusal::class, $answer, 'Not processed: the call fails and holds its record until it is replayed.');
            $this->assertSame(RefusalCode::Unavailable, $answer->code);
        }
        $this->assertInstanceOf(ProcessedCall::class, $again);
        $this->assertCount(1, $again->reports, 'Tried again once PayPal answers, it reports what PayPal shows.');
        $this->assertSame([], $this->errors(), 'PayPal out of reach is never taken for a changed body.');
    }

    /**
     * One event under two transmissions is taken once by its event.
     */
    public function test_one_event_under_two_transmissions_is_taken_once_by_its_event(): void
    {
        $event = $this->refundEvent('WH-4RF12345CD789012E-3FG45678HI901234H', '10.00');
        $plugin = $this->harness->plugin();

        $first = $plugin->prove(PayPalHarness::signed($event, $this->now, $this->now, [], PayPalHarness::WEBHOOK_ID, 'a1b2c3d4-0001-11ee-a1b2-0242ac120002'));
        $second = $plugin->prove(PayPalHarness::signed($event, $this->now, $this->now, [], PayPalHarness::WEBHOOK_ID, 'a1b2c3d4-0002-11ee-a1b2-0242ac120002'));

        foreach ([$first, $second] as $proof) {
            $this->assertInstanceOf(CallProof::class, $proof);
            $this->assertSame([CallProofVerdict::Proven, 'WH-4RF12345CD789012E-3FG45678HI901234H'], [$proof->verdict, $proof->senderCallId], 'The door answers the second as taken by its event\'s id.');
        }
        $this->assertSame([], $this->errors());
    }

    /**
     * Two events under one transmission are taken once by the transmission.
     */
    public function test_two_events_under_one_transmission_are_taken_once_by_the_transmission(): void
    {
        $transmission = 'a1b2c3d4-0003-11ee-a1b2-0242ac120002';
        $plugin = $this->harness->plugin();

        $first = $plugin->prove(PayPalHarness::signed($this->refundEvent('WH-4RF12345CD789012E-3FG45678HI901234J', '10.00'), $this->now, $this->now, [], PayPalHarness::WEBHOOK_ID, $transmission));
        $rewritten = $plugin->prove(PayPalHarness::signed($this->refundEvent('WH-4RF12345CD789012E-3FG45678HI901234K', '10.00'), $this->now, $this->now, [], PayPalHarness::WEBHOOK_ID, $transmission));
        $unreadable = $plugin->prove(PayPalHarness::signed(['id' => 'NOT-OF-THE-WH-FORM'], $this->now, $this->now, [], PayPalHarness::WEBHOOK_ID, $transmission));

        $this->assertInstanceOf(CallProof::class, $first);
        $this->assertSame('WH-4RF12345CD789012E-3FG45678HI901234J', $first->senderCallId);
        foreach ([$rewritten, $unreadable] as $proof) {
            $this->assertInstanceOf(CallProof::class, $proof);
            $this->assertSame([CallProofVerdict::Proven, 'WH-4RF12345CD789012E-3FG45678HI901234J'], [$proof->verdict, $proof->senderCallId], 'Named as the event its transmission carried first, so the door answers it as taken.');
        }
        $this->assertCount(2, array_filter($this->errors(), static fn (string $message): bool => str_contains($message, 'another event than its transmission carried before')));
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
     * @param  IncomingCall  $call  The call as it arrived.
     */
    private function stored(IncomingCall $call): IncomingCall
    {
        return new IncomingCall($this->harness->plugin()->keep($call), $call->contentType, array_intersect_key($call->headers, array_flip(PayPalHarness::KEPT_HEADERS)), $call->receivedAt, 'incoming-'.bin2hex(random_bytes(4)));
    }
}
