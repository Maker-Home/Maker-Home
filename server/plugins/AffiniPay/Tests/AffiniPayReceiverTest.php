<?php

declare(strict_types=1);

namespace Plugins\AffiniPay\Tests;

use App\Contracts\Capabilities\CallProof;
use App\Contracts\Capabilities\PaymentCharge;
use App\Contracts\Capabilities\PaymentCheckoutOutcome;
use App\Contracts\Capabilities\PaymentRefund;
use App\Contracts\Capabilities\PaymentRefundRequest;
use App\Contracts\Capabilities\PaymentReport;
use App\Contracts\Capabilities\ProcessedCall;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\CallProofVerdict;
use App\Enums\Integrations\PaymentFailureReason;
use App\Enums\Integrations\PaymentOutcome;
use App\Enums\Integrations\PaymentReportKind;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use PHPUnit\Framework\TestCase;

/**
 * The gateway's events (its API reference, "Event Handling"; docs/design.md INT-9, INT-16, PAY-20): each
 * is signed by nothing, so it is stored unproven and proven by asking the gateway for it by its id, and
 * refused when the gateway has no such event or the call says something other than the gateway's copy.
 * A proven event about a charge or a refund is answered as a report in the system's own terms, under the
 * system's reference the plugin put in the transaction, ordered by the charge it is about; a card the
 * account updater changed is answered with its new hints; any other event is taken and reports nothing.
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
        $proof = $this->harness->plugin()->prove($this->harness->call(['type' => 'transaction.completed', 'data' => []]));

        $this->assertSame(CallProofVerdict::Refused, $proof->verdict);
        $this->assertSame([], $this->harness->gateway->requests());
    }

    /**
     * An event is stored to be proven and named by the charge it is about.
     */
    public function test_an_event_is_stored_to_be_proven_and_named_by_the_charge_it_is_about(): void
    {
        $transaction = $this->charged('door-'.bin2hex(random_bytes(8)));
        $call = $this->harness->call($this->harness->gateway->recordEvent('evt_door', 'transaction.completed', $transaction));

        $proof = $this->harness->plugin()->prove($call);

        $this->assertSame([CallProofVerdict::AskBack, $transaction['id']], [$proof->verdict, $proof->recordKey]);
        $this->assertNull($proof->senderCallId, 'An unproven call is named by nobody, so a forged one cannot take a real one\'s place.');
    }

    /**
     * An event the gateway does not have is refused when it is asked.
     */
    public function test_an_event_the_gateway_does_not_have_is_refused_when_it_is_asked(): void
    {
        $transaction = $this->charged('forged-'.bin2hex(random_bytes(8)));

        $proof = $this->harness->plugin()->askBack(AffiniPayHarness::stored($this->harness->call(['id' => 'evt_forged', 'type' => 'transaction.completed', 'created' => '1800000000', 'data' => $transaction])));

        $this->assertInstanceOf(CallProof::class, $proof);
        $this->assertSame(CallProofVerdict::Refused, $proof->verdict);
        $this->assertCount(1, $this->harness->gateway->requestsTo('GET', '/v1/events/evt_forged'));
    }

    /**
     * A call that says other than the gateway's copy of its event is refused.
     */
    public function test_a_call_that_says_other_than_the_gateway_s_copy_of_its_event_is_refused(): void
    {
        $transaction = $this->charged('changed-'.bin2hex(random_bytes(8)));
        $event = $this->harness->gateway->recordEvent('evt_changed', 'transaction.completed', $transaction);
        $forged = [...$event, 'data' => [...$transaction, 'amount' => 1]];

        $proof = $this->harness->plugin()->askBack(AffiniPayHarness::stored($this->harness->call($forged)));
        $genuine = $this->harness->plugin()->askBack(AffiniPayHarness::stored($this->harness->call($event)));

        $this->assertInstanceOf(CallProof::class, $proof);
        $this->assertSame(CallProofVerdict::Refused, $proof->verdict);
        $this->assertInstanceOf(CallProof::class, $genuine);
        $this->assertSame([CallProofVerdict::Proven, 'evt_changed'], [$genuine->verdict, $genuine->senderCallId]);
    }

    /**
     * An event is asked of the one fixed address whatever the call says.
     */
    public function test_an_event_is_asked_of_the_one_fixed_address_whatever_the_call_says(): void
    {
        $transaction = $this->charged('address-'.bin2hex(random_bytes(8)));
        $event = [...$this->harness->gateway->recordEvent('evt_address', 'transaction.completed', $transaction), 'url' => 'https://elsewhere.example.org/v1/events/evt_address'];

        $this->harness->plugin()->askBack(AffiniPayHarness::stored($this->harness->call($event)));

        $asked = $this->harness->gateway->requests();
        $this->assertSame('https://api.8am.com/v1/events/evt_address', $asked[count($asked) - 1]->url());
    }

    /**
     * A gateway that cannot be asked leaves the event to be asked again.
     */
    public function test_a_gateway_that_cannot_be_asked_leaves_the_event_to_be_asked_again(): void
    {
        $transaction = $this->charged('later-'.bin2hex(random_bytes(8)));
        $call = AffiniPayHarness::stored($this->harness->call($this->harness->gateway->recordEvent('evt_later', 'transaction.completed', $transaction)));
        $this->harness->gateway->failing = true;

        $proof = $this->harness->plugin()->askBack($call);

        $this->assertInstanceOf(Refusal::class, $proof);
        $this->assertSame(RefusalCode::Unavailable, $proof->code);
    }

    /**
     * A declined charge is answered as failed with its reason and the system's reference.
     */
    public function test_a_declined_charge_is_handed_as_failed_with_its_reason_and_the_system_s_reference(): void
    {
        $reference = 'declined-'.bin2hex(random_bytes(8));
        $this->harness->complete($reference, 1800, false, $this->harness->gateway->issueToken(PaymentOutcome::Failed, PaymentFailureReason::PayerMustAct));
        $transaction = $this->harness->gateway->transactionBySource($reference);
        $this->assertNotNull($transaction);
        $call = AffiniPayHarness::stored($this->harness->call($this->harness->gateway->recordEvent('evt_failed', 'transaction.failed', $transaction)));

        $report = $this->onlyReport($this->harness->plugin()->process($call));

        $this->assertSame([PaymentReportKind::Charge, $reference, $transaction['id'], PaymentOutcome::Failed, PaymentFailureReason::PayerMustAct, 1800], [$report->kind, $report->reference, $report->companyReference, $report->outcome, $report->failureReason, $report->amount?->amount]);
    }

    /**
     * A refund is answered with its charge and is ordered by that charge.
     */
    public function test_a_refund_is_handed_with_its_charge_and_is_ordered_by_that_charge(): void
    {
        $chargeReference = 'refunded-'.bin2hex(random_bytes(8));
        $charge = $this->charged($chargeReference);
        $refundReference = 'refund-'.bin2hex(random_bytes(8));
        $refund = $this->harness->plugin()->refund(new PaymentRefundRequest($refundReference, 'key-'.$refundReference, $chargeReference, (string) $charge['id'], new Money(500, 'USD'), new Money(1800, 'USD')));
        $this->assertInstanceOf(PaymentRefund::class, $refund);
        $transaction = $this->harness->gateway->transactionBySource($refundReference);
        $this->assertNotNull($transaction);
        $call = $this->harness->call($this->harness->gateway->recordEvent('evt_refund', 'transaction.completed', $transaction));

        $proof = $this->harness->plugin()->prove($call);
        $report = $this->onlyReport($this->harness->plugin()->process(AffiniPayHarness::stored($call)));

        $this->assertSame($charge['id'], $proof->recordKey);
        $this->assertSame([PaymentReportKind::Refund, $refundReference, $charge['id'], PaymentOutcome::Succeeded, 500], [$report->kind, $report->reference, $report->chargeCompanyReference, $report->outcome, $report->amount?->amount]);
    }

    /**
     * A refund made in the dashboard is proven and reported with no reference of the system's.
     */
    public function test_a_refund_made_in_the_dashboard_is_proven_and_reported_with_no_reference_of_the_system_s(): void
    {
        $charge = $this->charged('dashboard-'.bin2hex(random_bytes(8)));
        $refund = $this->harness->gateway->madeElsewhere('REFUND', 500, ['charge_id' => $charge['id']]);
        $call = AffiniPayHarness::stored($this->harness->call($this->harness->gateway->recordEvent('evt_dashboard', 'transaction.completed', $refund)));

        $proof = $this->harness->plugin()->askBack($call);
        $report = $this->onlyReport($this->harness->plugin()->process($call));

        $this->assertInstanceOf(CallProof::class, $proof);
        $this->assertSame([CallProofVerdict::Proven, $charge['id']], [$proof->verdict, $proof->recordKey], 'A genuine refund the system did not make is never refused as forged.');
        $this->assertSame([PaymentReportKind::Refund, null, $refund['id'], $charge['id'], PaymentOutcome::Succeeded, 500], [$report->kind, $report->reference, $report->companyReference, $report->chargeCompanyReference, $report->outcome, $report->amount?->amount]);
    }

    /**
     * A charge another application made is proven and reported with no reference of the system's.
     */
    public function test_a_charge_another_application_made_is_proven_and_reported_with_no_reference_of_the_system_s(): void
    {
        $charge = $this->harness->gateway->madeElsewhere('CHARGE', 4200, ['data' => ['invoice' => 'INV-7']]);
        $call = AffiniPayHarness::stored($this->harness->call($this->harness->gateway->recordEvent('evt_elsewhere', 'transaction.completed', $charge)));

        $proof = $this->harness->plugin()->askBack($call);
        $report = $this->onlyReport($this->harness->plugin()->process($call));

        $this->assertInstanceOf(CallProof::class, $proof);
        $this->assertSame(CallProofVerdict::Proven, $proof->verdict);
        $this->assertSame([PaymentReportKind::Charge, null, $charge['id'], PaymentOutcome::Succeeded, 4200], [$report->kind, $report->reference, $report->companyReference, $report->outcome, $report->amount?->amount]);
    }

    /**
     * An event that says what the gateway's copy says is proven even when it cannot be translated.
     */
    public function test_an_event_that_says_what_the_gateway_s_copy_says_is_proven_even_when_it_cannot_be_translated(): void
    {
        $charge = $this->harness->gateway->madeElsewhere('CHARGE', 4200, ['status' => 'REVIEWING']);
        $event = $this->harness->gateway->recordEvent('evt_unknown_status', 'transaction.updated', $charge);

        $genuine = $this->harness->plugin()->askBack(AffiniPayHarness::stored($this->harness->call($event)));
        $changed = $this->harness->plugin()->askBack(AffiniPayHarness::stored($this->harness->call([...$event, 'data' => [...$charge, 'amount' => 1]])));

        $this->assertInstanceOf(CallProof::class, $genuine);
        $this->assertSame(CallProofVerdict::Proven, $genuine->verdict);
        $this->assertInstanceOf(CallProof::class, $changed);
        $this->assertSame(CallProofVerdict::Refused, $changed->verdict);
    }

    /**
     * A refund's id that only reads as the same number as the gateway's copy is refused.
     */
    public function test_a_refund_s_id_that_only_reads_as_the_same_number_as_the_gateway_s_copy_is_refused(): void
    {
        $charge = $this->charged('loose-'.bin2hex(random_bytes(8)));
        $refund = [...$this->harness->gateway->madeElsewhere('REFUND', 500, ['charge_id' => $charge['id']]), 'id' => '1000'];
        $event = $this->harness->gateway->recordEvent('evt_loose', 'transaction.completed', $refund);

        $proof = $this->harness->plugin()->askBack(AffiniPayHarness::stored($this->harness->call([...$event, 'data' => [...$refund, 'id' => '1e3']])));

        $this->assertInstanceOf(CallProof::class, $proof);
        $this->assertSame(CallProofVerdict::Refused, $proof->verdict, 'The call and the gateway\'s copy are compared as they are written, and 1e3 is not 1000.');
    }

    /**
     * A charge voided at the gateway after it was taken is reported as given back in full.
     */
    public function test_a_charge_voided_at_the_gateway_after_it_was_taken_is_reported_as_given_back_in_full(): void
    {
        $reference = 'voided-'.bin2hex(random_bytes(8));
        $charge = $this->charged($reference);
        $this->harness->clock->advance(600);
        $this->harness->gateway->change((string) $charge['id'], ['status' => 'VOIDED']);
        $voided = $this->harness->gateway->transactionBySource($reference);
        $this->assertNotNull($voided);
        $call = AffiniPayHarness::stored($this->harness->call($this->harness->gateway->recordEvent('evt_voided', 'transaction.voided', $voided)));

        $proof = $this->harness->plugin()->askBack($call);
        $report = $this->onlyReport($this->harness->plugin()->process($call));
        $read = $this->harness->plugin()->readCharge($reference);

        $this->assertInstanceOf(CallProof::class, $proof);
        $this->assertSame([CallProofVerdict::Proven, $charge['id']], [$proof->verdict, $proof->recordKey]);
        $this->assertSame([PaymentReportKind::Refund, null, $charge['id'], PaymentOutcome::Succeeded, null, 1800], [$report->kind, $report->reference, $report->chargeCompanyReference, $report->outcome, $report->failureReason, $report->amount?->amount], 'A void of a charge taken gives it back in full, and is never a failure to be retried.');
        $this->assertEquals($this->harness->clock->now(), $report->at);
        $this->assertNotSame($charge['id'], $report->companyReference);
        $this->assertInstanceOf(PaymentCharge::class, $read);
        $this->assertSame([PaymentOutcome::Succeeded, null], [$read->outcome, $read->failureReason], 'The charge was taken; what was given back is the refund the event reports.');
    }

    /**
     * A card the account updater changed is answered with its new hints.
     */
    public function test_a_card_the_account_updater_changed_is_handed_with_its_new_hints(): void
    {
        $saved = $this->harness->complete('saved-card-'.bin2hex(random_bytes(8)), 0, true, $this->harness->gateway->issueToken());
        $this->assertInstanceOf(PaymentCheckoutOutcome::class, $saved);
        $this->assertNotNull($saved->savedMethod);
        $year = (int) $this->harness->clock->now()->format('Y') + 5;
        $card = $this->harness->gateway->changeCard($saved->savedMethod->token, ['number' => '************1881', 'exp_month' => 3, 'exp_year' => $year]);
        $call = $this->harness->call($this->harness->gateway->recordEvent('evt_card', 'payment_method.updated', $card));

        $proof = $this->harness->plugin()->askBack(AffiniPayHarness::stored($call));
        $report = $this->onlyReport($this->harness->plugin()->process(AffiniPayHarness::stored($call)));

        $this->assertInstanceOf(CallProof::class, $proof);
        $this->assertSame([CallProofVerdict::Proven, $saved->savedMethod->token], [$proof->verdict, $proof->recordKey]);
        $this->assertSame([PaymentReportKind::MethodUpdated, $saved->savedMethod->token, '1881', 3, $year], [$report->kind, $report->companyReference, $report->method?->lastFour, $report->method?->expiryMonth, $report->method?->expiryYear]);
    }

    /**
     * An event that reports nothing is taken and answers no report.
     */
    public function test_an_event_that_reports_nothing_is_taken_and_answers_no_report(): void
    {
        $call = $this->harness->call($this->harness->gateway->recordEvent('evt_recurring', 'recurring_charge.created', ['id' => 'rc_1aB2', 'status' => 'ACTIVE']));

        $processed = $this->harness->plugin()->process(AffiniPayHarness::stored($call));

        $this->assertInstanceOf(ProcessedCall::class, $processed);
        $this->assertSame([], $processed->reports);
    }

    /**
     * Nothing of a call or the key reaches the log.
     */
    public function test_nothing_of_a_call_or_the_key_reaches_the_log(): void
    {
        $transaction = $this->charged('logged-'.bin2hex(random_bytes(8)));
        $call = AffiniPayHarness::stored($this->harness->call($this->harness->gateway->recordEvent('evt_logged', 'transaction.completed', $transaction)));
        $plugin = $this->harness->plugin();
        $plugin->askBack($call);
        $plugin->process($call);
        $this->harness->gateway->failing = true;
        $plugin->askBack($call);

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
        $this->assertInstanceOf(PaymentCheckoutOutcome::class, $this->harness->complete($reference, 1800, false, $this->harness->gateway->issueToken()));
        $transaction = $this->harness->gateway->transactionBySource($reference);
        $this->assertNotNull($transaction);

        return $transaction;
    }

    /**
     * The one report a processed call answers.
     *
     * @param  ProcessedCall  $processed  What processing answered.
     */
    private function onlyReport(ProcessedCall $processed): PaymentReport
    {
        $this->assertCount(1, $processed->reports);
        $report = $processed->reports[0];
        $this->assertInstanceOf(PaymentReport::class, $report);

        return $report;
    }
}
