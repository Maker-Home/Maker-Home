<?php

declare(strict_types=1);

namespace Providers\PayPal\Tests;

use App\Contracts\Capabilities\IncomingCall;
use App\Contracts\Capabilities\PaymentCharge;
use App\Contracts\Capabilities\PaymentCheckoutStart;
use App\Contracts\Capabilities\PaymentProvider;
use App\Enums\Integrations\PaymentFailureReason;
use App\Enums\Integrations\PaymentOutcome;
use App\Enums\Integrations\PaymentPresentationKind;
use App\Enums\Integrations\PaymentProviderAbility;
use App\Enums\Integrations\WebhookReceiverAbility;
use App\Support\Integrations\ProviderManifest;
use Providers\PayPal\PayPalPayments;
use Providers\PayPal\PayPalValues;
use Tests\Support\Integrations\Conformance\PaymentProviderConformance;

/**
 * The PayPal provider passes the payment provider contract's conformance suite (docs/design.md INT-5,
 * section 8.2, PAY-16) against PayPal's sandbox as recorded: the payer approves each checkout on PayPal's
 * pages and comes back with PayPal's query, and the recorded company chooses how each capture and its
 * refunds end and counts what it took and gave back. It holds nothing without taking and ends no
 * subscription, so it counts no capture of a hold and names no subscription to end. Its manifest is the
 * one the suite is told of.
 */
final class PayPalConformanceTest extends PaymentProviderConformance
{
    private PayPalHarness $harness;

    /**
     * Everything a test is given, fresh.
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->harness = new PayPalHarness;
    }

    /**
     * Its manifest says what the suite is told.
     */
    public function test_its_manifest_says_what_the_suite_is_told(): void
    {
        $manifest = ProviderManifest::read((string) file_get_contents(dirname(__DIR__).'/manifest.json'), 'PayPal');

        $this->assertSame(PayPalPayments::class, $manifest->class);
        $this->assertSame([...$this->abilities(), WebhookReceiverAbility::AsksBack], $manifest->abilities);
        $this->assertSame(PaymentPresentationKind::Redirect, $manifest->presents);
        $this->assertSame(PayPalPayments::PAYER_HOSTS, $manifest->redirectHosts, 'The guard holds a checkout to the hosts the provider itself sends the payer to.');
        $this->assertNull($manifest->checkoutScript, 'A provider that sends the payer away ships no script of its own.');
        $this->assertSame(['Illuminate\\Http\\Client\\Factory', 'Psr\\Clock\\ClockInterface', 'Psr\\Log\\LoggerInterface'], $manifest->services, 'A provider answers its reports and is given no seam to hand them to.');
        $this->assertNotContains(PaymentProviderAbility::ChargesSavedMethod, $manifest->abilities, 'Charging a saved account with the payer away is to confirm.');
    }

    /**
     * The provider, over the test's own recorded PayPal.
     */
    #[\Override]
    protected function provider(): PaymentProvider
    {
        return $this->harness->provider();
    }

    /**
     * What its manifest declares of the payment contract.
     *
     * @return list<PaymentProviderAbility>
     */
    #[\Override]
    protected function abilities(): array
    {
        return [PaymentProviderAbility::RefundsInPart, PaymentProviderAbility::ReportsDisputes, PaymentProviderAbility::ReportsSubscriptions];
    }

    /**
     * It sends the payer away.
     */
    #[\Override]
    protected function presents(): PaymentPresentationKind
    {
        return PaymentPresentationKind::Redirect;
    }

