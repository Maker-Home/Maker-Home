<?php

declare(strict_types=1);

namespace Plugins\Square\Tests;

use App\Contracts\Capabilities\IncomingWebhook;
use App\Contracts\Capabilities\PaymentCheckout;
use App\Contracts\Capabilities\PaymentCheckoutCompletion;
use App\Contracts\Capabilities\PaymentCheckoutRequest;
use App\Contracts\Capabilities\PaymentCheckoutResult;
use App\Contracts\Capabilities\PaymentReport;
use App\Contracts\Capabilities\WebhookReceiver;
use App\Contracts\Capabilities\WebhookResult;
use App\Contracts\Capabilities\WebhookVerification;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\PaymentDisputeState;
use App\Enums\Integrations\PaymentOutcome;
use App\Enums\Integrations\PaymentReportType;
use App\Enums\Integrations\WebhookReceiverAbility;
use App\Enums\Integrations\WebhookVerificationStatus;
use App\Support\Integrations\PluginManifest;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use Illuminate\Http\Client\Request;
use Plugins\Square\NotificationProof;
use Plugins\Square\SquareTerms;
use Tests\Support\Integrations\Conformance\PaymentInterfaceConformance;
use Tests\Support\Integrations\Conformance\WebhookReceiverConformance;

/**
 * The notifications Square posts (docs/design.md SEC-26, INT-16) pass the `webhookReceiver` conformance
 * suite, and are proven as Square documents: the base64 of the HMAC-SHA256 under the subscription's
 * signature key of its notification address and the body, that address the settings' own, and a body
 * made within Square's day of retries, each named by Square's own event id. Each is translated into the
 * report its processing answers: a payment of the plugin's own application, a refund and a dispute of
 * one with where it stands, each told by the payment it names, read once, and a card on file the
 * plugin saved that Square changed or took off; what is about a register's payment, a card saved
 * elsewhere, a payout and anything else report nothing, and an object that cannot be read as the API
 * version of the plugin gives it is refused. Processing acts on nothing at Square.
 */
final class SquareReceiverTest extends WebhookReceiverConformance
{
    /** The plugin's world, fresh for each test. */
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

        $proof = $this->harness->plugin()->verify(SquareHarness::call($body, $at, null, 'https://elsewhere.example.org/hook'));

