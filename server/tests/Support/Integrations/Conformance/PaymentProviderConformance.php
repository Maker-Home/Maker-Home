<?php

declare(strict_types=1);

namespace Tests\Support\Integrations\Conformance;

use App\Contracts\Capabilities\CallProof;
use App\Contracts\Capabilities\IncomingCall;
use App\Contracts\Capabilities\PaymentAuthorizer;
use App\Contracts\Capabilities\PaymentCharge;
use App\Contracts\Capabilities\PaymentChargeRequest;
use App\Contracts\Capabilities\PaymentCheckoutCompletion;
use App\Contracts\Capabilities\PaymentCheckoutOutcome;
use App\Contracts\Capabilities\PaymentCheckoutRequest;
use App\Contracts\Capabilities\PaymentCheckoutStart;
use App\Contracts\Capabilities\PaymentMethodAdopter;
use App\Contracts\Capabilities\PaymentMethodReceiver;
use App\Contracts\Capabilities\PaymentOutsideReporter;
use App\Contracts\Capabilities\PaymentPageRequest;
use App\Contracts\Capabilities\PaymentPeriodRequest;
use App\Contracts\Capabilities\PaymentProvider;
use App\Contracts\Capabilities\PaymentRefund;
use App\Contracts\Capabilities\PaymentRefundRequest;
use App\Contracts\Capabilities\PaymentReport;
use App\Contracts\Capabilities\PaymentSettlementReporter;
use App\Contracts\Capabilities\PaymentSubscriptionEnder;
use App\Contracts\Capabilities\ProcessedCall;
use App\Contracts\Capabilities\WebhookReceiver;
use App\Enums\Integrations\CallProofVerdict;
use App\Enums\Integrations\PaymentFailureReason;
use App\Enums\Integrations\PaymentOutcome;
use App\Enums\Integrations\PaymentPresentationKind;
use App\Enums\Integrations\PaymentProviderAbility;
use App\Support\Integrations\PaymentCardDigits;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use PHPUnit\Framework\TestCase;

/**
 * The conformance suite of the `paymentProvider` contract (docs/design.md INT-5, section 8.2, PAY-16): a
 * payment provider's own test extends it, and the provider is accepted when it passes.
 *
 * A checkout begins as its manifest says it presents, and completes into one charge however often it is
 * completed under one key; a charge to a saved method, where it declares it, is taken once however often
 * it is asked; a charge whose answer was lost is found by the system's own id, and asking again after the
 * loss takes nothing more; each failure reason is reported as itself, and a pending charge as pending; a
 * refund gives back once, and in part only where it declares it; removing a method twice answers the
 * same; a provider refuses each call its abilities leave out, and implements the calls of each ability it
 * declares; no method it saves holds a card number; and, for one that receives calls, a report proven and
 * processed twice is named alike and hands the core the same report, so it changes nothing more.
 *
 * The subclass says how its payer's entry and its saved methods choose an outcome, and counts what its
 * outside system took, from the recorded answers it plays or from a fake company.
 */
abstract class PaymentProviderConformance extends TestCase
{
    /** The currency the suite charges in. */
    protected const string CURRENCY = 'USD';

    /**
     * A provider to try. Within one test each call answers from the same outside system.
     */
    abstract protected function provider(): PaymentProvider;

    /**
     * The abilities its manifest declares.
     *
     * @return list<PaymentProviderAbility>
     */
    abstract protected function abilities(): array;

    /**
     * How its manifest says it presents.
     */
    abstract protected function presents(): PaymentPresentationKind;

    /**
     * What the payer's entry gives for a checkout that is to end with an outcome.
     *
     * @param  PaymentCheckoutStart  $start  How the checkout began.
     * @param  PaymentOutcome  $outcome  How its charge is to end.
     * @param  ?PaymentFailureReason  $reason  Why, when it is to fail.
     * @return array<string, mixed>
     */
    abstract protected function entryFor(PaymentCheckoutStart $start, PaymentOutcome $outcome, ?PaymentFailureReason $reason = null): array;

    /**
     * How many times its outside system took money under a reference, whatever it answered.
     *
     * @param  string  $reference  The system's own id for the charge.
     */
    abstract protected function timesTaken(string $reference): int;

