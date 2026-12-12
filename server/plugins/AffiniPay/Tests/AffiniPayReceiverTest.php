<?php

declare(strict_types=1);

namespace Plugins\AffiniPay\Tests;

use App\Contracts\Capabilities\IncomingWebhook;
use App\Contracts\Capabilities\PaymentCharge;
use App\Contracts\Capabilities\PaymentCheckoutResult;
use App\Contracts\Capabilities\PaymentRefund;
use App\Contracts\Capabilities\PaymentRefundRequest;
use App\Contracts\Capabilities\PaymentReport;
use App\Contracts\Capabilities\WebhookResult;
use App\Contracts\Capabilities\WebhookVerification;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\PaymentFailureReason;
use App\Enums\Integrations\PaymentOutcome;
use App\Enums\Integrations\PaymentReportType;
use App\Enums\Integrations\WebhookVerificationStatus;
use App\Support\Integrations\PaymentCardDigits;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use PHPUnit\Framework\TestCase;

/**
 * The gateway's events (its API reference, "Event Handling"; docs/design.md INT-9, INT-16, PAY-20, R351,
 * R363): each is signed by nothing, so it is stored unproven, keeping its id and type alone, and proven by
 * asking the gateway for it by its id; it is refused when the gateway has no such event or names it with
 * another type. Processing reads the event again and reports the gateway's copy, never the caller's. A
 * proven event about a charge or a refund the system made is answered as a report in the system's own
 * terms, under the system's reference the plugin put in the transaction, ordered by the charge it is
 * about; a card the account updater changed is answered with its new hints; any other event, and one
 * about a payment the system did not make, is taken and reports nothing.
 */
final class AffiniPayReceiverTest extends TestCase
{
    /** The plugin's world, fresh for each test. */
    private AffiniPayHarness $harness;

    /**
     * A fresh world.
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->harness = new AffiniPayHarness;
    }

    /**
     * A body that is no event is refused at the door.
     */
    public function test_a_body_that_is_no_event_is_refused_at_the_door(): void
    {
        $proof = $this->harness->plugin()->verify($this->harness->call(['type' => 'transaction.completed', 'data' => []]));

        $this->assertSame(WebhookVerificationStatus::Refused, $proof->status);
        $this->assertSame([], $this->harness->gateway->requests());
    }

    /**
     * An event is stored to be proven and named by the charge it is about.
     */
    public function test_an_event_is_stored_to_be_proven_and_named_by_the_charge_it_is_about(): void
    {
        $transaction = $this->charged('door-'.AffiniPayHarness::randomPart());
        $call = $this->harness->call($this->harness->gateway->recordEvent('evt_door', 'transaction.completed', $transaction));

        $proof = $this->harness->plugin()->verify($call);

        $this->assertSame([WebhookVerificationStatus::VerifyWithSender, $transaction['id']], [$proof->status, $proof->recordKey]);
        $this->assertNull($proof->eventId, 'An unproven call is named by nobody, so a forged one cannot take a real one\'s place.');
    }

    /**
     * An event the gateway does not have is refused when it is asked.
     */
    public function test_an_event_the_gateway_does_not_have_is_refused_when_it_is_asked(): void
    {
        $transaction = $this->charged('forged-'.AffiniPayHarness::randomPart());

        $proof = $this->harness->plugin()->verifyWithSender(AffiniPayHarness::stored($this->harness->call(['id' => 'evt_forged', 'type' => 'transaction.completed', 'created' => '1800000000', 'data' => $transaction])));

        $this->assertInstanceOf(WebhookVerification::class, $proof);
        $this->assertSame(WebhookVerificationStatus::Refused, $proof->status);
        $this->assertCount(1, $this->harness->gateway->requestsTo('GET', '/v1/events/evt_forged'));
    }

