<?php

declare(strict_types=1);

namespace Tests\Unit\Integrations;

use App\Contracts\Capabilities\IncomingCall;
use App\Contracts\Capabilities\PaymentCharge;
use App\Contracts\Capabilities\PaymentCheckoutCompletion;
use App\Contracts\Capabilities\PaymentCheckoutStart;
use App\Contracts\Capabilities\PaymentInterface;
use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\PluginSettings;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\PaymentAbility;
use App\Enums\Integrations\PaymentFailureReason;
use App\Enums\Integrations\PaymentOutcome;
use App\Enums\Integrations\PaymentPresentationKind;
use App\Support\Integrations\MemoryPluginCache;
use App\Support\Integrations\PluginManifest;
use App\Support\Refusal;
use Tests\Support\Integrations\Conformance\PaymentInterfaceConformance;
use Tests\Support\Integrations\DevelopmentPlugins\SamplePayments\SamplePayments;
use Tests\Support\Integrations\MemoryPluginStore;
use Tests\Support\Integrations\MovingClock;

/**
 * The payment plugin of a developer's machine and the browser stage (docs/design.md INT-5, OPS-6,
 * PAY-1) passes its contract's conformance suite: its test fields choose each outcome, it remembers what
 * it did in the memory every process shares, a pending charge settles once it has waited, and it takes
 * no card. Its manifest is the one the suite is told of. Its suite runs a second time over the memory
 * the registry gives it, each call in a transaction ({@see SamplePaymentsInTransactionsTest}).
 */
class SamplePaymentsTest extends PaymentInterfaceConformance
{
    protected PluginContext $context;

