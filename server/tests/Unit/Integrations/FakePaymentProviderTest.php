<?php

declare(strict_types=1);

namespace Tests\Unit\Integrations;

use App\Contracts\Capabilities\IncomingCall;
use App\Contracts\Capabilities\PaymentCharge;
use App\Contracts\Capabilities\PaymentCheckoutOutcome;
use App\Contracts\Capabilities\PaymentCheckoutStart;
use App\Contracts\Capabilities\PaymentProvider;
use App\Contracts\Capabilities\PaymentRefund;
use App\Contracts\Capabilities\PaymentRefundRequest;
use App\Contracts\Capabilities\ProviderContext;
use App\Contracts\Capabilities\ProviderSettings;
use App\Enums\Integrations\PaymentFailureReason;
use App\Enums\Integrations\PaymentOutcome;
use App\Enums\Integrations\PaymentPresentationKind;
use App\Enums\Integrations\PaymentProviderAbility;
use Tests\Support\Integrations\Conformance\PaymentProviderConformance;
use Tests\Support\Integrations\FakePaymentCompany;
use Tests\Support\Integrations\FakePaymentProvider;
use Tests\Support\Integrations\FakeWebhookReceiver;
use Tests\Support\Integrations\MemoryProviderStore;
use Tests\Support\Integrations\ProviderScript;
use Tests\Support\Integrations\StoppedClock;

/**
 * The fake payment provider passes its contract's conformance suite with every ability and its own fields
 * (docs/design.md INT-5, section 8.2), and receives calls as a payment company sends them.
 */
class FakePaymentProviderTest extends PaymentProviderConformance
{
    /** The secret its calls are signed with in the test. */
    protected const string SECRET = 'fake-signing-secret';

    protected FakePaymentCompany $company;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->company();
    }

    public function test_a_pending_refund_asked_again_after_it_settled_answers_it_as_it_now_stands(): void
    {
        $provider = $this->provider();
        $request = $this->checkout($this->reference('settles'), 1800);
        $charged = $provider->completeCheckout($this->completion($provider, $request, PaymentOutcome::Succeeded, null, $this->refundsEnd(PaymentOutcome::Pending, null)));
        $this->assertInstanceOf(PaymentCheckoutOutcome::class, $charged);
        $this->assertNotNull($charged->charge?->providerReference);
        $refund = new PaymentRefundRequest($this->reference('refund-settles'), $this->reference('key-settles'), $request->reference, $charged->charge->providerReference, $request->amount, $request->amount);
        $pending = $provider->refund($refund);

        $this->company->settleRefund($refund->reference, new \DateTimeImmutable('@1800000060'));
        $settled = $provider->refund($refund);

        $this->assertInstanceOf(PaymentRefund::class, $pending);
        $this->assertInstanceOf(PaymentRefund::class, $settled);
        $this->assertSame([PaymentOutcome::Pending, PaymentOutcome::Succeeded], [$pending->outcome, $settled->outcome]);
        $this->assertSame(1, $this->timesGivenBack($refund->reference));
    }

    /**
     * Tell its company to act on the next call of a kind and give no answer.
     *
     * @param  string  $call  The call.
     */
    #[\Override]
    protected function losesNextAnswer(string $call): bool
    {
        $this->company->actsWithoutAnswering[] = $call;

        return true;
    }

    /**
     * The company the fake works over in this test.
     */
    protected function company(): FakePaymentCompany
    {
        return new FakePaymentCompany;
    }

    /**
     * A fake over the test's company.
     */
    #[\Override]
    protected function provider(): PaymentProvider
    {
        return new FakePaymentProvider(
            new ProviderContext('FakePayments', new ProviderSettings([FakePaymentProvider::SECRET_SETTING => self::SECRET]), new MemoryProviderStore),
            $this->company,
            new ProviderScript,
            new StoppedClock(new \DateTimeImmutable('@1800000000')),
        );
    }

    /**
     * What its company lets it do.
     *
     * @return list<PaymentProviderAbility>
     */
    #[\Override]
    protected function abilities(): array
    {
        return $this->company->declared;
    }

    /**
     * How its company shows a checkout.
     */
    #[\Override]
    protected function presents(): PaymentPresentationKind
    {
        return $this->company->presents;
    }

    /**
     * The fake's entry: the checkout it was given for, by the id the beginning answered, and the test
     * field that names the outcome.
     *
     * @param  PaymentCheckoutStart  $start  How the checkout began.
     * @param  PaymentOutcome  $outcome  How it is to end.
     * @param  ?PaymentFailureReason  $reason  Why, when it is to fail.
     * @return array<string, mixed>
     */
    #[\Override]
    protected function entryFor(PaymentCheckoutStart $start, PaymentOutcome $outcome, ?PaymentFailureReason $reason = null): array
    {
        return ['checkout' => $start->providerReference, 'testOutcome' => FakePaymentCompany::wordFor($outcome, $reason)];
    }

    /**
     * The fake's field for how a refund of the charge ends.
     *
     * @param  PaymentOutcome  $outcome  How the refund is to end.
     * @param  ?PaymentFailureReason  $reason  Why, when it is to fail.
     * @return array<string, mixed>
     */
    #[\Override]
    protected function refundsEnd(PaymentOutcome $outcome, ?PaymentFailureReason $reason): array
    {
        return ['refundOutcome' => FakePaymentCompany::wordFor($outcome, $reason)];
    }

    /**
     * The fake's field for how later charges to a saved method end.
     *
     * @param  PaymentOutcome  $outcome  How a later charge is to end.
     * @param  ?PaymentFailureReason  $reason  Why, when it is to fail.
     * @return array<string, mixed>
     */
    #[\Override]
    protected function chargesLater(PaymentOutcome $outcome, ?PaymentFailureReason $reason): array
    {
        return ['laterOutcome' => FakePaymentCompany::wordFor($outcome, $reason)];
    }

    /**
     * What its company took under a reference.
     *
     * @param  string  $reference  The reference.
     */
    #[\Override]
    protected function timesTaken(string $reference): int
    {
        return $this->company->taken[$reference] ?? 0;
    }

    /**
     * What its company took of a hold under a reference.
     *
     * @param  string  $reference  The reference.
     */
    #[\Override]
    protected function timesCaptured(string $reference): int
    {
        return $this->company->captured[$reference] ?? 0;
    }

    /**
     * What its company gave back under a refund's reference.
     *
     * @param  string  $reference  The refund's reference.
     */
    #[\Override]
    protected function timesGivenBack(string $reference): int
    {
        return $this->company->givenBack[$reference] ?? 0;
    }

    /**
     * A subscription its company runs, where it ends them.
     */
    #[\Override]
    protected function runningSubscription(): ?string
    {
        return $this->company->has(PaymentProviderAbility::EndsSubscriptions) ? $this->company->subscriptions[0] : null;
    }

    /**
     * A call reporting a charge, signed as the company signs one.
     *
     * @param  PaymentCharge  $charge  The charge.
     * @param  string  $callId  The call's own id.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function chargeCall(PaymentCharge $charge, string $callId, \DateTimeImmutable $at): ?IncomingCall
    {
        $body = FakePaymentProvider::chargeCallBody($callId, $charge);

        return new IncomingCall($body, 'application/json', FakeWebhookReceiver::signatureHeaders(self::SECRET, $body, $at->getTimestamp()), $at);
    }

    /**
     * Its company signs its calls, so a call is proven at the door.
     */
    #[\Override]
    protected function provesByAskingBack(): bool
    {
        return false;
    }
}
