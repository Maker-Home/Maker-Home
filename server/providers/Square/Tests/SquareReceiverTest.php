<?php

declare(strict_types=1);

namespace Providers\Square\Tests;

use App\Contracts\Capabilities\CallProof;
use App\Contracts\Capabilities\IncomingCall;
use App\Contracts\Capabilities\PaymentReport;
use App\Contracts\Capabilities\ProcessedCall;
use App\Contracts\Capabilities\WebhookReceiver;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\CallProofVerdict;
use App\Enums\Integrations\PaymentDisputeStatus;
use App\Enums\Integrations\PaymentOutcome;
use App\Enums\Integrations\PaymentReportKind;
use App\Support\Refusal;
use Illuminate\Http\Client\Request;
use Providers\Square\NotificationProof;
use Providers\Square\SquareTerms;
use Tests\Support\Integrations\Conformance\WebhookReceiverConformance;

/**
 * The notifications Square posts (docs/design.md SEC-26, INT-16) pass the `webhookReceiver` conformance
 * suite, and are proven as Square documents: the base64 of the HMAC-SHA256 under the subscription's
 * signature key of its notification address and the body, that address the settings' own, and a body
 * made within Square's day of retries, each named by Square's own event id. Each is translated into the
 * report its processing answers: a payment of the provider's own application, a refund, a dispute with
 * where it stands, and a card on file Square changed or took off; a register's payment, a payout and
 * anything else report nothing. Processing asks Square nothing.
 */
final class SquareReceiverTest extends WebhookReceiverConformance
{
    /** The provider's world, fresh for each test. */
    private SquareHarness $harness;

    /**
     * A fresh world.
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->harness = new SquareHarness;
    }

    /**
     * A call signed for another address is refused.
     */
    public function test_a_call_signed_for_another_address_is_refused(): void
    {
        $at = new \DateTimeImmutable('@'.SquareHarness::START);
        $body = SquareHarness::notification('payment.updated', 'payment', self::payment('PAYOTHERADDRESS'), 'event-address', $at);

        $proof = $this->harness->provider()->prove(SquareHarness::call($body, $at, null, 'https://elsewhere.example.org/hook'));

        $this->assertInstanceOf(CallProof::class, $proof);
        $this->assertSame(CallProofVerdict::Refused, $proof->verdict);
    }

    /**
     * A call with no signature is refused and with no signature key set is unavailable.
     */
    public function test_a_call_with_no_signature_is_refused_and_with_no_signature_key_set_is_unavailable(): void
    {
        $at = new \DateTimeImmutable('@'.SquareHarness::START);
        $call = SquareHarness::call(SquareHarness::notification('payment.updated', 'payment', self::payment('PAYUNSIGNED'), 'event-unsigned', $at), $at);

        $unsigned = $this->harness->provider()->prove(new IncomingCall($call->body, $call->contentType, [], $at));
        $unset = $this->harness->provider(['signatureKey' => null])->prove($call);

        $this->assertInstanceOf(CallProof::class, $unsigned);
        $this->assertSame(CallProofVerdict::Refused, $unsigned->verdict);
        $this->assertInstanceOf(Refusal::class, $unset);
        $this->assertSame(RefusalCode::Unavailable, $unset->code);
    }

    /**
     * A call made within square's day of retries is proven and one older is not.
     */
    public function test_a_call_made_within_square_s_day_of_retries_is_proven_and_one_older_is_not(): void
    {
        $arrives = new \DateTimeImmutable('@'.SquareHarness::START);
        $retried = $arrives->modify('-'.(NotificationProof::MADE_WITHIN_SECONDS - 60).' seconds');
        $older = $arrives->modify('-'.(NotificationProof::MADE_WITHIN_SECONDS + 60).' seconds');

        $retry = $this->harness->provider()->prove(SquareHarness::call(SquareHarness::notification('payment.updated', 'payment', self::payment('PAYRETRIED'), 'event-retry', $retried), $arrives));
        $old = $this->harness->provider()->prove(SquareHarness::call(SquareHarness::notification('payment.updated', 'payment', self::payment('PAYRETRIED'), 'event-old', $older), $arrives));

        $this->assertInstanceOf(CallProof::class, $retry);
        $this->assertInstanceOf(CallProof::class, $old);
        $this->assertSame([CallProofVerdict::Proven, CallProofVerdict::Refused], [$retry->verdict, $old->verdict]);
    }

