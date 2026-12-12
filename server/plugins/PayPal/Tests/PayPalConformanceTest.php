<?php

declare(strict_types=1);

namespace Plugins\PayPal\Tests;

use App\Contracts\Capabilities\IncomingWebhook;
use App\Contracts\Capabilities\PaymentCharge;
use App\Contracts\Capabilities\PaymentCheckout;
use App\Contracts\Capabilities\PaymentCheckoutCompletion;
use App\Contracts\Capabilities\PaymentCheckoutRequest;
use App\Contracts\Capabilities\PaymentCheckoutResult;
use App\Contracts\Capabilities\PaymentInterface;
use App\Contracts\Capabilities\PaymentPeriodRequest;
use App\Contracts\Capabilities\WebhookResult;
use App\Contracts\Capabilities\WebhookVerification;
use App\Enums\Integrations\PaymentAbility;
use App\Enums\Integrations\PaymentFailureReason;
use App\Enums\Integrations\PaymentOutcome;
use App\Enums\Integrations\PaymentPresentationType;
use App\Enums\Integrations\PluginOwnAbility;
use App\Enums\Integrations\WebhookReceiverAbility;
use App\Enums\Integrations\WebhookVerificationStatus;
use App\Support\Integrations\KeptCallCardCheck;
use App\Support\Integrations\PluginManifest;
use App\Support\Memberships\Money;
use Plugins\PayPal\CheckoutFields;
use Plugins\PayPal\PayPalPayments;
use Plugins\PayPal\PayPalSettings;
use Plugins\PayPal\PayPalValues;
use Tests\Support\Integrations\Conformance\PaymentInterfaceConformance;