    /**
     * A genuine call reporting a charge, as its outside system sends it; null for a provider that
     * receives no calls.
     *
     * @param  PaymentCharge  $charge  The charge it reports.
     * @param  string  $callId  The call's own id at its sender.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    abstract protected function chargeCall(PaymentCharge $charge, string $callId, \DateTimeImmutable $at): ?IncomingCall;

    /**
     * Every report the provider handed to the core's payment reports so far.
     *
     * @return list<PaymentReport>
     */
    abstract protected function reportsHanded(): array;

    public function test_its_own_test_says_what_it_found_or_why_it_could_not_test(): void
    {
        $outcome = $this->provider()->selfTest();

        $this->assertNotSame('', trim($outcome instanceof Refusal ? $outcome->message : $outcome->detail));
    }

    public function test_a_checkout_begins_as_its_manifest_says_it_presents_and_charges_nothing(): void
    {
        $request = $this->checkout($this->reference('begin'), 2500);

        $start = $this->provider()->beginCheckout($request);

        $this->assertInstanceOf(PaymentCheckoutStart::class, $start);
        $this->assertSame($this->presents(), $start->presentation->kind);
        if ($this->presents() === PaymentPresentationKind::Redirect) {
            $this->assertNotNull($start->presentation->address);
        }
        $this->assertSame(0, $this->timesTaken($request->reference));
    }

    public function test_a_checkout_completed_twice_under_one_key_charges_once_and_saves_its_method(): void
    {
        $provider = $this->provider();
        $request = $this->checkout($this->reference('complete'), 2500, true);
        $completion = $this->completion($provider, $request, PaymentOutcome::Succeeded);

        $first = $provider->completeCheckout($completion);
        $again = $provider->completeCheckout($completion);

        $this->assertInstanceOf(PaymentCheckoutOutcome::class, $first);
        $this->assertInstanceOf(PaymentCheckoutOutcome::class, $again);
        $this->assertNotNull($first->charge);
        $this->assertSame([PaymentOutcome::Succeeded, $request->reference, 2500, self::CURRENCY], [$first->charge->outcome, $first->charge->reference, $first->charge->amount->amount, $first->charge->amount->currency]);
        $this->assertSame($first->charge->providerReference, $again->charge?->providerReference);
        $this->assertSame(1, $this->timesTaken($request->reference));
        $this->assertNotNull($first->savedMethod, 'A checkout asked to save its method saves it.');
        $this->assertFalse(PaymentCardDigits::holdsCardNumber($first->savedMethod->token), 'A saved method is a token, never a card number (PAY-1).');
    }

    public function test_a_charge_whose_answer_was_lost_is_found_by_the_system_s_own_id(): void
    {
        $provider = $this->provider();
        $reference = $this->reference('lost');
        $this->chargeOnce($provider, $reference, PaymentOutcome::Succeeded);

        $found = $provider->readCharge($reference);
        $never = $provider->readCharge($this->reference('never'));

        $this->assertInstanceOf(PaymentCharge::class, $found, 'The answer was lost; the charge is found by the system\'s own id alone.');
        $this->assertSame([$reference, PaymentOutcome::Succeeded, 1800], [$found->reference, $found->outcome, $found->amount->amount]);
        $this->assertNotNull($found->providerReference);
        $this->assertNull($never, 'A reference nothing was charged under is not found.');
    }

    public function test_a_repeat_after_a_lost_answer_does_not_charge_again(): void
    {
        $provider = $this->provider();
        $reference = $this->reference('repeat');
        $this->chargeOnce($provider, $reference, PaymentOutcome::Succeeded);

        $repeated = $this->chargeOnce($provider, $reference, PaymentOutcome::Succeeded);

        $this->assertSame(PaymentOutcome::Succeeded, $repeated->outcome);
        $this->assertSame(1, $this->timesTaken($reference), 'Asking again after a lost answer takes nothing more.');
    }

