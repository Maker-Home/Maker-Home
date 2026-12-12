<?php

declare(strict_types=1);

namespace Tests\Unit\Integrations;

use App\Contracts\Capabilities\IncomingWebhook;
use App\Contracts\Capabilities\PaymentCharge;
use App\Contracts\Capabilities\PaymentCheckout;
use App\Contracts\Capabilities\PaymentCheckoutResult;
use App\Contracts\Capabilities\PaymentInterface;
use App\Contracts\Capabilities\PaymentPeriodRequest;
use App\Contracts\Capabilities\PaymentRefund;
use App\Contracts\Capabilities\PaymentRefundRequest;
use App\Contracts\Capabilities\PaymentSubscriptionPayment;
use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\PluginSettings;
use App\Contracts\Capabilities\SavedPaymentMethod;
use App\Enums\Integrations\PaymentAbility;
use App\Enums\Integrations\PaymentFailureReason;
use App\Enums\Integrations\PaymentMethodType;
use App\Enums\Integrations\PaymentOutcome;
use App\Enums\Integrations\PaymentPresentationType;
use App\Support\Memberships\Money;
use Tests\Support\Integrations\Conformance\PaymentInterfaceConformance;
use Tests\Support\Integrations\FakePaymentGateway;
use Tests\Support\Integrations\FakePaymentPlugin;
use Tests\Support\Integrations\FakeWebhookReceiver;
use Tests\Support\Integrations\MemoryPluginStore;
use Tests\Support\Integrations\PluginScript;
use Tests\Support\Integrations\StoppedClock;

/**
 * The fake payment plugin passes its contract's conformance suite with every ability and its own fields
 * (docs/design.md INT-5, section 8.2), and receives calls as a payment company sends them.
 */
class FakePaymentPluginTest extends PaymentInterfaceConformance
{
    /** The secret its calls are signed with in the test. */
    protected const string SECRET = 'fake-signing-secret';