/**
 * The PayPal plugin passes the payment plugin contract's conformance suite (docs/design.md INT-5,
 * section 8.2, PAY-16) against PayPal's sandbox as recorded: the payer types a card into PayPal's card
 * fields on the checkout page, which approves the card's order or setup token, and the plugin's script
 * hands back the checkout's id and the one PayPal approved; the recorded company chooses how each capture
 * and its refunds end, a decline by the bank's response code, and counts what it took and gave back. It holds nothing without taking and ends no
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
        $this->assertSame(PayPalHarness::KEPT_HEADERS, $manifest->webhookHeaders, 'A stored call keeps the header that tells a signed notification from a legacy one.');
        $this->assertSame([...$this->abilities(), WebhookReceiverAbility::VerifiesWithSender, PluginOwnAbility::ReportsStatus], $manifest->abilities);
        $this->assertSame(PaymentPresentationType::Fields, $manifest->presents);
        $this->assertSame([], $manifest->redirectHosts, 'The plugin sends the payer to no page of PayPal\'s.');
        $this->assertSame('checkout.js', $manifest->checkoutScript);
        $hosts = $manifest->checkoutHosts;
        $this->assertSame(array_fill(0, 5, CheckoutFields::HOSTS), [$hosts->scriptHosts, $hosts->frameHosts, $hosts->connectHosts, $hosts->imageHosts, $hosts->styleHosts], 'The hosts PayPal\'s guide lists, and nothing wider.');
        $this->assertSame([], $hosts->fontHosts, 'PayPal\'s guide names no host for fonts.');
        $this->assertSame(['Illuminate\\Http\\Client\\Factory', 'Psr\\Clock\\ClockInterface', 'Psr\\Log\\LoggerInterface'], $manifest->services, 'A plugin answers its reports and is given no contract to hand them to.');
        $this->assertSame(PayPalSettings::SANDBOX_SETTING, $manifest->settings[0]->key ?? null, 'The plugin\'s dev mode is one setting.');
    }

    /**
     * Its sample calls are proven, kept without what is never kept, pass the card check and report as said.
     */
    public function test_its_sample_calls_are_proven_kept_without_what_is_never_kept_pass_the_card_check_and_report_as_said(): void
    {
        $plugin = $this->harness->plugin();

        foreach ($this->sampleCalls() as $index => [$call, $neverKept, $reports]) {
            $kept = $plugin->redact($call);
            $stored = new IncomingWebhook($kept, $call->contentType, array_intersect_key($call->headers, array_flip(PayPalHarness::KEPT_HEADERS)), $call->receivedAt, 'StoredSampleCall'.$index);
            $proof = $plugin->verify($call);
            if ($proof instanceof WebhookVerification && $proof->status === WebhookVerificationStatus::VerifyWithSender) {
                $proof = $plugin->verifyWithSender($stored);
            }
            $processed = $plugin->handle($stored);

            $this->assertInstanceOf(WebhookVerification::class, $proof, "Sample {$index}.");
            $this->assertSame(WebhookVerificationStatus::Verified, $proof->status, "Sample {$index}.");
            $this->assertFalse(KeptCallCardCheck::holds($kept, $call, $plugin), "Sample {$index}: what is kept passes the card check, a receipt id set apart.");
            foreach ($neverKept as $text) {
                $this->assertStringContainsString($text, $call->body);
                $this->assertStringNotContainsString($text, $kept, "Sample {$index}.");
            }
            $this->assertInstanceOf(WebhookResult::class, $processed);
            $this->assertCount($reports, $processed->reports, "Sample {$index}.");
        }
    }

    /**
     * Its vault is counted as the suite counts it.
     */
    public function test_its_vault_is_counted_as_the_suite_counts_it(): void
    {
        $plugin = $this->harness->plugin();
        $request = new PaymentCheckoutRequest('chk-save-counted-0001', 'key-chk-save-counted-0001', new Money(0, 'USD'), true, 'An account to save', 'https://frontend.example.org/checkout/return', 'https://frontend.example.org/checkout/cancel', 'Zq3x9KfT2mWbN8vRpL4s');
        $start = $plugin->createCheckout($request);
        $this->assertInstanceOf(PaymentCheckout::class, $start);
        $before = $this->methodsHeld();
        $this->harness->paypal->approve((string) $start->providerReference);

        $saved = $plugin->completeCheckout(new PaymentCheckoutCompletion($request->referenceId, 'save-'.$request->referenceId, $request->amount, true, $request->description, ['state' => 'Zq3x9KfT2mWbN8vRpL4s'], $start->providerReference));

        $this->assertInstanceOf(PaymentCheckoutResult::class, $saved);
        $this->assertSame([0, 1], [$before, $this->methodsHeld()]);
        $this->assertTrue($plugin->deletePaymentMethod((string) $saved->savedMethod?->token));
        $this->assertSame(0, $this->methodsHeld());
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
        return [PaymentAbility::ChargesPaymentMethods, PaymentAbility::RefundsInPart, PaymentAbility::ReportsDisputes, PaymentAbility::ReportsSubscriptions, PaymentAbility::ReportsSettlements, PaymentAbility::ReadsSubscriptionPayments];
    }

    /**
     * Two payments of a subscription PayPal runs itself, and a payment of an order between them, in the
     * transaction search.
     */
    #[\Override]
    protected function subscriptionPaymentsTaken(): PaymentPeriodRequest
    {
        $now = $this->harness->clock->now();
        $this->harness->paypal->transactsFor('I-CONFORMANCE01', $now->modify('-40 days'), '25.00', 'payer@example.org');
        $this->harness->paypal->transactsFor('ORDER-CONFORMANCE', $now->modify('-30 days'), '18.00', null, 'T0006', 'S', 'ODR');
        $this->harness->paypal->transactsFor('I-CONFORMANCE01', $now->modify('-10 days'), '25.00', 'payer@example.org');

        return new PaymentPeriodRequest($now->modify('-60 days'), $now->modify('-1 day'));
    }

    /**
     * It shows PayPal's button and card fields on the checkout page.
     */
    #[\Override]
    protected function presents(): PaymentPresentationType
    {
        return PaymentPresentationType::Fields;
    }

    /**
     * The payer types a card into the card fields, which approves the card's order or setup token, PayPal
     * is told how its capture ends, a decline by a response code of the bank's of the reason's class, and
     * the plugin's script hands back the checkout's id and the one PayPal approved.
     *
     * @param  PaymentCheckout  $start  How the checkout began.
     * @param  PaymentOutcome  $outcome  How its charge is to end.
     * @param  ?PaymentFailureReason  $reason  Why, when it is to fail.
     * @return array<string, mixed>
     */
    #[\Override]
    protected function entryFor(PaymentCheckout $start, PaymentOutcome $outcome, ?PaymentFailureReason $reason = null): array
    {
        $id = (string) $start->presentation->settings['card'];
        $this->harness->paypal->approve($id);
        match ($reason) {
            PaymentFailureReason::TryAgainLater => $this->harness->paypal->endWith($id, 'DECLINED', null, '5120'),
            PaymentFailureReason::CompanyFault => $this->harness->paypal->endWith($id, 'FAILED'),
            PaymentFailureReason::PayerMustAct => $this->harness->paypal->endWith($id, 'DECLINED', null, '5400'),
            PaymentFailureReason::NeverWorks => $this->harness->paypal->endWith($id, 'DECLINED', null, '9520'),
            null => $this->harness->paypal->endWith($id, $outcome === PaymentOutcome::Pending ? 'PENDING' : 'COMPLETED'),
        };

        return $this->harness->paypal->isSetup($id)
            ? ['checkout' => (string) $start->providerReference, 'setupToken' => $id]
            : ['checkout' => (string) $start->providerReference, 'orderId' => $id];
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
    protected function chargeCall(PaymentCharge $charge, string $callId, \DateTimeImmutable $at): IncomingWebhook
    {
        $event = PayPalHarness::captureEvent('WH-'.substr(hash('sha256', $callId), 0, 20), 'PAYMENT.CAPTURE.COMPLETED', (string) $charge->providerReference, 'COMPLETED', PayPalValues::customId($charge->referenceId));

        return PayPalHarness::signed(PayPalHarness::withCardAsSent($event), $at->modify('-2 seconds'), $at);
    }

    /**
     * The recorded company acts on the next capture or refund and its answer never comes back: a charge to
     * a saved method is the capture of the order made for it.
     *
     * @param  string  $call  `completeCheckout`, `chargePaymentMethod` or `refund`.
     */
    #[\Override]
    protected function losesNextResponse(string $call): bool
    {
        $this->harness->paypal->losesNextResponse(match ($call) {
            'completeCheckout', 'chargePaymentMethod' => 'capture',
            'refund' => 'refund',
            default => throw new \LogicException("The suite loses no answer of {$call}."),
        });

        return true;
    }

    /**
     * The recorded company is told how the charges made later with the payer away to the method about to
     * be saved end; the payer's entry adds nothing, since PayPal's query carries no such thing.
     *
     * @param  PaymentOutcome  $outcome  How a later charge is to end.
     * @param  ?PaymentFailureReason  $reason  Why, when it is to fail.
     * @return array<string, mixed>
     */
    #[\Override]
    protected function chargesLater(PaymentOutcome $outcome, ?PaymentFailureReason $reason): array
    {
        match ($reason) {
            PaymentFailureReason::TryAgainLater => $this->harness->paypal->nextMethodChargesEndWith('DECLINED', null, '5120'),
            PaymentFailureReason::CompanyFault => $this->harness->paypal->nextMethodChargesEndWith('FAILED'),
            PaymentFailureReason::PayerMustAct => $this->harness->paypal->nextMethodChargesEndWith('DECLINED', null, '5400'),
            PaymentFailureReason::NeverWorks => $this->harness->paypal->nextMethodChargesEndWith('DECLINED', null, '9520'),
            null => $this->harness->paypal->nextMethodChargesEndWith($outcome === PaymentOutcome::Pending ? 'PENDING' : 'COMPLETED'),
        };

        return [];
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
     * The other types of call it reports, beside a capture's: a refund's signed notification, a saved
     * account's removal, and a legacy notification of a subscription's payment by card with no PayPal
     * account, whose receipt id PayPal writes in four groups of four digits. Each comes with the texts of
     * it that are never kept, and how many reports processing gives of what is kept. A legacy notification
     * is kept whole, so nothing of it is left out. PayPal shows the refund when it is read back, and holds
     * the saved account no more.
     *
     * @return list<array{0: IncomingWebhook, 1: list<string>, 2: int}>
     */
    #[\Override]
    protected function sampleCalls(): array
    {
        $at = $this->harness->clock->now();
        $refund = PayPalHarness::signed([
            'id' => 'WH-7RF12345CD789012E-3FG45678HI901234R',
            'create_time' => '2027-01-15T09:00:05.000Z',
            'resource_type' => 'refund',
            'event_type' => 'PAYMENT.CAPTURE.REFUNDED',
            'resource' => [
                'id' => '1JU08902781691411',
                'amount' => ['currency_code' => 'USD', 'value' => '10.00'],
                'status' => 'COMPLETED',
                'note_to_payer' => 'Refund for Sample Member',
                'custom_id' => 'ref,Ab12Cd34Ef56Gh78',
                'create_time' => '2027-01-15T09:00:00Z',
                'update_time' => '2027-01-15T09:00:01Z',
                'links' => [['href' => 'https://api.sandbox.paypal.com/v2/payments/captures/2GG279541U471931P', 'rel' => 'up', 'method' => 'GET']],
            ],
        ], $at->modify('-2 seconds'), $at);
        $this->harness->paypal->shows('refund', [
            'id' => '1JU08902781691411',
            'amount' => ['currency_code' => 'USD', 'value' => '10.00'],
            'status' => 'COMPLETED',
            'custom_id' => 'ref,Ab12Cd34Ef56Gh78',
            'create_time' => '2027-01-15T09:00:00Z',
            'update_time' => '2027-01-15T09:00:01Z',
            'links' => [['href' => 'https://api.sandbox.paypal.com/v2/payments/captures/2GG279541U471931P', 'rel' => 'up', 'method' => 'GET']],
        ]);
        $removed = PayPalHarness::signed([
            'id' => 'WH-7TK12345CD789012E-3FG45678HI901234T',
            'create_time' => '2027-01-15T10:00:05.000Z',
            'resource_type' => 'payment_token',
            'event_type' => 'VAULT.PAYMENT-TOKEN.DELETED',
            'resource' => [
                'id' => 'vtokSampleAccountA',
                'create_time' => '2027-01-15T10:00:00Z',
                'payment_source' => ['paypal' => ['email_address' => 'saved-payer@example.org']],
            ],
        ], $at->modify('-2 seconds'), $at);
        $legacy = PayPalHarness::legacyBody(PayPalHarness::subscriptionPayment(['receipt_id' => '3012-5109-3782-6103']));
        $this->harness->paypal->sends($legacy);

        return [
            [$refund, ['Sample Member'], 1],
            [$removed, ['saved-payer@example.org'], 1],
            [PayPalHarness::legacy($legacy, $at), [], 1],
        ];
    }

    /**
     * How many saved accounts the recorded company's vault holds now.
     */
    #[\Override]
    protected function methodsHeld(): int
    {
        return $this->harness->paypal->methodsHeld();
    }

    /**
     * Its manifest keeps the signature's header, by which a signed notification is told from a legacy
     * one once it is stored.
     *
     * @return list<string>
     */
    #[\Override]
    protected function keptHeaders(): array
    {
        return PayPalHarness::KEPT_HEADERS;
    }
}
