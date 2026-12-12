<?php

declare(strict_types=1);

namespace Tests\Unit\Integrations;

use App\Contracts\Capabilities\IncomingWebhook;
use App\Contracts\Capabilities\PaymentCharge;
use App\Contracts\Capabilities\PaymentChargeRequest;
use App\Contracts\Capabilities\PaymentCheckoutCompletion;
use App\Contracts\Capabilities\PaymentCheckoutOutcome;
use App\Contracts\Capabilities\PaymentCheckoutStart;
use App\Contracts\Capabilities\PaymentInterface;
use App\Contracts\Capabilities\PaymentRefund;
use App\Contracts\Capabilities\PaymentRefundRequest;
use App\Contracts\Capabilities\PaymentSavedMethod;
use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\PluginSettings;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\PaymentAbility;
use App\Enums\Integrations\PaymentFailureReason;
use App\Enums\Integrations\PaymentOutcome;
use App\Enums\Integrations\PaymentPresentationType;
use App\Support\Integrations\MemoryPluginCache;
use App\Support\Integrations\PaymentCardDigits;
use App\Support\Integrations\PluginManifest;
use App\Support\Memberships\Money;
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
 * Its second copy, SamplePaymentsTwo, names the same class with the same manifest but for its name, and
 * carries the same script, so a page can offer two ways to pay.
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
        $this->assertSame([PaymentPresentationType::Fields, 'checkout.js'], [$manifest->presents, $manifest->checkoutScript]);
        $this->assertSame([[], [], [], []], [$manifest->checkoutHosts->scriptHosts, $manifest->checkoutHosts->frameHosts, $manifest->checkoutHosts->connectHosts, $manifest->checkoutHosts->imageHosts], 'Its fields load nothing from outside.');
        $this->assertFileExists(dirname(__DIR__, 2).'/Support/Integrations/DevelopmentPlugins/SamplePayments/checkout.js');
    }

    public function test_the_second_copys_manifest_reads_as_a_payment_plugin_that_presents_fields_and_saves_methods(): void
    {
        $folder = dirname(__DIR__, 2).'/Support/Integrations/DevelopmentPlugins/SamplePaymentsTwo';
        $manifest = PluginManifest::read((string) file_get_contents($folder.'/manifest.json'), 'SamplePaymentsTwo');

        $this->assertSame([Capability::PaymentInterface, SamplePayments::class, 'SamplePaymentsTwo'], [$manifest->capability, $manifest->class, $manifest->name]);
        $this->assertSame([PaymentPresentationType::Fields, 'checkout.js'], [$manifest->presents, $manifest->checkoutScript]);
        $this->assertContains(PaymentAbility::ChargesSavedMethod, $manifest->abilities);
        $this->assertSame($this->abilities(), $manifest->abilities);
    }

    public function test_the_second_copys_checkout_script_is_the_first_ones(): void
    {
        $folders = dirname(__DIR__, 2).'/Support/Integrations/DevelopmentPlugins';

        $this->assertFileEquals($folders.'/SamplePayments/checkout.js', $folders.'/SamplePaymentsTwo/checkout.js');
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

    public function test_a_saved_method_lasts_through_a_cleared_memory_and_the_days_and_is_charged_twice_and_refunded_once(): void
    {
        $store = new MemoryPluginStore;
        $this->context = new PluginContext('SamplePayments', new PluginSettings([]), $store, new MemoryPluginCache($this->clock));
        $saved = $this->savedCard('lasting');
        $this->assertSame(['Visa', '4242'], [$saved->brand, $saved->lastFour]);
        $this->assertFalse(PaymentCardDigits::otherText()->holds($saved->token), 'A token never reads as a card\'s number.');

        $this->context = new PluginContext('SamplePayments', new PluginSettings([]), $store, new MemoryPluginCache($this->clock));
        $this->clock->advance(3 * 86400);
        $plugin = $this->plugin();
        $first = $plugin->chargeSavedMethod(new PaymentChargeRequest($this->reference('first'), $this->reference('first-key'), $saved->token, new Money(2500, self::CURRENCY), 'A class'));
        $second = $plugin->chargeSavedMethod(new PaymentChargeRequest($this->reference('second'), $this->reference('second-key'), $saved->token, new Money(1200, self::CURRENCY), 'Another'));

        $this->assertInstanceOf(PaymentCharge::class, $first);
        $this->assertInstanceOf(PaymentCharge::class, $second);
        $this->assertSame([PaymentOutcome::Succeeded, PaymentOutcome::Succeeded], [$first->outcome, $second->outcome]);
        $this->assertSame([1, 1], [$this->timesTaken($first->reference), $this->timesTaken($second->reference)]);
        $refund = $plugin->refund(new PaymentRefundRequest($this->reference('back'), $this->reference('back-key'), $first->reference, (string) $first->companyReference, new Money(2500, self::CURRENCY), new Money(2500, self::CURRENCY)));
        $this->assertInstanceOf(PaymentRefund::class, $refund);
        $this->assertSame(PaymentOutcome::Succeeded, $refund->outcome);
        $again = $plugin->refund(new PaymentRefundRequest($this->reference('back-again'), $this->reference('back-again-key'), $first->reference, (string) $first->companyReference, new Money(100, self::CURRENCY), new Money(2500, self::CURRENCY)));
        $this->assertInstanceOf(PaymentRefund::class, $again);
        $this->assertSame(PaymentOutcome::Failed, $again->outcome, 'Nothing is left of the charge to give back.');
    }

    public function test_a_token_made_on_another_machine_or_altered_is_no_method(): void
    {
        $saved = $this->savedCard('elsewhere');

        $this->context = new PluginContext('SamplePayments', new PluginSettings([]), new MemoryPluginStore, new MemoryPluginCache($this->clock));
        $elsewhere = $this->plugin()->chargeSavedMethod(new PaymentChargeRequest($this->reference('elsewhere'), $this->reference('elsewhere-key'), $saved->token, new Money(2500, self::CURRENCY), 'A class'));

        $this->assertInstanceOf(PaymentCharge::class, $elsewhere);
        $this->assertSame([PaymentOutcome::Failed, PaymentFailureReason::NeverWorks], [$elsewhere->outcome, $elsewhere->failureReason], 'A machine whose own key did not seal the token takes nothing on it.');
        $this->assertSame(0, $this->timesTaken($elsewhere->reference));
    }

    /**
     * A card saved by a checkout that charges nothing.
     *
     * @param  string  $name  What the checkout's reference is made from.
     */
    private function savedCard(string $name): PaymentSavedMethod
    {
        $plugin = $this->plugin();
        $request = $this->checkout($this->reference($name), 0, true);
        $start = $plugin->beginCheckout($request);
        $this->assertInstanceOf(PaymentCheckoutStart::class, $start);
        $outcome = $plugin->completeCheckout(new PaymentCheckoutCompletion($request->reference, $request->idempotencyKey, $request->amount, true, 'A card', ['checkout' => $start->companyReference, 'testOutcome' => 'succeeded'], $start->companyReference));
        $this->assertInstanceOf(PaymentCheckoutOutcome::class, $outcome);
        $this->assertInstanceOf(PaymentSavedMethod::class, $outcome->savedMethod);

        return $outcome->savedMethod;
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
    protected function presents(): PaymentPresentationType
    {
        return PaymentPresentationType::Fields;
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
     * @return list<array{0: IncomingWebhook, 1: list<string>, 2: int}>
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
    protected function chargeCall(PaymentCharge $charge, string $callId, \DateTimeImmutable $at): ?IncomingWebhook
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