    /**
     * Of a call only its event's id and type are kept, and it is reported from the gateway's copy alone.
     */
    public function test_of_a_call_only_its_event_s_id_and_type_are_kept_and_it_is_reported_from_the_gateway_s_copy_alone(): void
    {
        $reference = 'changed-'.AffiniPayHarness::randomPart();
        $transaction = $this->charged($reference);
        $event = $this->harness->gateway->recordEvent('evt_changed', 'transaction.completed', AffiniPayHarness::withMethodAsSent($transaction));
        $forged = $this->harness->call([...$event, 'created' => '2001-01-01T00:00:00.000Z', 'data' => [...$event['data'], 'amount' => 1, 'status' => 'FAILED', 'data' => ['systemReference' => 'another-reference']]]);

        $kept = $this->harness->plugin()->redact($forged);
        $proof = $this->harness->plugin()->verifyWithSender(AffiniPayHarness::stored($forged));
        $before = count($this->harness->gateway->requestsTo('GET', '/v1/events/evt_changed'));
        $report = $this->onlyReport($this->harness->plugin()->handle(AffiniPayHarness::stored($forged)));

        $this->assertSame('{"id":"evt_changed","type":"transaction.completed"}', $kept, 'Nothing of a call but its event\'s id and type is kept (R351).');
        $this->assertInstanceOf(WebhookVerification::class, $proof);
        $this->assertSame([WebhookVerificationStatus::Verified, $transaction['id'], 'evt_changed'], [$proof->status, $proof->recordKey, $proof->eventId]);
        $this->assertSame($before + 1, count($this->harness->gateway->requestsTo('GET', '/v1/events/evt_changed')), 'Processing reads the event from the gateway again.');
        $this->assertSame([PaymentReportType::Charge, $reference, $transaction['id'], PaymentOutcome::Succeeded, 1800], [$report->type, $report->referenceId, $report->providerReference, $report->outcome, $report->amount?->amount], 'What is reported is the gateway\'s copy, never what the caller wrote.');
    }

    /**
     * A call that names an event the gateway holds with another type is refused.
     */
    public function test_a_call_that_names_an_event_the_gateway_holds_with_another_type_is_refused(): void
    {
        $transaction = $this->charged('retyped-'.AffiniPayHarness::randomPart());
        $event = $this->harness->gateway->recordEvent('evt_retyped', 'transaction.completed', $transaction);

        $proof = $this->harness->plugin()->verifyWithSender(AffiniPayHarness::stored($this->harness->call([...$event, 'type' => 'transaction.voided'])));

        $this->assertInstanceOf(WebhookVerification::class, $proof);
        $this->assertSame(WebhookVerificationStatus::Refused, $proof->status);
    }

    /**
     * A 404 that is not the gateway's own leaves the event to be asked again and never refuses it.
     */
    public function test_a_404_that_is_not_the_gateway_s_own_leaves_the_event_to_be_asked_again_and_never_refuses_it(): void
    {
        $transaction = $this->charged('edge-'.AffiniPayHarness::randomPart());
        $call = AffiniPayHarness::stored($this->harness->call($this->harness->gateway->recordEvent('evt_edge', 'transaction.completed', $transaction)));
        $this->harness->gateway->failNext('GET /v1/events/*', 404, null);

        $atEdge = $this->harness->plugin()->verifyWithSender($call);
        $this->harness->gateway->failNext('GET /v1/events/*', 404, null);
        $processed = $this->harness->plugin()->handle($call);
        $again = $this->harness->plugin()->verifyWithSender($call);

        $this->assertInstanceOf(Refusal::class, $atEdge, 'A 404 an edge or a proxy gave says nothing of the event, so the call is never refused for it.');
        $this->assertSame(RefusalCode::Unavailable, $atEdge->code);
        $this->assertInstanceOf(Refusal::class, $processed, 'A read that fails while processing is unavailable, and the call is tried again.');
        $this->assertSame(RefusalCode::Unavailable, $processed->code);
        $this->assertInstanceOf(WebhookVerification::class, $again);
        $this->assertSame(WebhookVerificationStatus::Verified, $again->status);
    }