    /**
     * The payer approves the checkout on PayPal's pages, PayPal is told how its capture ends, and the
     * payer comes back with the query PayPal adds to the return address: the order's id as `token`, or
     * the setup token's as `approval_token_id`.
     *
     * @param  PaymentCheckoutStart  $start  How the checkout began.
     * @param  PaymentOutcome  $outcome  How its charge is to end.
     * @param  ?PaymentFailureReason  $reason  Why, when it is to fail.
     * @return array<string, mixed>
     */
    #[\Override]
    protected function entryFor(PaymentCheckoutStart $start, PaymentOutcome $outcome, ?PaymentFailureReason $reason = null): array
    {
        $id = (string) $start->providerReference;
        $this->harness->paypal->approve($id);
        match ($reason) {
            PaymentFailureReason::TryAgainLater => $this->harness->paypal->endWith($id, 'DECLINED'),
            PaymentFailureReason::ProviderFault => $this->harness->paypal->endWith($id, 'FAILED'),
            PaymentFailureReason::PayerMustAct => $this->harness->paypal->endWith($id, 'DECLINED', 'INSTRUMENT_DECLINED'),
            PaymentFailureReason::NeverWorks => $this->harness->paypal->endWith($id, 'DECLINED', 'TRANSACTION_REFUSED'),
            null => $this->harness->paypal->endWith($id, $outcome === PaymentOutcome::Pending ? 'PENDING' : 'COMPLETED'),
        };

        return $this->harness->paypal->isSetup($id)
            ? ['approval_token_id' => $id, 'approval_session_id' => 'AS-'.$id]
            : ['token' => $id, 'PayerID' => 'LPLWNMTBWMFAY'];
    }

    /**
     * The recorded company is told how the refunds of the charge about to be made end; the payer's entry
     * adds nothing, since PayPal's query carries no such thing.
     *
     * @param  PaymentOutcome  $outcome  How the refund is to end.
     * @param  ?PaymentFailureReason  $reason  Why, when it is to fail.
     * @return array<string, mixed>
     */
    #[\Override]
    protected function refundsEnd(PaymentOutcome $outcome, ?PaymentFailureReason $reason): array
    {
        match ($reason) {
            PaymentFailureReason::TryAgainLater => $this->harness->paypal->refundsEndWith('COMPLETED', 'REFUND_FAILED_INSUFFICIENT_FUNDS'),
            PaymentFailureReason::NeverWorks => $this->harness->paypal->refundsEndWith('COMPLETED', 'REFUND_NOT_ALLOWED'),
            PaymentFailureReason::ProviderFault => $this->harness->paypal->refundsEndWith('FAILED'),
            PaymentFailureReason::PayerMustAct => throw new \LogicException('PayPal gives no refund that the payer must act on.'),
            null => $this->harness->paypal->refundsEndWith($outcome === PaymentOutcome::Pending ? 'PENDING' : 'COMPLETED'),
        };

        return [];
    }

    /**
     * How many times the recorded company took money under a reference.
     *
     * @param  string  $reference  The system's own id.
     */
    #[\Override]
    protected function timesTaken(string $reference): int
    {
        return $this->harness->paypal->timesTaken($reference);
    }

    /**
     * It holds nothing without taking, so it took nothing it held.
     *
     * @param  string  $reference  The system's own id.
     */
    #[\Override]
    protected function timesCaptured(string $reference): int
    {
        return 0;
    }

    /**
     * How many times the recorded company gave money back under a refund's reference.
     *
     * @param  string  $reference  The refund's own id.
     */
    #[\Override]
    protected function timesGivenBack(string $reference): int
    {
        return $this->harness->paypal->timesGivenBack($reference);
    }

    /**
     * It ends no subscription.
     */
    #[\Override]
    protected function runningSubscription(): ?string
    {
        return null;
    }

    /**
     * A capture's completion, as PayPal's webhook sends it, signed.
     *
     * @param  PaymentCharge  $charge  The charge.
     * @param  string  $callId  The call's own id at its sender.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function chargeCall(PaymentCharge $charge, string $callId, \DateTimeImmutable $at): IncomingCall
    {
        $event = PayPalHarness::captureEvent('WH-'.substr(hash('sha256', $callId), 0, 20), 'PAYMENT.CAPTURE.COMPLETED', (string) $charge->providerReference, 'COMPLETED', PayPalValues::customId($charge->reference));

        return PayPalHarness::signed($event, $at->modify('-2 seconds'), $at);
    }

    /**
     * A signed notification reporting a charge is proven at the door.
     */
    #[\Override]
    protected function provesByAskingBack(): bool
    {
        return false;
    }
}