    protected FakePaymentGateway $provider;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->provider = $this->createProvider();
    }

    public function test_a_pending_refund_asked_again_after_it_settled_answers_it_as_it_now_stands(): void
    {
        $plugin = $this->plugin();
        $request = $this->checkout($this->reference('settles'), 1800);
        $charged = $plugin->completeCheckout($this->completion($plugin, $request, PaymentOutcome::Succeeded, null, $this->refundsEnd(PaymentOutcome::Pending, null)));
        $this->assertInstanceOf(PaymentCheckoutResult::class, $charged);
        $this->assertNotNull($charged->charge?->providerReference);
        $refund = new PaymentRefundRequest($this->reference('refund-settles'), $this->reference('key-settles'), $request->referenceId, $charged->charge->providerReference, $request->amount, $request->amount);
        $pending = $plugin->refund($refund);

        $this->provider->settleRefund($refund->referenceId, new \DateTimeImmutable('@1800000060'));
        $settled = $plugin->refund($refund);

        $this->assertInstanceOf(PaymentRefund::class, $pending);
        $this->assertInstanceOf(PaymentRefund::class, $settled);
        $this->assertSame([PaymentOutcome::Pending, PaymentOutcome::Succeeded], [$pending->outcome, $settled->outcome]);
        $this->assertSame(1, $this->timesGivenBack($refund->referenceId));
    }

    /**
     * Tell its company to act on the next call of a type and give no answer.
     *
     * @param  string  $call  The call.
     */
    #[\Override]
    protected function losesNextResponse(string $call): bool
    {
        $this->provider->actsWithoutAnswering[] = $call;

        return true;
    }

    /**
     * The company the fake works over in this test.
     */
    protected function createProvider(): FakePaymentGateway
    {
        return new FakePaymentGateway;
    }

    /**
     * A fake over the test's company.
     */
    #[\Override]
    protected function plugin(): PaymentInterface
    {
        return new FakePaymentPlugin(
            new PluginContext('FakePayments', new PluginSettings([FakePaymentPlugin::SECRET_SETTING => self::SECRET]), new MemoryPluginStore),
            $this->provider,
            new PluginScript,
            new StoppedClock(new \DateTimeImmutable('@1800000000')),
        );
    }

    /**
     * What its company lets it do.
     *
     * @return list<PaymentAbility>
     */
    #[\Override]
    protected function abilities(): array
    {
        return $this->provider->declared;
    }

    /**
     * Two payments of a subscription its company runs itself, where its company declares it reads them.
     */
    #[\Override]
    protected function subscriptionPaymentsTaken(): ?PaymentPeriodRequest
    {
        if (! $this->provider->has(PaymentAbility::ReadsSubscriptionPayments)) {
            return null;
        }
        $at = new \DateTimeImmutable('@1800000000');
        $this->provider->subscriptionPayments = [
            new PaymentSubscriptionPayment('fake-sub-running', 'fake-sub-payment-1', new Money(2500, self::CURRENCY), $at->modify('-40 days'), 'payer@example.org'),
            new PaymentSubscriptionPayment('fake-sub-running', 'fake-sub-payment-2', new Money(2500, self::CURRENCY), $at->modify('-10 days')),
            new PaymentSubscriptionPayment('fake-sub-running', 'fake-sub-payment-later', new Money(2500, self::CURRENCY), $at->modify('+1 day')),
        ];

        return new PaymentPeriodRequest($at->modify('-60 days'), $at);
    }

    /**
     * A charge its company made before the system, where its company declares it refunds one.
     *
     * @param  int  $amount  What it took, in minor units.
     */
    #[\Override]
    protected function externalCharge(int $amount): ?string
    {
        return $this->provider->has(PaymentAbility::RefundsExternalCharges) ? $this->provider->chargedElsewhere($amount, self::CURRENCY, new \DateTimeImmutable('@1800000000')) : null;
    }

    /**
     * A charge its company made before the system, voided since or never taken.
     *
     * @param  int  $amount  What it charged, in minor units.
     * @param  string  $as  `voided` or `notTaken`.
     */
    #[\Override]
    protected function chargeMadeElsewhereAs(int $amount, string $as): ?string
    {
        if (! $this->provider->has(PaymentAbility::RefundsExternalCharges)) {
            return null;
        }
        $providerReference = $this->provider->chargedElsewhere($amount, self::CURRENCY, new \DateTimeImmutable('@1800000000'), taken: $as !== 'notTaken');
        if ($as === 'voided') {
            $this->provider->voidedElsewhere[$providerReference] = true;
        }

        return $providerReference;
    }

    /**
     * How its company shows a checkout.
     */
    #[\Override]
    protected function presents(): PaymentPresentationType
    {
        return $this->provider->presents;
    }

    /**
     * The fake's entry: the checkout it was given for, by the id the beginning answered, and the test
     * field that names the outcome.
     *
     * @param  PaymentCheckout  $start  How the checkout began.
     * @param  PaymentOutcome  $outcome  How it is to end.
     * @param  ?PaymentFailureReason  $reason  Why, when it is to fail.
     * @return array<string, mixed>
     */
    #[\Override]
    protected function entryFor(PaymentCheckout $start, PaymentOutcome $outcome, ?PaymentFailureReason $reason = null): array
    {
        return ['checkout' => $start->providerReference, 'testOutcome' => FakePaymentGateway::wordFor($outcome, $reason)];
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
        return ['refundOutcome' => FakePaymentGateway::wordFor($outcome, $reason)];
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
        return ['laterOutcome' => FakePaymentGateway::wordFor($outcome, $reason)];
    }

    /**
     * What its company took under a reference.
     *
     * @param  string  $reference  The reference.
     */
    #[\Override]
    protected function timesTaken(string $reference): int
    {
        return $this->provider->taken[$reference] ?? 0;
    }

    /**
     * What its company took of a hold under a reference.
     *
     * @param  string  $reference  The reference.
     */
    #[\Override]
    protected function timesCaptured(string $reference): int
    {
        return $this->provider->captured[$reference] ?? 0;
    }

    /**
     * What its company gave back under a refund's reference.
     *
     * @param  string  $reference  The refund's reference.
     */
    #[\Override]
    protected function timesGivenBack(string $reference): int
    {
        return $this->provider->givenBack[$reference] ?? 0;
    }

    /**
     * A subscription its company runs, where it ends them.
     */
    #[\Override]
    protected function runningSubscription(): ?string
    {
        return $this->provider->has(PaymentAbility::CancelsSubscriptions) ? $this->provider->subscriptions[0] : null;
    }

    /**
     * A call reporting a charge, signed as the company signs one.
     *
     * @param  PaymentCharge  $charge  The charge.
     * @param  string  $callId  The call's own id.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function chargeCall(PaymentCharge $charge, string $callId, \DateTimeImmutable $at): ?IncomingWebhook
    {
        return $this->callOf($callId, FakePaymentPlugin::chargeCallBody($callId, $charge), $at);
    }

    /**
     * A call of the company's, as it sends one: signed when it arrives.
     *
     * @param  string  $callId  The call's own id.
     * @param  string  $body  Its body.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    protected function callOf(string $callId, string $body, \DateTimeImmutable $at): IncomingWebhook
    {
        return new IncomingWebhook($body, 'application/json', FakeWebhookReceiver::signatureHeaders(self::SECRET, $body, $at->getTimestamp()), $at);
    }

    /**
     * The company's other two types of call: a refund that moved on, with its charge's card, and a saved
     * card it updated, with its holder's name, billing address and fingerprint beside its hints. Each
     * gives one report.
     *
     * @return list<array{0: IncomingWebhook, 1: list<string>, 2: int}>
     */
    #[\Override]
    protected function sampleCalls(): array
    {
        $at = new \DateTimeImmutable('@1800000000');
        $refund = new PaymentRefund($this->reference('refund-sample'), 'fake-re-sample', PaymentOutcome::Succeeded, null, new Money(500, self::CURRENCY), $at->modify('-1 hour'));
        $method = new SavedPaymentMethod('fake-pm-succeeded-sample', PaymentMethodType::Card, 'Visa', '4242', 12, (int) $at->modify('+3 years')->format('Y'));

        return [
            [$this->callOf('call-refund-sample', FakePaymentPlugin::refundCallBody('call-refund-sample', $refund, 'fake-ch-sample'), $at), FakePaymentPlugin::neverKept(), 1],
            [$this->callOf('call-method-sample', FakePaymentPlugin::methodCallBody('call-method-sample', $method, $at->modify('-1 hour')), $at), [FakePaymentPlugin::CARD['cardholder'], FakePaymentPlugin::CARD['billingAddress'], FakePaymentPlugin::CARD['fingerprint']], 1],
        ];
    }

    /**
     * How many methods its company holds.
     */
    #[\Override]
    protected function methodsHeld(): int
    {
        return count($this->provider->methods);
    }

    /**
     * Its company signs its calls, so a call is proven at the door.
     */
    #[\Override]
    protected function provesByAskingBack(): bool
    {
        return false;
    }

    /**
     * The details of the card its calls carry, which are never kept.
     *
     * @return list<string>
     */
    #[\Override]
    protected function neverKept(): array
    {
        return FakePaymentPlugin::neverKept();
    }

    /**
     * It keeps no header.
     *
     * @return list<string>
     */
    #[\Override]
    protected function keptHeaders(): array
    {
        return [];
    }
}