    /**
     * A body that cannot be kept is refused at the door or kept as its id and type alone, and faults nothing.
     */
    public function test_a_body_that_cannot_be_kept_is_refused_at_the_door_or_kept_as_its_id_and_type_alone_and_faults_nothing(): void
    {
        $plugin = $this->harness->plugin();
        $cardLikeRecord = $this->harness->call(['id' => 'evt_cardlike', 'type' => 'transaction.completed', 'data' => ['id' => '4242424242424242', 'type' => 'CHARGE']]);
        $tooLarge = new IncomingWebhook('{"id":"evt_too_large","type":"transaction.completed","data":{"id":"txn_toolarge1","type":"CHARGE","amount":1e999}}', 'application/json', [], $this->harness->clock->now());
        $cardLikeId = $this->harness->call(['id' => '4242424242424242', 'type' => 'transaction.completed', 'data' => ['id' => 'txn_cardlike1', 'type' => 'CHARGE']]);

        foreach ([$cardLikeRecord, $tooLarge] as $call) {
            $proof = $plugin->verify($call);
            $kept = $plugin->redact($call);

            $this->assertSame(WebhookVerificationStatus::VerifyWithSender, $proof->status);
            $this->assertFalse(PaymentCardDigits::otherText()->holds($kept), 'What is kept never fails the card check, so the plugin is never faulted for a stranger\'s body.');
            $this->assertSame(['id', 'type'], array_keys((array) json_decode($kept, true)));
        }
        $this->assertSame(WebhookVerificationStatus::Refused, $plugin->verify($cardLikeId)->status, 'An event\'s id that reads as a card\'s number is refused at the door, and counted against its address.');
        $this->assertSame([], $this->harness->gateway->requests(), 'The door asks the gateway nothing.');
    }

    /**
     * An id, a type or a record that ends in a newline is refused at the door and asks the gateway nothing.
     */
    public function test_an_id_a_type_or_a_record_that_ends_in_a_newline_is_refused_at_the_door_and_asks_the_gateway_nothing(): void
    {
        $plugin = $this->harness->plugin();
        $event = ['id' => 'evt_newline', 'type' => 'transaction.completed', 'data' => ['id' => 'txn_newline1', 'type' => 'CHARGE']];

        foreach ([['id' => "evt_newline\n"], ['type' => "transaction.completed\n"], ['data' => ['id' => "txn_newline1\n", 'type' => 'CHARGE']]] as $change) {
            $proof = $plugin->verify($this->harness->call([...$event, ...$change]));

            $this->assertSame(WebhookVerificationStatus::Refused, $proof->status);
        }
        $this->assertSame(WebhookVerificationStatus::VerifyWithSender, $plugin->verify($this->harness->call($event))->status);
        $this->assertSame([], $this->harness->gateway->requests());
    }

    /**
     * An event is asked of the one fixed address whatever the call says.
     */
    public function test_an_event_is_asked_of_the_one_fixed_address_whatever_the_call_says(): void
    {
        $transaction = $this->charged('address-'.AffiniPayHarness::randomPart());
        $event = [...$this->harness->gateway->recordEvent('evt_address', 'transaction.completed', $transaction), 'url' => 'https://elsewhere.example.org/v1/events/evt_address'];

        $this->harness->plugin()->verifyWithSender(AffiniPayHarness::stored($this->harness->call($event)));

        $asked = $this->harness->gateway->requests();
        $this->assertSame('https://api.8am.com/v1/events/evt_address', $asked[count($asked) - 1]->url());
    }

    /**
     * A gateway that cannot be asked leaves the event to be asked again.
     */
    public function test_a_gateway_that_cannot_be_asked_leaves_the_event_to_be_asked_again(): void
    {
        $transaction = $this->charged('later-'.AffiniPayHarness::randomPart());
        $call = AffiniPayHarness::stored($this->harness->call($this->harness->gateway->recordEvent('evt_later', 'transaction.completed', $transaction)));
        $this->harness->gateway->failing = true;

        $proof = $this->harness->plugin()->verifyWithSender($call);

        $this->assertInstanceOf(Refusal::class, $proof);
        $this->assertSame(RefusalCode::Unavailable, $proof->code);
    }