    /**
     * A refund and a dispute are named by their payment and reported as themselves.
     */
    public function test_a_refund_and_a_dispute_are_named_by_their_payment_and_reported_as_themselves(): void
    {
        $at = new \DateTimeImmutable('@'.SquareHarness::START);
        $refund = ['id' => 'PAYREFUNDED_R1', 'status' => 'COMPLETED', 'amount_money' => ['amount' => 500, 'currency' => 'USD'], 'payment_id' => 'PAYREFUNDED', 'updated_at' => SquareTerms::timeText($at)];
        $dispute = ['id' => 'DISPUTE1', 'amount_money' => ['amount' => 8801, 'currency' => 'USD'], 'reason' => 'AMOUNT_DIFFERS', 'state' => 'EVIDENCE_REQUIRED', 'disputed_payment' => ['payment_id' => 'PAYDISPUTED'], 'card_brand' => 'VISA', 'updated_at' => SquareTerms::timeText($at)];
        $refundCall = SquareHarness::call(SquareHarness::notification('refund.updated', 'refund', $refund, 'event-refund', $at), $at);
        $disputeCall = SquareHarness::call(SquareHarness::notification('dispute.created', 'dispute', $dispute, 'event-dispute', $at), $at);
        $provider = $this->harness->provider();

        $proofs = [$provider->prove($refundCall), $provider->prove($disputeCall)];
        [$refunded, $disputed] = self::reports($provider, $refundCall, $disputeCall);

        $this->assertSame(['PAYREFUNDED', 'PAYDISPUTED'], array_map(static fn (CallProof|Refusal $proof): ?string => $proof instanceof CallProof ? $proof->recordKey : null, $proofs));
        $this->assertSame([PaymentReportKind::Refund, 'PAYREFUNDED_R1', 'PAYREFUNDED', PaymentOutcome::Succeeded, 500], [$refunded->kind, $refunded->providerReference, $refunded->chargeProviderReference, $refunded->outcome, $refunded->amount?->amount]);
        $this->assertSame([PaymentReportKind::Dispute, 'DISPUTE1', 'PAYDISPUTED', 8801, PaymentDisputeStatus::Opened], [$disputed->kind, $disputed->providerReference, $disputed->chargeProviderReference, $disputed->amount?->amount, $disputed->disputeStatus]);
    }

    /**
     * A dispute says where it stands by its state, and one in a state square does not document reports nothing.
     */
    public function test_a_dispute_says_where_it_stands_by_its_state_and_one_in_a_state_square_does_not_document_reports_nothing(): void
    {
        $at = new \DateTimeImmutable('@'.SquareHarness::START);
        $provider = $this->harness->provider();
        $states = ['EVIDENCE_REQUIRED' => PaymentDisputeStatus::Opened, 'INQUIRY_PROCESSING' => PaymentDisputeStatus::Opened, 'WON' => PaymentDisputeStatus::Won, 'INQUIRY_CLOSED' => PaymentDisputeStatus::Won, 'LOST' => PaymentDisputeStatus::Lost, 'ACCEPTED' => PaymentDisputeStatus::Lost];
        $read = [];
        foreach (array_keys($states) as $state) {
            $dispute = ['id' => 'DISPUTE_'.$state, 'amount_money' => ['amount' => 2500, 'currency' => 'USD'], 'state' => $state, 'disputed_payment' => ['payment_id' => 'PAYDISPUTED'], 'updated_at' => SquareTerms::timeText($at)];
            $reports = self::reports($provider, SquareHarness::call(SquareHarness::notification('dispute.state.updated', 'dispute', $dispute, 'event-'.$state, $at), $at));
            $read[$state] = $reports[0]->disputeStatus ?? null;
        }
        $unknown = $provider->process(SquareHarness::stored(SquareHarness::call(SquareHarness::notification('dispute.state.updated', 'dispute', ['id' => 'DISPUTE_ODD', 'state' => 'SOMETHING_NEW', 'disputed_payment' => ['payment_id' => 'PAYDISPUTED']], 'event-odd', $at), $at)));

        $this->assertSame($states, $read);
        $this->assertSame([], $unknown->reports);
    }