    protected MovingClock $clock;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->clock = new MovingClock(new \DateTimeImmutable('@1800000000'));
        $this->context = new PluginContext('SamplePayments', new PluginSettings([]), new MemoryPluginStore, new MemoryPluginCache($this->clock));
    }

    public function test_its_manifest_says_what_the_suite_is_told(): void
    {
        $manifest = PluginManifest::read((string) file_get_contents(dirname(__DIR__, 2).'/Support/Integrations/DevelopmentPlugins/SamplePayments/manifest.json'), 'SamplePayments');

        $this->assertSame(SamplePayments::class, $manifest->class);
        $this->assertSame($this->abilities(), $manifest->abilities);
        $this->assertSame([PaymentPresentationKind::Fields, 'checkout.js'], [$manifest->presents, $manifest->checkoutScript]);
        $this->assertSame([[], [], [], []], [$manifest->checkoutHosts->scriptHosts, $manifest->checkoutHosts->frameHosts, $manifest->checkoutHosts->connectHosts, $manifest->checkoutHosts->imageHosts], 'Its fields load nothing from outside.');
        $this->assertFileExists(dirname(__DIR__, 2).'/Support/Integrations/DevelopmentPlugins/SamplePayments/checkout.js');
    }

    public function test_a_pending_charge_is_read_as_succeeded_once_it_has_waited_a_minute(): void
    {
        $plugin = $this->plugin();
        $request = $this->checkout($this->reference('waits'), 900);
        $start = $plugin->beginCheckout($request);
        $this->assertInstanceOf(PaymentCheckoutStart::class, $start);
        $plugin->completeCheckout(new PaymentCheckoutCompletion($request->reference, $request->idempotencyKey, $request->amount, false, 'A wait', ['checkout' => $start->companyReference, 'testOutcome' => 'pending'], $start->companyReference));

        $this->clock->advance(59);
        $waiting = $plugin->readCharge($request->reference);
        $this->clock->advance(1);
        $settled = $plugin->readCharge($request->reference);

        $this->assertInstanceOf(PaymentCharge::class, $waiting);
        $this->assertInstanceOf(PaymentCharge::class, $settled);
        $this->assertSame([PaymentOutcome::Pending, PaymentOutcome::Succeeded], [$waiting->outcome, $settled->outcome]);
        $this->assertNotNull($settled->companyReference);
    }

    public function test_an_entry_that_holds_a_card_number_is_refused_and_charges_nothing(): void
    {
        $plugin = $this->plugin();
        $request = $this->checkout($this->reference('card'), 900);

        $start = $plugin->beginCheckout($request);
        $this->assertInstanceOf(PaymentCheckoutStart::class, $start);

        $answer = $plugin->completeCheckout(new PaymentCheckoutCompletion($request->reference, $request->idempotencyKey, $request->amount, false, 'A card', ['checkout' => $start->companyReference, 'testOutcome' => 'succeeded', 'note' => '4242 4242 4242 4242'], $start->companyReference));

        $this->assertInstanceOf(Refusal::class, $answer);
        $this->assertSame(RefusalCode::Malformed, $answer->code);
        $this->assertSame(0, $this->timesTaken($request->reference));
    }

    /**
     * The plugin over the test's own memory, as each process of the machine makes it.
     */
    #[\Override]
    protected function plugin(): PaymentInterface
    {
        return new SamplePayments($this->context, $this->clock);
    }

    /**
     * What its manifest declares.
     *
     * @return list<PaymentAbility>
     */
    #[\Override]
    protected function abilities(): array
    {
        return [PaymentAbility::ChargesSavedMethod, PaymentAbility::RefundsInPart];
    }

    /**
     * It shows its own fields.
     */
    #[\Override]
    protected function presents(): PaymentPresentationKind
    {
        return PaymentPresentationKind::Fields;
    }

    /**
     * What its test field gives for an outcome.
     *
     * @param  PaymentCheckoutStart  $start  How the checkout began.
     * @param  PaymentOutcome  $outcome  How it is to end.
     * @param  ?PaymentFailureReason  $reason  Why, when it is to fail.
     * @return array<string, mixed>
     */
    #[\Override]
    protected function entryFor(PaymentCheckoutStart $start, PaymentOutcome $outcome, ?PaymentFailureReason $reason = null): array
    {
        return ['checkout' => $start->companyReference, 'testOutcome' => $reason->value ?? $outcome->value];
    }

    /**
     * What its refund field gives for how a refund of the charge ends.
     *
     * @param  PaymentOutcome  $outcome  How the refund is to end.
     * @param  ?PaymentFailureReason  $reason  Why, when it is to fail.
     * @return array<string, mixed>
     */
    #[\Override]
    protected function refundsEnd(PaymentOutcome $outcome, ?PaymentFailureReason $reason): array
    {
        return ['refundOutcome' => $reason->value ?? $outcome->value];
    }

    /**
     * What its second test field gives for how later charges end.
     *
     * @param  PaymentOutcome  $outcome  How a later charge is to end.
     * @param  ?PaymentFailureReason  $reason  Why, when it is to fail.
     * @return array<string, mixed>
     */
    #[\Override]
    protected function chargesLater(PaymentOutcome $outcome, ?PaymentFailureReason $reason): array
    {
        return ['laterOutcome' => $reason->value ?? $outcome->value];
    }

    /**
     * What it took under a reference, as it counts.
     *
     * @param  string  $reference  The reference.
     */
    #[\Override]
    protected function timesTaken(string $reference): int
    {
        return (new SamplePayments($this->context, $this->clock))->timesTaken($reference);
    }

    /**
     * It holds nothing without taking it.
     *
     * @param  string  $reference  The reference.
     */
    #[\Override]
    protected function timesCaptured(string $reference): int
    {
        return 0;
    }

    /**
     * What it gave back under a refund's reference, as it counts.
     *
     * @param  string  $reference  The refund's reference.
     */
    #[\Override]
    protected function timesGivenBack(string $reference): int
    {
        return (new SamplePayments($this->context, $this->clock))->timesGivenBack($reference);
    }

    /**
     * How many methods it holds, as it counts.
     */
    #[\Override]
    protected function methodsHeld(): int
    {
        return (new SamplePayments($this->context, $this->clock))->methodsHeld();
    }

    /**
     * It receives no calls, so it gives no sample of one.
     *
     * @return list<array{0: IncomingCall, 1: list<string>, 2: int}>
     */
    #[\Override]
    protected function sampleCalls(): array
    {
        return [];
    }

    /**
     * It runs no subscription.
     */
    #[\Override]
    protected function runningSubscription(): ?string
    {
        return null;
    }

    /**
     * It receives no calls.
     *
     * @param  PaymentCharge  $charge  The charge.
     * @param  string  $callId  The call's id.
     * @param  \DateTimeImmutable  $at  When.
     */
    #[\Override]
    protected function chargeCall(PaymentCharge $charge, string $callId, \DateTimeImmutable $at): ?IncomingCall
    {
        return null;
    }

    /**
     * It receives no calls.
     */
    #[\Override]
    protected function provesByAskingBack(): bool
    {
        return false;
    }

    /**
     * It receives no calls, so it keeps nothing of one.
     *
     * @return list<string>
     */
    #[\Override]
    protected function neverKept(): array
    {
        return [];
    }

    /**
     * It receives no calls, and keeps no header.
     *
     * @return list<string>
     */
    #[\Override]
    protected function keptHeaders(): array
    {
        return [];
    }
}