    /**
     * A declined charge is answered as failed with its reason and the system's reference.
     */
    public function test_a_declined_charge_is_handed_as_failed_with_its_reason_and_the_system_s_reference(): void
    {
        $reference = 'declined-'.AffiniPayHarness::randomPart();
        $this->harness->complete($reference, 1800, false, $this->harness->gateway->issueToken(PaymentOutcome::Failed, PaymentFailureReason::PayerMustAct));
        $transaction = $this->harness->gateway->transactionBySource($reference);
        $this->assertNotNull($transaction);
        $call = AffiniPayHarness::stored($this->harness->call($this->harness->gateway->recordEvent('evt_failed', 'transaction.failed', $transaction)));

        $report = $this->onlyReport($this->harness->plugin()->handle($call));

        $this->assertSame([PaymentReportType::Charge, $reference, $transaction['id'], PaymentOutcome::Failed, PaymentFailureReason::PayerMustAct, 1800], [$report->type, $report->referenceId, $report->providerReference, $report->outcome, $report->failureReason, $report->amount?->amount]);
    }

    /**
     * A refund is answered with its charge and is ordered by that charge.
     */
    public function test_a_refund_is_handed_with_its_charge_and_is_ordered_by_that_charge(): void
    {
        $chargeReference = 'refunded-'.AffiniPayHarness::randomPart();
        $charge = $this->charged($chargeReference);
        $refundReference = 'refund-'.AffiniPayHarness::randomPart();
        $refund = $this->harness->plugin()->refund(new PaymentRefundRequest($refundReference, 'key-'.$refundReference, $chargeReference, (string) $charge['id'], new Money(500, 'USD'), new Money(1800, 'USD')));
        $this->assertInstanceOf(PaymentRefund::class, $refund);
        $transaction = $this->harness->gateway->transactionBySource($refundReference);
        $this->assertNotNull($transaction);
        $call = $this->harness->call($this->harness->gateway->recordEvent('evt_refund', 'transaction.completed', $transaction));

        $proof = $this->harness->plugin()->verify($call);
        $report = $this->onlyReport($this->harness->plugin()->handle(AffiniPayHarness::stored($call)));

        $this->assertSame($charge['id'], $proof->recordKey);
        $this->assertSame([PaymentReportType::Refund, $refundReference, $charge['id'], PaymentOutcome::Succeeded, 500], [$report->type, $report->referenceId, $report->chargeProviderReference, $report->outcome, $report->amount?->amount]);
    }

    /**
     * A refund made in the dashboard is proven and reported with no reference of the system's.
     */
    public function test_a_refund_made_in_the_dashboard_is_proven_and_reported_with_no_reference_of_the_system_s(): void
    {
        $charge = $this->charged('dashboard-'.AffiniPayHarness::randomPart());
        $refund = $this->harness->gateway->madeElsewhere('REFUND', 500, ['charge_id' => $charge['id']]);
        $call = AffiniPayHarness::stored($this->harness->call($this->harness->gateway->recordEvent('evt_dashboard', 'transaction.completed', $refund)));

        $proof = $this->harness->plugin()->verifyWithSender($call);
        $report = $this->onlyReport($this->harness->plugin()->handle($call));

        $this->assertInstanceOf(WebhookVerification::class, $proof);
        $this->assertSame([WebhookVerificationStatus::Verified, $charge['id']], [$proof->status, $proof->recordKey], 'A genuine refund the system did not make is never refused as forged.');
        $this->assertSame([PaymentReportType::Refund, null, $refund['id'], $charge['id'], PaymentOutcome::Succeeded, 500], [$report->type, $report->referenceId, $report->providerReference, $report->chargeProviderReference, $report->outcome, $report->amount?->amount]);
    }