    public function test_each_failure_reason_is_reported_as_itself_and_takes_nothing(): void
    {
        $provider = $this->provider();
        foreach (PaymentFailureReason::cases() as $reason) {
            $reference = $this->reference($reason->value);

            $charge = $this->chargeOnce($provider, $reference, PaymentOutcome::Failed, $reason);
            $read = $provider->readCharge($reference);

            $this->assertSame([PaymentOutcome::Failed, $reason], [$charge->outcome, $charge->failureReason], "It reports {$reason->value} as itself.");
            $this->assertSame(0, $this->timesTaken($reference));
            $this->assertTrue($read === null || ($read instanceof PaymentCharge && $read->outcome === PaymentOutcome::Failed), 'A failed charge is never read back as taken.');
        }
    }

    public function test_a_pending_charge_is_reported_and_read_as_pending(): void
    {
        $provider = $this->provider();
        $reference = $this->reference('pending');

        $charge = $this->chargeOnce($provider, $reference, PaymentOutcome::Pending);
        $read = $provider->readCharge($reference);

        $this->assertSame(PaymentOutcome::Pending, $charge->outcome);
        $this->assertInstanceOf(PaymentCharge::class, $read);
        $this->assertSame(PaymentOutcome::Pending, $read->outcome);
    }

    public function test_a_refund_gives_back_once_and_in_part_only_where_it_is_declared(): void
    {
        $provider = $this->provider();
        $chargeReference = $this->reference('refunded');
        $charge = $this->chargeOnce($provider, $chargeReference, PaymentOutcome::Succeeded);
        $this->assertNotNull($charge->providerReference);
        $whole = new PaymentRefundRequest($this->reference('refund'), 'key-'.$this->reference('refund'), $chargeReference, $charge->providerReference, $charge->amount, $charge->amount);

        $part = $provider->refund(new PaymentRefundRequest($this->reference('part'), 'key-part', $chargeReference, $charge->providerReference, new Money(500, self::CURRENCY), $charge->amount));
        $first = $provider->refund($whole);
        $again = $provider->refund($whole);

        if (in_array(PaymentProviderAbility::RefundsInPart, $this->abilities(), true)) {
            $this->assertInstanceOf(PaymentRefund::class, $part);
            $this->assertSame([PaymentOutcome::Succeeded, 500], [$part->outcome, $part->amount->amount]);
        } else {
            $this->assertInstanceOf(Refusal::class, $part, 'A provider that does not refund in part refuses a part refund.');
        }
        $this->assertInstanceOf(PaymentRefund::class, $first);
        $this->assertInstanceOf(PaymentRefund::class, $again);
        $this->assertSame([$whole->reference, PaymentOutcome::Succeeded], [$first->reference, $first->outcome]);
        $this->assertSame($first->providerReference, $again->providerReference, 'A refund asked twice under one reference gives back once.');
    }

    public function test_a_provider_refuses_each_call_its_abilities_leave_out_and_implements_each_it_declares(): void
    {
        $provider = $this->provider();
        $abilities = $this->abilities();
        foreach (PaymentProviderAbility::cases() as $ability) {
            $interface = $ability->interface();
            if ($interface !== null && in_array($ability, $abilities, true)) {
                $this->assertInstanceOf($interface, $provider, "It declares {$ability->value}, so it implements its calls.");
            }
        }
        if (! in_array(PaymentProviderAbility::ChargesSavedMethod, $abilities, true)) {
            $this->assertInstanceOf(Refusal::class, $provider->chargeSavedMethod(new PaymentChargeRequest($this->reference('undeclared'), 'key-undeclared', 'any-token', new Money(100, self::CURRENCY), 'A charge')));
        }
        $period = new PaymentPeriodRequest(new \DateTimeImmutable('@1700000000'), new \DateTimeImmutable('@1800000000'));
        $calls = [
            PaymentProviderAbility::AdoptsSavedMethods->value => static fn (): mixed => $provider instanceof PaymentMethodAdopter ? $provider->listSavedMethods(new PaymentPageRequest) : null,
            PaymentProviderAbility::AuthorizesWithoutCapture->value => static fn (): mixed => $provider instanceof PaymentAuthorizer ? $provider->release('undeclared', 'undeclared') : null,
            PaymentProviderAbility::ReceivesHandedOverMethods->value => static fn (): mixed => $provider instanceof PaymentMethodReceiver ? $provider->readHandedOverMethod('undeclared') : null,
            PaymentProviderAbility::ReportsSettlements->value => static fn (): mixed => $provider instanceof PaymentSettlementReporter ? $provider->readSettlements($period) : null,
            PaymentProviderAbility::ReportsOutsidePayments->value => static fn (): mixed => $provider instanceof PaymentOutsideReporter ? $provider->readOutsidePayments($period) : null,
            PaymentProviderAbility::EndsSubscriptions->value => static fn (): mixed => $provider instanceof PaymentSubscriptionEnder ? $provider->endSubscription('undeclared') : null,
        ];
        foreach ($calls as $ability => $call) {
            if (in_array(PaymentProviderAbility::from($ability), $abilities, true)) {
                continue;
            }
            $answer = $call();
            $this->assertTrue($answer === null || $answer instanceof Refusal, "It does not declare {$ability}, so it refuses its calls.");
        }
    }