    /**
     * A card square updated or took off file is reported by its token.
     */
    public function test_a_card_square_updated_or_took_off_file_is_reported_by_its_token(): void
    {
        $at = new \DateTimeImmutable('@'.SquareHarness::START);
        $card = ['id' => 'ccof:UPDATED1', 'customer_id' => 'CUSTUPDATED', 'card_brand' => 'MASTERCARD', 'last_4' => '4444', 'exp_month' => 2, 'exp_year' => (int) $at->format('Y') + 4, 'enabled' => true];
        $provider = $this->harness->provider();

        [$updated, $removed] = self::reports(
            $provider,
            SquareHarness::call(SquareHarness::notification('card.automatically_updated', 'card', $card, 'event-card-1', $at), $at),
            SquareHarness::call(SquareHarness::notification('card.disabled', 'card', [...$card, 'enabled' => false], 'event-card-2', $at), $at),
        );
        $this->assertSame([PaymentReportKind::MethodUpdated, 'CUSTUPDATED|ccof:UPDATED1', 'Mastercard', '4444'], [$updated->kind, $updated->providerReference, $updated->method?->brand, $updated->method?->lastFour]);
        $this->assertSame([PaymentReportKind::MethodRemoved, 'CUSTUPDATED|ccof:UPDATED1'], [$removed->kind, $removed->providerReference]);
    }

    /**
     * A register's payment and a payout hand nothing to the core.
     */
    public function test_a_register_s_payment_and_a_payout_hand_nothing_to_the_core(): void
    {
        $at = new \DateTimeImmutable('@'.SquareHarness::START);
        $register = [...self::payment('PAYREGISTER'), 'application_details' => ['square_product' => 'SQUARE_POS', 'application_id' => RecordedSquare::REGISTER_APPLICATION_ID]];
        $provider = $this->harness->provider();

        $sale = $provider->process(SquareHarness::stored(SquareHarness::call(SquareHarness::notification('payment.created', 'payment', $register, 'event-sale', $at), $at)));
        $payout = $provider->process(SquareHarness::stored(SquareHarness::call(SquareHarness::notification('payout.paid', 'payout', ['id' => 'po_1', 'status' => 'PAID'], 'event-payout', $at), $at)));

        $this->assertSame([[], []], [$sale->reports, $payout->reports]);
    }

    /**
     * A failed payment of its own is reported with its reason.
     */
    public function test_a_failed_payment_of_its_own_is_reported_with_its_reason(): void
    {
        $at = new \DateTimeImmutable('@'.SquareHarness::START);
        $failed = [...self::payment('PAYDECLINED'), 'status' => 'FAILED', 'card_details' => ['status' => 'FAILED', 'errors' => [['category' => 'PAYMENT_METHOD_ERROR', 'code' => 'CARD_EXPIRED']]]];

        $report = self::reports($this->harness->provider(), SquareHarness::call(SquareHarness::notification('payment.updated', 'payment', $failed, 'event-failed', $at), $at))[0];

        $this->assertSame([PaymentReportKind::Charge, 'reference-of-PAYDECLINED', PaymentOutcome::Failed, 'payerMustAct'], [$report->kind, $report->reference, $report->outcome, $report->failureReason?->value]);
    }

    /**
     * A payment of its own whose reference square kept only as its digest is reported without one.
     */
    public function test_a_payment_of_its_own_whose_reference_square_kept_only_as_its_digest_is_reported_without_one(): void
    {
        $at = new \DateTimeImmutable('@'.SquareHarness::START);
        $digested = [...self::payment('PAYDIGESTED'), 'reference_id' => SquareTerms::squareReference('charge-'.str_repeat('y', 60))];

        $report = self::reports($this->harness->provider(), SquareHarness::call(SquareHarness::notification('payment.updated', 'payment', $digested, 'event-digest', $at), $at))[0];

        $this->assertSame([PaymentReportKind::Charge, 'PAYDIGESTED', null, PaymentOutcome::Succeeded], [$report->kind, $report->providerReference, $report->reference, $report->outcome], 'A digest is never taken for the system\'s own reference.');
    }

    /**
     * The provider, with complete settings.
     */
    #[\Override]
    protected function receiver(): WebhookReceiver
    {
        return $this->harness->provider();
    }

    /**
     * Square's notification that the record's payment was updated, signed with the subscription's key.
     *
     * @param  string  $record  The payment's id.
     * @param  string  $callId  Made into the event's id.
     * @param  \DateTimeImmutable  $at  When it arrives, a moment after Square made it.
     */
    #[\Override]
    protected function genuineCall(string $record, string $callId, \DateTimeImmutable $at): IncomingCall
    {
        return SquareHarness::call(SquareHarness::notification('payment.updated', 'payment', self::payment($record), 'event-'.$callId, $at->modify('-2 seconds')), $at);
    }