    /**
     * A charge another application made is proven and reports nothing.
     */
    public function test_a_charge_another_application_made_is_proven_and_reports_nothing(): void
    {
        $charge = $this->harness->gateway->madeElsewhere('CHARGE', 4200, ['data' => ['invoice' => 'INV-7']]);
        $call = AffiniPayHarness::stored($this->harness->call($this->harness->gateway->recordEvent('evt_elsewhere', 'transaction.completed', $charge)));

        $proof = $this->harness->plugin()->verifyWithSender($call);
        $processed = $this->harness->plugin()->handle($call);

        $this->assertInstanceOf(WebhookVerification::class, $proof);
        $this->assertSame(WebhookVerificationStatus::Verified, $proof->status, 'A genuine event about another application\'s charge is never refused as forged.');
        $this->assertInstanceOf(WebhookResult::class, $processed);
        $this->assertSame([], $processed->reports, 'Only what is about a payment the system made is reported (R363).');
    }

    /**
     * A refund of another application's charge reports nothing.
     */
    public function test_a_refund_of_another_application_s_charge_reports_nothing(): void
    {
        $charge = $this->harness->gateway->madeElsewhere('CHARGE', 4200);
        $refund = $this->harness->gateway->madeElsewhere('REFUND', 4200, ['charge_id' => $charge['id']]);
        $call = AffiniPayHarness::stored($this->harness->call($this->harness->gateway->recordEvent('evt_elsewhere_refund', 'transaction.completed', $refund)));

        $processed = $this->harness->plugin()->handle($call);

        $this->assertInstanceOf(WebhookResult::class, $processed);
        $this->assertSame([], $processed->reports);
        $this->assertCount(1, $this->harness->gateway->requestsTo('GET', '/v1/transactions/'.$charge['id']), 'Whether the charge is the system\'s is read from the gateway.');
    }

    /**
     * A hold never taken is no charge and reports nothing.
     */
    public function test_a_hold_never_taken_is_no_charge_and_reports_nothing(): void
    {
        $reference = 'hold-'.AffiniPayHarness::randomPart();
        foreach (['AUTHORIZED', 'VOIDED'] as $status) {
            $hold = [...$this->harness->gateway->madeElsewhere('CHARGE', 1800), 'status' => $status, 'auto_capture' => false, 'data' => ['systemReference' => $reference]];
            $call = AffiniPayHarness::stored($this->harness->call($this->harness->gateway->recordEvent('evt_hold_'.strtolower($status), 'transaction.authorized', $hold)));

            $processed = $this->harness->plugin()->handle($call);

            $this->assertInstanceOf(WebhookResult::class, $processed);
            $this->assertSame([], $processed->reports, "A hold {$status} was never taken, so it is never a charge that succeeded.");
        }
    }

    /**
     * An event about another application's charge in a status the reference does not give is proven and reports nothing.
     */
    public function test_an_event_about_another_application_s_charge_in_a_status_the_reference_does_not_give_is_proven_and_reports_nothing(): void
    {
        $charge = $this->harness->gateway->madeElsewhere('CHARGE', 4200, ['status' => 'REVIEWING']);
        $call = AffiniPayHarness::stored($this->harness->call($this->harness->gateway->recordEvent('evt_unknown_status', 'transaction.updated', $charge)));

        $proof = $this->harness->plugin()->verifyWithSender($call);
        $processed = $this->harness->plugin()->handle($call);

        $this->assertInstanceOf(WebhookVerification::class, $proof);
        $this->assertSame(WebhookVerificationStatus::Verified, $proof->status);
        $this->assertInstanceOf(WebhookResult::class, $processed);
        $this->assertSame([], $processed->reports);
    }