    public function test_a_removed_method_answers_removed_and_removing_it_again_answers_the_same(): void
    {
        $provider = $this->provider();
        $request = $this->checkout($this->reference('remove'), 0, true);
        $saved = $provider->completeCheckout($this->completion($provider, $request, PaymentOutcome::Succeeded));
        $this->assertInstanceOf(PaymentCheckoutOutcome::class, $saved);
        $this->assertNull($saved->charge, 'A checkout that charges nothing makes no charge.');
        $this->assertNotNull($saved->savedMethod);

        $this->assertTrue($provider->removeMethod($saved->savedMethod->token));
        $this->assertTrue($provider->removeMethod($saved->savedMethod->token));
    }

    public function test_a_report_proven_and_processed_twice_is_named_alike_and_hands_the_same_report(): void
    {
        $provider = $this->provider();
        $charge = $this->chargeOnce($provider, $this->reference('reported'), PaymentOutcome::Succeeded);
        $at = new \DateTimeImmutable('@1800000000');
        $call = $this->chargeCall($charge, 'call-'.$charge->reference, $at);
        if ($call === null) {
            $this->assertNotInstanceOf(WebhookReceiver::class, $provider, 'A provider that receives calls says how its outside system sends one.');

            return;
        }
        $this->assertInstanceOf(WebhookReceiver::class, $provider);
        $before = count($this->reportsHanded());

        $first = $provider->prove($call);
        $again = $provider->prove($this->chargeCall($charge, 'call-'.$charge->reference, $at->modify('+30 seconds')) ?? $call);
        $stored = new IncomingCall($call->body, $call->contentType, [], $call->receivedAt);
        $processed = [$provider->process($stored), $provider->process($stored)];

        $this->assertInstanceOf(CallProof::class, $first);
        $this->assertInstanceOf(CallProof::class, $again);
        $this->assertSame([CallProofVerdict::Proven, CallProofVerdict::Proven], [$first->verdict, $again->verdict]);
        $this->assertSame([$first->recordKey, $first->senderCallId], [$again->recordKey, $again->senderCallId], 'The same call is named the same each time, so the door takes it once.');
        $this->assertContainsOnlyInstancesOf(ProcessedCall::class, $processed);
        $handed = array_slice($this->reportsHanded(), $before);
        $this->assertCount(2, $handed);
        $this->assertEquals($handed[0], $handed[1], 'Processing it again hands the same report, which the core takes once.');
        $this->assertSame([$charge->reference, $charge->providerReference, PaymentOutcome::Succeeded], [$handed[0]->reference, $handed[0]->providerReference, $handed[0]->outcome]);
    }

    /**
     * A reference of the test's own.
     *
     * @param  string  $stem  What it is for.
     */
    protected function reference(string $stem): string
    {
        return $stem.'-'.bin2hex(random_bytes(6));
    }

    /**
     * A checkout to begin, with the way back that a payer sent away needs.
     *
     * @param  string  $reference  Its reference.
     * @param  int  $amount  What it charges, in minor units.
     * @param  bool  $saveMethod  Whether it saves the method.
     */
    protected function checkout(string $reference, int $amount, bool $saveMethod = false): PaymentCheckoutRequest
    {
        return new PaymentCheckoutRequest(
            $reference,
            'key-'.$reference,
            new Money($amount, self::CURRENCY),
            $saveMethod,
            'Conformance',
            'https://frontend.example.org/checkout/return',
            'https://frontend.example.org/checkout/cancel',
            'state-'.bin2hex(random_bytes(12)),
        );
    }