    /**
     * The same notification signed with a key that is not the subscription's.
     *
     * @param  string  $record  The payment's id.
     * @param  string  $callId  Made into the event's id.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function forgedCall(string $record, string $callId, \DateTimeImmutable $at): IncomingCall
    {
        return SquareHarness::call(SquareHarness::notification('payment.updated', 'payment', self::payment($record), 'event-'.$callId, $at->modify('-2 seconds')), $at, 'NotTheSubscriptionsKey_000000');
    }

    /**
     * A genuine notification made three days before it arrives.
     *
     * @param  string  $record  The payment's id.
     * @param  string  $callId  Made into the event's id.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function staleCall(string $record, string $callId, \DateTimeImmutable $at): IncomingCall
    {
        return SquareHarness::call(SquareHarness::notification('payment.updated', 'payment', self::payment($record), 'event-'.$callId, $at->modify('-3 days')), $at);
    }

    /**
     * A genuine notification with another amount put in its body after it was signed.
     *
     * @param  string  $record  The payment's id.
     * @param  string  $callId  Made into the event's id.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function tamperedCall(string $record, string $callId, \DateTimeImmutable $at): IncomingCall
    {
        $signed = $this->genuineCall($record, $callId, $at);
        $changed = SquareHarness::notification('payment.updated', 'payment', [...self::payment($record), 'amount_money' => ['amount' => 1, 'currency' => 'USD']], 'event-'.$callId, $at->modify('-2 seconds'));

        return new IncomingCall($changed, $signed->contentType, $signed->headers, $at);
    }

    /**
     * Square does not ask back, so no call goes unconfirmed.
     *
     * @param  string  $record  Unused.
     * @param  string  $callId  Unused.
     * @param  \DateTimeImmutable  $at  Unused.
     */
    #[\Override]
    protected function unconfirmedCall(string $record, string $callId, \DateTimeImmutable $at): ?IncomingCall
    {
        return null;
    }

    /**
     * Square signs every notification, so none is unsigned.
     *
     * @param  string  $record  Unused.
     * @param  string  $callId  Unused.
     * @param  \DateTimeImmutable  $at  Unused.
     */
    #[\Override]
    protected function unsignedCall(string $record, string $callId, \DateTimeImmutable $at): ?IncomingCall
    {
        return null;
    }

    /**
     * Square reads each notification's own event id, and names a call by it.
     */
    #[\Override]
    protected function namesItsCalls(): bool
    {
        return true;
    }

    /**
     * What processing has done so far: it answers its reports and does nothing itself, so the only effect
     * it could have is a call to Square, or a change to what the provider keeps.
     *
     * @param  WebhookReceiver  $receiver  The receiver.
     */
    #[\Override]
    protected function effects(WebhookReceiver $receiver): string
    {
        return (string) json_encode([
            array_map(static fn (Request $request): string => $request->method().' '.$request->url(), $this->harness->square->requests()),
            serialize($this->harness->cache),
        ]);
    }

    /**
     * The reports processing a call, or several in turn, answers.
     *
     * @param  WebhookReceiver  $provider  The provider.
     * @param  IncomingCall  ...$calls  The calls as they arrived.
     * @return list<PaymentReport>
     */
    private static function reports(WebhookReceiver $provider, IncomingCall ...$calls): array
    {
        $reports = [];
        foreach ($calls as $call) {
            $processed = $provider->process(SquareHarness::stored($call));
            self::assertInstanceOf(ProcessedCall::class, $processed);
            foreach ($processed->reports as $report) {
                self::assertInstanceOf(PaymentReport::class, $report);
                $reports[] = $report;
            }
        }

        return $reports;
    }

    /**
     * A payment of the provider's own application, as Square's webhooks carry it.
     *
     * @param  string  $id  Its id.
     * @return array<string, mixed>
     */
    private static function payment(string $id): array
    {
        return [
            'id' => $id,
            'created_at' => SquareTerms::timeText(new \DateTimeImmutable('@'.(SquareHarness::START - 60))),
            'updated_at' => SquareTerms::timeText(new \DateTimeImmutable('@'.(SquareHarness::START - 10))),
            'amount_money' => ['amount' => 2500, 'currency' => 'USD'],
            'total_money' => ['amount' => 2500, 'currency' => 'USD'],
            'status' => 'COMPLETED',
            'source_type' => 'CARD',
            'location_id' => RecordedSquare::LOCATION,
            'reference_id' => 'reference-of-'.$id,
            'application_details' => ['square_product' => 'ECOMMERCE_API', 'application_id' => RecordedSquare::APPLICATION_ID],
        ];
    }

    /**
     * Square signs every notification, so each is proven at the door.
     */
    #[\Override]
    protected function provesByAskingBack(): bool
    {
        return false;
    }
}