    /**
     * A call that differs from the gateway's copy in its time alone is proven and reported at the gateway's time.
     */
    public function test_a_call_that_differs_from_the_gateway_s_copy_in_its_time_alone_is_proven_and_reported_at_the_gateway_s_time(): void
    {
        $saved = $this->harness->complete('timed-card-'.AffiniPayHarness::randomPart(), 0, true, $this->harness->gateway->issueToken());
        $this->assertInstanceOf(PaymentCheckoutResult::class, $saved);
        $this->assertNotNull($saved->savedMethod);
        $card = $this->harness->gateway->changeCard($saved->savedMethod->token, ['exp_year' => (int) $this->harness->clock->now()->format('Y') + 6]);
        $event = $this->harness->gateway->recordEvent('evt_timed', 'payment_method.updated', $card);
        $later = $this->harness->call([...$event, 'created' => $this->harness->clock->now()->modify('+30 days')->format('Y-m-d\TH:i:s.v\Z')]);
        $made = $this->harness->clock->now()->getTimestamp();
        $this->harness->clock->advance(3600);

        $proof = $this->harness->plugin()->verifyWithSender(AffiniPayHarness::stored($later));
        $report = $this->onlyReport($this->harness->plugin()->handle(AffiniPayHarness::stored($later)));

        $this->assertInstanceOf(WebhookVerification::class, $proof);
        $this->assertSame(WebhookVerificationStatus::Verified, $proof->status);
        $this->assertSame($made, $report->at->getTimestamp(), 'The caller\'s time is never kept: the update is reported at the gateway\'s.');
    }

    /**
     * A charge voided at the gateway after it was taken is reported as given back in full.
     */
    public function test_a_charge_voided_at_the_gateway_after_it_was_taken_is_reported_as_given_back_in_full(): void
    {
        $reference = 'voided-'.AffiniPayHarness::randomPart();
        $charge = $this->charged($reference);
        $this->harness->clock->advance(600);
        $this->harness->gateway->change((string) $charge['id'], ['status' => 'VOIDED']);
        $voided = $this->harness->gateway->transactionBySource($reference);
        $this->assertNotNull($voided);
        $call = AffiniPayHarness::stored($this->harness->call($this->harness->gateway->recordEvent('evt_voided', 'transaction.voided', $voided)));

        $proof = $this->harness->plugin()->verifyWithSender($call);
        $report = $this->onlyReport($this->harness->plugin()->handle($call));
        $read = $this->harness->plugin()->getCharge($reference);

        $this->assertInstanceOf(WebhookVerification::class, $proof);
        $this->assertSame([WebhookVerificationStatus::Verified, $charge['id']], [$proof->status, $proof->recordKey]);
        $this->assertSame([PaymentReportType::Refund, null, $charge['id'], PaymentOutcome::Succeeded, null, 1800], [$report->type, $report->referenceId, $report->chargeProviderReference, $report->outcome, $report->failureReason, $report->amount?->amount], 'A void of a charge taken gives it back in full, and is never a failure to be retried.');
        $this->assertEquals($this->harness->clock->now(), $report->at);
        $this->assertNotSame($charge['id'], $report->providerReference);
        $this->assertInstanceOf(PaymentCharge::class, $read);
        $this->assertSame([PaymentOutcome::Succeeded, null], [$read->outcome, $read->failureReason], 'The charge was taken; what was given back is the refund the event reports.');
    }

    /**
     * A charge voided after part of it was refunded is reported as giving back what was left.
     */
    public function test_a_charge_voided_after_part_of_it_was_refunded_is_reported_as_giving_back_what_was_left(): void
    {
        $reference = 'part-voided-'.AffiniPayHarness::randomPart();
        $charge = $this->charged($reference);
        $refund = $this->harness->plugin()->refund(new PaymentRefundRequest('refund-'.$reference, 'key-refund-'.$reference, $reference, (string) $charge['id'], new Money(500, 'USD'), new Money(1800, 'USD')));
        $this->assertInstanceOf(PaymentRefund::class, $refund);
        $this->harness->gateway->change((string) $charge['id'], ['status' => 'VOIDED']);
        $voided = $this->harness->gateway->transactionBySource($reference);
        $this->assertNotNull($voided);
        $call = $this->harness->call($this->harness->gateway->recordEvent('evt_part_voided', 'transaction.voided', AffiniPayHarness::withMethodAsSent($voided)));

        $report = $this->onlyReport($this->harness->plugin()->handle(AffiniPayHarness::stored($call)));

        $this->assertSame([PaymentReportType::Refund, $charge['id'], PaymentOutcome::Succeeded, 1300], [$report->type, $report->chargeProviderReference, $report->outcome, $report->amount?->amount], 'A void gives back what was left of the charge, never the whole on top of the refund already given.');
    }