    /**
     * Begin a checkout and make its completion, with an entry that ends it with an outcome.
     *
     * @param  PaymentProvider  $provider  The provider.
     * @param  PaymentCheckoutRequest  $request  The checkout.
     * @param  PaymentOutcome  $outcome  How it is to end.
     * @param  ?PaymentFailureReason  $reason  Why, when it is to fail.
     */
    private function completion(PaymentProvider $provider, PaymentCheckoutRequest $request, PaymentOutcome $outcome, ?PaymentFailureReason $reason = null): PaymentCheckoutCompletion
    {
        $start = $provider->beginCheckout($request);
        $this->assertInstanceOf(PaymentCheckoutStart::class, $start);

        return new PaymentCheckoutCompletion($request->reference, $request->idempotencyKey, $request->amount, $request->saveMethod, $request->description, $this->entryFor($start, $outcome, $reason));
    }

    /**
     * Charge once with an outcome, through a saved method where the provider declares it charges one
     * and through a checkout otherwise, and answer the charge.
     *
     * @param  PaymentProvider  $provider  The provider.
     * @param  string  $reference  The charge's reference.
     * @param  PaymentOutcome  $outcome  How it is to end.
     * @param  ?PaymentFailureReason  $reason  Why, when it is to fail.
     */
    private function chargeOnce(PaymentProvider $provider, string $reference, PaymentOutcome $outcome, ?PaymentFailureReason $reason = null): PaymentCharge
    {
        if (in_array(PaymentProviderAbility::ChargesSavedMethod, $this->abilities(), true)) {
            $token = $this->savedMethod($provider, $outcome, $reason);
            $charge = $provider->chargeSavedMethod(new PaymentChargeRequest($reference, 'key-'.$reference, $token, new Money(1800, self::CURRENCY), 'Conformance'));
            $this->assertInstanceOf(PaymentCharge::class, $charge);

            return $charge;
        }
        $outcomeOf = $provider->completeCheckout($this->completion($provider, $this->checkout($reference, 1800), $outcome, $reason));
        $this->assertInstanceOf(PaymentCheckoutOutcome::class, $outcomeOf);
        $this->assertNotNull($outcomeOf->charge);

        return $outcomeOf->charge;
    }

    /**
     * The token of a method saved so that a charge to it ends with an outcome.
     *
     * @param  PaymentProvider  $provider  The provider.
     * @param  PaymentOutcome  $outcome  How a charge to it is to end.
     * @param  ?PaymentFailureReason  $reason  Why, when it is to fail.
     */
    private function savedMethod(PaymentProvider $provider, PaymentOutcome $outcome, ?PaymentFailureReason $reason): string
    {
        $request = $this->checkout($this->reference('method'), 0, true);
        $start = $provider->beginCheckout($request);
        $this->assertInstanceOf(PaymentCheckoutStart::class, $start);
        $saved = $provider->completeCheckout(new PaymentCheckoutCompletion($request->reference, $request->idempotencyKey, $request->amount, true, $request->description, [...$this->entryFor($start, PaymentOutcome::Succeeded), ...$this->chargesLater($outcome, $reason)]));
        $this->assertInstanceOf(PaymentCheckoutOutcome::class, $saved);
        $this->assertNotNull($saved->savedMethod);

        return $saved->savedMethod->token;
    }

    /**
     * What the payer's entry adds, at saving, so later charges to the method end with an outcome. A
     * provider whose saved methods take their later outcome from somewhere else answers nothing.
     *
     * @param  PaymentOutcome  $outcome  How a later charge is to end.
     * @param  ?PaymentFailureReason  $reason  Why, when it is to fail.
     * @return array<string, mixed>
     */
    protected function chargesLater(PaymentOutcome $outcome, ?PaymentFailureReason $reason): array
    {
        return [];
    }
}
