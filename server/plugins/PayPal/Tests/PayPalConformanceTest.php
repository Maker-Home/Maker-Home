<?php

declare(strict_types=1);

namespace Plugins\PayPal\Tests;

use App\Contracts\Capabilities\IncomingCall;
use App\Contracts\Capabilities\PaymentCharge;
use App\Contracts\Capabilities\PaymentCheckoutStart;
use App\Contracts\Capabilities\PaymentInterface;
use App\Enums\Integrations\PaymentAbility;
use App\Enums\Integrations\PaymentFailureReason;
use App\Enums\Integrations\PaymentOutcome;
use App\Enums\Integrations\PaymentPresentationKind;
use App\Enums\Integrations\WebhookReceiverAbility;
use App\Support\Integrations\PluginManifest;
use Plugins\PayPal\PayPalPayments;
use Plugins\PayPal\PayPalValues;
use Tests\Support\Integrations\Conformance\PaymentInterfaceConformance;

/**
 * The PayPal plugin passes the payment plugin contract's conformance suite (docs/design.md INT-5,
 * section 8.2, PAY-16) against PayPal's sandbox as recorded: the payer approves each checkout on PayPal's
 * pages and comes back with PayPal's query, and the recorded company chooses how each capture and its
 * refunds end and counts what it took and gave back. It holds nothing without taking and ends no
 * subscription, so it counts no capture of a hold and names no subscription to end. The recorded company
 * can act on a capture or a refund and lose its answer on the way back, so the suite proves that a call
 * whose answer was lost is never answered as nothing done. Its manifest is the one the suite is told of.
 */
final class PayPalConformanceTest extends PaymentInterfaceConformance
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
        $manifest = PluginManifest::read((string) file_get_contents(dirname(__DIR__).'/manifest.json'), 'PayPal');

        $this->assertSame(PayPalPayments::class, $manifest->class);
        $this->assertSame([...$this->abilities(), WebhookReceiverAbility::AsksBack], $manifest->abilities);
        $this->assertSame(PaymentPresentationKind::Redirect, $manifest->presents);
        $this->assertSame(PayPalPayments::PAYER_HOSTS, $manifest->redirectHosts, 'The guard holds a checkout to the hosts the plugin itself sends the payer to.');
        $this->assertNull($manifest->checkoutScript, 'A plugin that sends the payer away ships no script of its own.');
        $this->assertSame(['Illuminate\\Http\\Client\\Factory', 'Psr\\Clock\\ClockInterface', 'Psr\\Log\\LoggerInterface'], $manifest->services, 'A plugin answers its reports and is given no seam to hand them to.');
        $this->assertNotContains(PaymentAbility::ChargesSavedMethod, $manifest->abilities, 'Charging a saved account with the payer away is to confirm.');
    }

    /**
     * The plugin, over the test's own recorded PayPal.
     */
    #[\Override]
    protected function plugin(): PaymentInterface
    {
        return $this->harness->plugin();
    }

    /**
     * What its manifest declares of the payment contract.
     *
     * @return list<PaymentAbility>
     */
    #[\Override]
    protected function abilities(): array
    {
        return [PaymentAbility::RefundsInPart, PaymentAbility::ReportsDisputes, PaymentAbility::ReportsSubscriptions];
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
        $id = (string) $start->companyReference;
        $this->harness->paypal->approve($id);
        match ($reason) {
            PaymentFailureReason::TryAgainLater => $this->harness->paypal->endWith($id, 'DECLINED'),
            PaymentFailureReason::CompanyFault => $this->harness->paypal->endWith($id, 'FAILED'),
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
            PaymentFailureReason::CompanyFault => $this->harness->paypal->refundsEndWith('FAILED'),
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
        $event = PayPalHarness::captureEvent('WH-'.substr(hash('sha256', $callId), 0, 20), 'PAYMENT.CAPTURE.COMPLETED', (string) $charge->companyReference, 'COMPLETED', PayPalValues::customId($charge->reference));

        return PayPalHarness::signed(PayPalHarness::withCardAsSent($event), $at->modify('-2 seconds'), $at);
    }

    /**
     * The recorded company acts on the next capture or refund and its answer never comes back. It does not
     * charge a saved method, so the suite never asks that of it.
     *
     * @param  string  $call  `completeCheckout` or `refund`.
     */
    #[\Override]
    protected function losesNextAnswer(string $call): bool
    {
        $this->harness->paypal->losesNextAnswer(match ($call) {
            'completeCheckout' => 'capture',
            'refund' => 'refund',
            default => throw new \LogicException('PayPal charges no saved method, so no such answer is lost.'),
        });

        return true;
    }

    /**
     * A signed notification reporting a charge is proven at the door.
     */
    #[\Override]
    protected function provesByAskingBack(): bool
    {
        return false;
    }

    /**
     * The details of the card its notification of a capture carries, which are never kept.
     *
     * @return list<string>
     */
    #[\Override]
    protected function neverKept(): array
    {
        return PayPalHarness::neverKept();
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
}