    /**
     * A card the account updater changed is answered with its new hints.
     */
    public function test_a_card_the_account_updater_changed_is_handed_with_its_new_hints(): void
    {
        $saved = $this->harness->complete('saved-card-'.AffiniPayHarness::randomPart(), 0, true, $this->harness->gateway->issueToken());
        $this->assertInstanceOf(PaymentCheckoutResult::class, $saved);
        $this->assertNotNull($saved->savedMethod);
        $year = (int) $this->harness->clock->now()->format('Y') + 5;
        $card = $this->harness->gateway->changeCard($saved->savedMethod->token, ['number' => '************1881', 'exp_month' => 3, 'exp_year' => $year]);
        $call = $this->harness->call($this->harness->gateway->recordEvent('evt_card', 'payment_method.updated', $card));

        $proof = $this->harness->plugin()->verifyWithSender(AffiniPayHarness::stored($call));
        $report = $this->onlyReport($this->harness->plugin()->handle(AffiniPayHarness::stored($call)));

        $this->assertInstanceOf(WebhookVerification::class, $proof);
        $this->assertSame([WebhookVerificationStatus::Verified, $saved->savedMethod->token], [$proof->status, $proof->recordKey]);
        $this->assertSame([PaymentReportType::MethodUpdated, $saved->savedMethod->token, '1881', 3, $year], [$report->type, $report->providerReference, $report->method?->lastFour, $report->method?->expiryMonth, $report->method?->expiryYear]);
    }

    /**
     * An event that reports nothing is taken and answers no report.
     */
    public function test_an_event_that_reports_nothing_is_taken_and_answers_no_report(): void
    {
        $call = $this->harness->call($this->harness->gateway->recordEvent('evt_recurring', 'recurring_charge.created', ['id' => 'rc_1aB2', 'status' => 'ACTIVE']));

        $processed = $this->harness->plugin()->handle(AffiniPayHarness::stored($call));

        $this->assertInstanceOf(WebhookResult::class, $processed);
        $this->assertSame([], $processed->reports);
    }

    /**
     * Nothing of a call or the key reaches the log.
     */
    public function test_nothing_of_a_call_or_the_key_reaches_the_log(): void
    {
        $transaction = $this->charged('logged-'.AffiniPayHarness::randomPart());
        $call = AffiniPayHarness::stored($this->harness->call($this->harness->gateway->recordEvent('evt_logged', 'transaction.completed', $transaction)));
        $plugin = $this->harness->plugin();
        $plugin->verifyWithSender($call);
        $plugin->handle($call);
        $this->harness->gateway->failing = true;
        $plugin->verifyWithSender($call);

        $logged = (string) json_encode($this->harness->log->entries());
        foreach ([RecordedGateway::SECRET_KEY, (string) $transaction['id'], 'evt_logged'] as $secret) {
            $this->assertStringNotContainsString($secret, $logged);
        }
    }

    /**
     * A charge the gateway took for a checkout, as it holds the transaction.
     *
     * @param  string  $reference  The system's own id for it.
     * @return array<string, mixed>
     */
    private function charged(string $reference): array
    {
        $this->assertInstanceOf(PaymentCheckoutResult::class, $this->harness->complete($reference, 1800, false, $this->harness->gateway->issueToken()));
        $transaction = $this->harness->gateway->transactionBySource($reference);
        $this->assertNotNull($transaction);

        return $transaction;
    }

    /**
     * The one report a processed call answers.
     *
     * @param  WebhookResult|Refusal  $processed  What processing answered, which must be a processed call.
     */
    private function onlyReport(WebhookResult|Refusal $processed): PaymentReport
    {
        $this->assertInstanceOf(WebhookResult::class, $processed);
        $this->assertCount(1, $processed->reports);
        $report = $processed->reports[0];
        $this->assertInstanceOf(PaymentReport::class, $report);

        return $report;
    }
}