        $this->assertInstanceOf(WebhookVerification::class, $proof);
        $this->assertSame(WebhookVerificationStatus::Refused, $proof->status);
    }

    /**
     * A call with no signature is refused and with no signature key set is unavailable.
     */
    public function test_a_call_with_no_signature_is_refused_and_with_no_signature_key_set_is_unavailable(): void
    {
        $at = new \DateTimeImmutable('@'.SquareHarness::START);
        $call = SquareHarness::call(SquareHarness::notification('payment.updated', 'payment', self::payment('PAYUNSIGNED'), 'event-unsigned', $at), $at);

        $unsigned = $this->harness->plugin()->verify(new IncomingWebhook($call->body, $call->contentType, [], $at));
        $unset = $this->harness->plugin(['signatureKey' => null])->verify($call);

        $this->assertInstanceOf(WebhookVerification::class, $unsigned);
        $this->assertSame(WebhookVerificationStatus::Refused, $unsigned->status);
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

        $retry = $this->harness->plugin()->verify(SquareHarness::call(SquareHarness::notification('payment.updated', 'payment', self::payment('PAYRETRIED'), 'event-retry', $retried), $arrives));
        $old = $this->harness->plugin()->verify(SquareHarness::call(SquareHarness::notification('payment.updated', 'payment', self::payment('PAYRETRIED'), 'event-old', $older), $arrives));

        $this->assertInstanceOf(WebhookVerification::class, $retry);
        $this->assertInstanceOf(WebhookVerification::class, $old);
        $this->assertSame([WebhookVerificationStatus::Verified, WebhookVerificationStatus::Refused], [$retry->status, $old->status]);
    }

    /**
     * A refund and a dispute are named by their payment and reported as themselves.
     */
    public function test_a_refund_and_a_dispute_are_named_by_their_payment_and_reported_as_themselves(): void
    {
        $at = new \DateTimeImmutable('@'.SquareHarness::START);
        $paid = $this->ownPayment();
        $refund = ['id' => $paid.'_R1', 'status' => 'COMPLETED', 'amount_money' => ['amount' => 500, 'currency' => 'USD'], 'payment_id' => $paid, 'updated_at' => SquareTerms::timeText($at)];
        $dispute = ['id' => 'DISPUTE1', 'amount_money' => ['amount' => 1800, 'currency' => 'USD'], 'reason' => 'AMOUNT_DIFFERS', 'state' => 'EVIDENCE_REQUIRED', 'disputed_payment' => ['payment_id' => $paid], 'card_brand' => 'VISA', 'updated_at' => SquareTerms::timeText($at)];
        $refundCall = SquareHarness::call(SquareHarness::notification('refund.updated', 'refund', $refund, 'event-refund', $at), $at);
        $disputeCall = SquareHarness::call(SquareHarness::notification('dispute.created', 'dispute', $dispute, 'event-dispute', $at), $at);
        $plugin = $this->harness->plugin();

        $proofs = [$plugin->verify($refundCall), $plugin->verify($disputeCall)];
        [$refunded, $disputed] = self::reports($plugin, $refundCall, $disputeCall);

        $this->assertSame([$paid, $paid], array_map(static fn (WebhookVerification|Refusal $proof): ?string => $proof instanceof WebhookVerification ? $proof->recordKey : null, $proofs));
        $this->assertSame([PaymentReportType::Refund, $paid.'_R1', $paid, PaymentOutcome::Succeeded, 500], [$refunded->type, $refunded->providerReference, $refunded->chargeProviderReference, $refunded->outcome, $refunded->amount?->amount]);
        $this->assertSame([PaymentReportType::Dispute, 'DISPUTE1', $paid, 1800, PaymentDisputeState::Opened], [$disputed->type, $disputed->providerReference, $disputed->chargeProviderReference, $disputed->amount?->amount, $disputed->disputeStatus]);
        $this->assertCount(2, $this->harness->square->requestsTo('GET', 'payments/'.$paid), 'Each reads the payment it names once.');
    }

    /**
     * A refund whose payment cannot be read now, or is read with no payment in it, waits and reports nothing.
     */
    public function test_a_refund_whose_payment_cannot_be_read_now_or_is_read_with_no_payment_in_it_waits_and_reports_nothing(): void
    {
        $at = new \DateTimeImmutable('@'.SquareHarness::START);
        $paid = $this->ownPayment();
        $refund = ['id' => $paid.'_R1', 'status' => 'COMPLETED', 'amount_money' => ['amount' => 500, 'currency' => 'USD'], 'payment_id' => $paid, 'updated_at' => SquareTerms::timeText($at)];
        $call = SquareHarness::stored(SquareHarness::call(SquareHarness::notification('refund.updated', 'refund', $refund, 'event-refund-waits', $at), $at));
        $plugin = $this->harness->plugin();

        $this->harness->square->failingOn = ['GET payments/'.$paid];
        $failed = $plugin->handle($call);
        $this->harness->square->failingOn = [];
        $this->harness->square->answersBare = ['GET payments/'.$paid];
        $empty = $plugin->handle($call);
        $later = $plugin->handle($call);

        foreach (['a read that failed' => $failed, 'a read with no payment in it' => $empty] as $case => $result) {
            $this->assertInstanceOf(Refusal::class, $result, "After {$case} the call waits, and is never taken as a register sale's.");
            $this->assertSame(RefusalCode::Unavailable, $result->code);
        }
        $this->assertInstanceOf(WebhookResult::class, $later);
        $this->assertCount(1, $later->reports, 'Once the payment is read, the refund is reported.');
    }

    /**
     * A refund a dispute and a card of the register's report nothing.
     */
    public function test_a_refund_a_dispute_and_a_card_of_the_register_s_report_nothing(): void
    {
        $at = new \DateTimeImmutable('@'.SquareHarness::START);
        $sale = $this->harness->square->registerSale(2140, 140);
        $refund = ['id' => $sale.'_R1', 'status' => 'COMPLETED', 'amount_money' => ['amount' => 1070, 'currency' => 'USD'], 'payment_id' => $sale, 'updated_at' => SquareTerms::timeText($at)];
        $dispute = ['id' => 'DISPUTEDESK', 'amount_money' => ['amount' => 2140, 'currency' => 'USD'], 'state' => 'EVIDENCE_REQUIRED', 'disputed_payment' => ['payment_id' => $sale], 'updated_at' => SquareTerms::timeText($at)];
        $card = ['id' => 'ccof:ATDESK1', 'customer_id' => 'CUSTATDESK', 'card_brand' => 'VISA', 'last_4' => '4242', 'exp_month' => 2, 'exp_year' => (int) $at->format('Y') + 4, 'enabled' => true];
        $plugin = $this->harness->plugin();

        $processed = array_map(static fn (IncomingWebhook $call): WebhookResult|Refusal => $plugin->handle(SquareHarness::stored($call)), [
            SquareHarness::call(SquareHarness::notification('refund.created', 'refund', $refund, 'event-desk-refund', $at), $at),
            SquareHarness::call(SquareHarness::notification('dispute.created', 'dispute', $dispute, 'event-desk-dispute', $at), $at),
            SquareHarness::call(SquareHarness::notification('card.automatically_updated', 'card', $card, 'event-desk-card', $at), $at),
        ]);

        foreach ($processed as $result) {
            $this->assertInstanceOf(WebhookResult::class, $result);
            $this->assertSame([], $result->reports, 'What is about a register sale goes the way register sales go.');
        }
    }

    /**
     * A dispute says where it stands by its state, and one in a state square does not document is refused.
     */
    public function test_a_dispute_says_where_it_stands_by_its_state_and_one_in_a_state_square_does_not_document_is_refused(): void
    {
        $at = new \DateTimeImmutable('@'.SquareHarness::START);
        $paid = $this->ownPayment();
        $plugin = $this->harness->plugin();
        $states = ['EVIDENCE_REQUIRED' => PaymentDisputeState::Opened, 'INQUIRY_PROCESSING' => PaymentDisputeState::Opened, 'WON' => PaymentDisputeState::Won, 'INQUIRY_CLOSED' => PaymentDisputeState::Won, 'LOST' => PaymentDisputeState::Lost, 'ACCEPTED' => PaymentDisputeState::Lost];
        $read = [];
        foreach (array_keys($states) as $state) {
            $dispute = ['id' => 'DISPUTE_'.$state, 'amount_money' => ['amount' => 1800, 'currency' => 'USD'], 'state' => $state, 'disputed_payment' => ['payment_id' => $paid], 'updated_at' => SquareTerms::timeText($at)];
            $reports = self::reports($plugin, SquareHarness::call(SquareHarness::notification('dispute.state.updated', 'dispute', $dispute, 'event-'.$state, $at), $at));
            $read[$state] = $reports[0]->disputeStatus ?? null;
        }
        $unknown = $plugin->handle(SquareHarness::stored(SquareHarness::call(SquareHarness::notification('dispute.state.updated', 'dispute', ['id' => 'DISPUTE_ODD', 'state' => 'SOMETHING_NEW', 'disputed_payment' => ['payment_id' => $paid]], 'event-odd', $at), $at)));

        $this->assertSame($states, $read);
        $this->assertInstanceOf(Refusal::class, $unknown, 'An object that cannot be read waits to be replayed, and is never marked as done.');
        $this->assertSame(RefusalCode::Unavailable, $unknown->code);
    }

    /**
     * A payment that names no application cannot be read and is refused.
     */
    public function test_a_payment_that_names_no_application_cannot_be_read_and_is_refused(): void
    {
        $at = new \DateTimeImmutable('@'.SquareHarness::START);
        $payment = self::payment('PAYNOAPPLICATION');
        unset($payment['application_details']);

        $processed = $this->harness->plugin()->handle(SquareHarness::stored(SquareHarness::call(SquareHarness::notification('payment.updated', 'payment', $payment, 'event-no-app', $at), $at)));

        $this->assertInstanceOf(Refusal::class, $processed, 'Under a version that lacks it, an own payment would otherwise read as a register sale.');
        $this->assertSame(RefusalCode::Unavailable, $processed->code);
    }

    /**
     * A card square updated or took off file is reported by its token.
     */
    public function test_a_card_square_updated_or_took_off_file_is_reported_by_its_token(): void
    {
        $at = new \DateTimeImmutable('@'.SquareHarness::START);
        $plugin = $this->harness->plugin();
        $token = $this->savedCard();
        [$customer, $id] = explode('|', $token);
        $card = [...$this->harness->square->cards[$id], 'card_brand' => 'MASTERCARD', 'last_4' => '4444'];

        [$updated, $removed] = self::reports(
            $plugin,
            SquareHarness::call(SquareHarness::notification('card.automatically_updated', 'card', $card, 'event-card-1', $at), $at),
            SquareHarness::call(SquareHarness::notification('card.disabled', 'card', [...$card, 'enabled' => false], 'event-card-2', $at), $at),
        );
        $this->assertSame([PaymentReportType::MethodUpdated, $customer.'|'.$id, 'Mastercard', '4444'], [$updated->type, $updated->providerReference, $updated->method?->brand, $updated->method?->lastFour]);
        $this->assertSame([PaymentReportType::MethodRemoved, $token], [$removed->type, $removed->providerReference]);
    }

    /**
     * A register's payment and a payout hand nothing to the core.
     */
    public function test_a_register_s_payment_and_a_payout_hand_nothing_to_the_core(): void
    {
        $at = new \DateTimeImmutable('@'.SquareHarness::START);
        $register = [...self::payment('PAYREGISTER'), 'application_details' => ['square_product' => 'SQUARE_POS', 'application_id' => RecordedSquare::REGISTER_APPLICATION_ID]];
        $plugin = $this->harness->plugin();

        $sale = $plugin->handle(SquareHarness::stored(SquareHarness::call(SquareHarness::notification('payment.created', 'payment', $register, 'event-sale', $at), $at)));
        $payout = $plugin->handle(SquareHarness::stored(SquareHarness::call(SquareHarness::notification('payout.paid', 'payout', ['id' => 'po_1', 'status' => 'PAID'], 'event-payout', $at), $at)));

        $this->assertInstanceOf(WebhookResult::class, $sale);
        $this->assertInstanceOf(WebhookResult::class, $payout);
        $this->assertSame([[], []], [$sale->reports, $payout->reports]);
    }

    /**
     * A failed payment of its own is reported with its reason.
     */
    public function test_a_failed_payment_of_its_own_is_reported_with_its_reason(): void
    {
        $at = new \DateTimeImmutable('@'.SquareHarness::START);
        $failed = [...self::payment('PAYDECLINED'), 'status' => 'FAILED', 'card_details' => ['status' => 'FAILED', 'errors' => [['category' => 'PAYMENT_METHOD_ERROR', 'code' => 'CARD_EXPIRED']]]];

        $report = self::reports($this->harness->plugin(), SquareHarness::call(SquareHarness::notification('payment.updated', 'payment', $failed, 'event-failed', $at), $at))[0];

        $this->assertSame([PaymentReportType::Charge, 'reference-of-PAYDECLINED', PaymentOutcome::Failed, 'payerMustAct'], [$report->type, $report->referenceId, $report->outcome, $report->failureReason?->value]);
    }

    /**
     * A payment of its own whose reference square kept only as its digest is reported without one.
     */
    public function test_a_payment_of_its_own_whose_reference_square_kept_only_as_its_digest_is_reported_without_one(): void
    {
        $at = new \DateTimeImmutable('@'.SquareHarness::START);
        $digested = [...self::payment('PAYDIGESTED'), 'reference_id' => SquareTerms::squareReference('charge-'.str_repeat('y', 60))];

        $report = self::reports($this->harness->plugin(), SquareHarness::call(SquareHarness::notification('payment.updated', 'payment', $digested, 'event-digest', $at), $at))[0];

        $this->assertSame([PaymentReportType::Charge, 'PAYDIGESTED', null, PaymentOutcome::Succeeded], [$report->type, $report->providerReference, $report->referenceId, $report->outcome], 'A digest is never taken for the system\'s own reference.');
    }

    /**
     * The plugin, with complete settings.
     */
    #[\Override]
    protected function receiver(): WebhookReceiver
    {
        return $this->harness->plugin();
    }

    /**
     * Square's notification that the record's payment was updated, signed with the subscription's key.
     *
     * @param  string  $record  The payment's id.
     * @param  string  $callId  Made into the event's id.
     * @param  \DateTimeImmutable  $at  When it arrives, a moment after Square made it.
     */
    #[\Override]
    protected function genuineCall(string $record, string $callId, \DateTimeImmutable $at): IncomingWebhook
    {
        return SquareHarness::call(SquareHarness::notification('payment.updated', 'payment', SquareHarness::withCardAsSent(self::payment($record)), 'event-'.$callId, $at->modify('-2 seconds')), $at);
    }

    /**
     * The same notification signed with a key that is not the subscription's.
     *
     * @param  string  $record  The payment's id.
     * @param  string  $callId  Made into the event's id.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function forgedCall(string $record, string $callId, \DateTimeImmutable $at): IncomingWebhook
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
    protected function staleCall(string $record, string $callId, \DateTimeImmutable $at): IncomingWebhook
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
    protected function tamperedCall(string $record, string $callId, \DateTimeImmutable $at): IncomingWebhook
    {
        $signed = $this->genuineCall($record, $callId, $at);
        $changed = SquareHarness::notification('payment.updated', 'payment', [...self::payment($record), 'amount_money' => ['amount' => 1, 'currency' => 'USD']], 'event-'.$callId, $at->modify('-2 seconds'));

        return new IncomingWebhook($changed, $signed->contentType, $signed->headers, $at);
    }

    /**
     * Square does not ask back, so no call goes unconfirmed.
     *
     * @param  string  $record  Unused.
     * @param  string  $callId  Unused.
     * @param  \DateTimeImmutable  $at  Unused.
     */
    #[\Override]
    protected function unconfirmedCall(string $record, string $callId, \DateTimeImmutable $at): ?IncomingWebhook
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
    protected function unsignedCall(string $record, string $callId, \DateTimeImmutable $at): ?IncomingWebhook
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
     * it could have is a call to Square that acts, or a change to what the plugin keeps; a read of the
     * payment a refund names changes nothing.
     *
     * @param  WebhookReceiver  $receiver  The receiver.
     */
    #[\Override]
    protected function effects(WebhookReceiver $receiver): string
    {
        $acting = array_filter($this->harness->square->requests(), static fn (Request $request): bool => $request->method() !== 'GET');

        return (string) json_encode([
            array_values(array_map(static fn (Request $request): string => $request->method().' '.$request->url(), $acting)),
            serialize($this->harness->cache),
        ]);
    }

    /**
     * A payment of the plugin's own, taken through a checkout as the member system takes one.
     *
     * @return string Square's id for it.
     */
    private function ownPayment(): string
    {
        $plugin = $this->harness->plugin();
        $reference = 'dues-'.PaymentInterfaceConformance::randomPart(random_bytes(8));
        $start = $plugin->createCheckout(new PaymentCheckoutRequest($reference, 'key-'.$reference, new Money(1800, 'USD'), false, 'Dues'));
        $this->assertInstanceOf(PaymentCheckout::class, $start);
        $made = $plugin->completeCheckout(new PaymentCheckoutCompletion($reference, 'key-'.$reference, new Money(1800, 'USD'), false, 'Dues', ['sourceId' => 'cnon:ok-'.bin2hex(random_bytes(4)), 'checkout' => $start->providerReference], $start->providerReference));
        $this->assertInstanceOf(PaymentCheckoutResult::class, $made);

        return (string) $made->charge?->providerReference;
    }

    /**
     * A card the plugin saved, as a checkout that charges nothing saves one.
     *
     * @return string The saved method's token.
     */
    private function savedCard(): string
    {
        $plugin = $this->harness->plugin();
        $reference = 'card-'.PaymentInterfaceConformance::randomPart(random_bytes(8));
        $start = $plugin->createCheckout(new PaymentCheckoutRequest($reference, 'key-'.$reference, new Money(0, 'USD'), true, 'Card'));
        $this->assertInstanceOf(PaymentCheckout::class, $start);
        $made = $plugin->completeCheckout(new PaymentCheckoutCompletion($reference, 'key-'.$reference, new Money(0, 'USD'), true, 'Card', ['sourceId' => 'cnon:ok-'.bin2hex(random_bytes(4)), 'checkout' => $start->providerReference], $start->providerReference));
        $this->assertInstanceOf(PaymentCheckoutResult::class, $made);
        $this->assertNotNull($made->savedMethod);

        return $made->savedMethod->token;
    }

    /**
     * The reports processing a call, or several in turn, answers.
     *
     * @param  WebhookReceiver  $plugin  The plugin.
     * @param  IncomingWebhook  ...$calls  The calls as they arrived.
     * @return list<PaymentReport>
     */
    private static function reports(WebhookReceiver $plugin, IncomingWebhook ...$calls): array
    {
        $reports = [];
        foreach ($calls as $call) {
            $processed = $plugin->handle(SquareHarness::stored($call));
            self::assertInstanceOf(WebhookResult::class, $processed);
            foreach ($processed->reports as $report) {
                self::assertInstanceOf(PaymentReport::class, $report);
                $reports[] = $report;
            }
        }

        return $reports;
    }

    /**
     * A payment of the plugin's own application, as Square's webhooks carry it.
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

    /**
     * The details of the card its genuine notification carries, which are never kept.
     *
     * @return list<string>
     */
    #[\Override]
    protected function neverKept(): array
    {
        return SquareHarness::neverKept();
    }

    /**
     * It has no call that is signed and still to be asked back.
     *
     * @param  string  $record  The record.
     * @param  string  $callId  The call's id.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function signedCallToAskBack(string $record, string $callId, \DateTimeImmutable $at): ?IncomingWebhook
    {
        return null;
    }

    /**
     * It asks nobody back.
     *
     * @param  string  $record  The record.
     * @param  string  $callId  The call's id.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function callNamingAnotherAddress(string $record, string $callId, \DateTimeImmutable $at): ?IncomingWebhook
    {
        return null;
    }

    /**
     * It asks its sender nothing about a call.
     *
     * @param  WebhookReceiver  $receiver  The receiver.
     * @return list<string>
     */
    #[\Override]
    protected function senderRequests(WebhookReceiver $receiver): array
    {
        return [];
    }

    /**
     * It asks nobody back.
     *
     * @return list<string>
     */
    #[\Override]
    protected function senderHosts(): array
    {
        return [];
    }

    /**
     * Its manifest keeps no header.
     *
     * @return list<string>
     */
    #[\Override]
    protected function keptHeaders(): array
    {
        return [];
    }

    /**
     * Its manifest declares no asking back, as Square signs every notification. A hook of the suite's,
     * which the suite declares.
     */
    #[\Override]
    protected function verifiesWithSender(): bool
    {
        $manifest = PluginManifest::read((string) file_get_contents(dirname(__DIR__).'/manifest.json'), 'Square');

        return in_array(WebhookReceiverAbility::VerifiesWithSender, $manifest->abilities, true);
    }

    /**
     * Never called, since it asks nobody back. A hook of the suite's, which the suite declares.
     *
     * @param  bool  $unreachable  Whether the sender cannot be reached, or answers 503.
     *
     * @throws \LogicException Always: Square is never asked back about a call.
     */
    #[\Override]
    protected function failSender(bool $unreachable): void
    {
        throw new \LogicException('Square signs every notification, so its sender is never asked back.');
    }

    /**
     * It has no call to be asked back, signed badly or not, so none: the suite's hook answers a call or
     * null, and this one answers null alone. A hook of the suite's, which the suite declares.
     *
     * @param  string  $record  The record.
     * @param  string  $callId  The call's id.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function badlySignedCallToAskBack(string $record, string $callId, \DateTimeImmutable $at): null
    {
        return null;
    }
}
