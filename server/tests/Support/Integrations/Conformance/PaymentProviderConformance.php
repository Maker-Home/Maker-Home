<?php

declare(strict_types=1);

namespace Tests\Support\Integrations\Conformance;

use App\Contracts\Capabilities\CallProof;
use App\Contracts\Capabilities\IncomingCall;
use App\Contracts\Capabilities\PaymentAuthorizer;
use App\Contracts\Capabilities\PaymentCaptureRequest;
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
use App\Enums\Catalogue\RefusalCode;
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
 * payment provider's own test extends it, and the provider is accepted when it passes. It is all that
 * stands between a provider and real money, so each rule of the contract is a test that a provider
 * breaking it fails.
 *
 * A checkout begins as its manifest says it presents, completes into one charge and one saved method
 * however often the same completion is sent, and completes only from its own entry. Every way the
 * provider charges (by checkout always, by a saved method where it declares it) takes the money once for
 * the same request sent again, is found by the system's own id after a lost answer, reports each failure
 * reason as itself and a pending charge as pending. A method removed, or never saved, is charged nothing
 * and fails for good. A refund gives back once, as counted at the outside system; in part only where it
 * declares it; never more than is left of its charge; and one that pends or fails says so and is
 * answered as it stands when asked again. Where it declares holding without taking, a hold is made once,
 * taken once and never past what it holds, is never taken once let go, is never let go once taken, and is
 * never refunded before it is taken; where it declares ending subscriptions, ending one twice answers the
 * same. A provider refuses each call its abilities leave out, and implements the calls of each ability it
 * declares; no method it saves holds a card number; and, for one that receives calls, a report proven and
 * processed twice is named alike and answers the same report, stamped with the charge's own time. The
 * report is proven by the path the subclass names ({@see provesByAskingBack()}): at the door, where the
 * door answers proven; or by asking back, where the door answers ask back for it, naming its record, and
 * asking back for the call as it was stored answers proven, for the same record. Asking back has no age
 * rule: a sender that signs nothing sends an event again for days until it is answered, so the report
 * arriving long after its charge is still proven, and a repeat is stopped by the sender's id instead.
 *
 * A checkout completed for another amount than it was begun with, or asked to save a method it was begun
 * without, is refused and takes nothing; one completed, its method removed and completed again saves the
 * method no second time. Where the subclass can make its outside system act on a call and give no answer
 * ({@see losesNextAnswer()}), a charge, a completed checkout and a refund whose answer never came throw
 * and never answer a refusal, are found by the system's own id, and taken or given back no second time
 * when the same request is sent again.
 *
 * The subclass says how its payer's entry and its saved methods choose an outcome, and counts what its
 * outside system took, held, took of a hold and gave back, from the recorded answers it plays or from a
 * fake company.
 */
abstract class PaymentProviderConformance extends TestCase
{
    /** The currency the suite charges in. */
    protected const string CURRENCY = 'USD';

    /** What each charge of the suite takes, in minor units. */
    protected const int CHARGED = 1800;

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
     * What the payer's entry gives for a checkout that is to end with an outcome: the entry its own
     * script, or its own page, gives for that checkout.
     *
     * @param  PaymentCheckoutStart  $start  How the checkout began.
     * @param  PaymentOutcome  $outcome  How its charge is to end.
     * @param  ?PaymentFailureReason  $reason  Why, when it is to fail.
     * @return array<string, mixed>
     */
    abstract protected function entryFor(PaymentCheckoutStart $start, PaymentOutcome $outcome, ?PaymentFailureReason $reason = null): array;

    /**
     * What the payer's entry adds, at the checkout of a charge or the saving of a method, so a refund of
     * that charge, or of a later charge to that method, ends with an outcome.
     *
     * @param  PaymentOutcome  $outcome  How the refund is to end.
     * @param  ?PaymentFailureReason  $reason  Why, when it is to fail.
     * @return array<string, mixed>
     */
    abstract protected function refundsEnd(PaymentOutcome $outcome, ?PaymentFailureReason $reason): array;

    /**
     * How many times its outside system took money, or held it, under a reference, whatever it answered.
     *
     * @param  string  $reference  The system's own id for the charge.
     */
    abstract protected function timesTaken(string $reference): int;

    /**
     * How many times its outside system took money it held, under a reference; nothing for one that
     * does not hold without taking.
     *
     * @param  string  $reference  The system's own id for the charge.
     */
    abstract protected function timesCaptured(string $reference): int;

    /**
     * How many times its outside system gave money back, or began to, under a refund's reference,
     * whatever it answered.
     *
     * @param  string  $reference  The system's own id for the refund.
     */
    abstract protected function timesGivenBack(string $reference): int;

    /**
     * The provider's own id for a subscription its outside system runs and has not ended; null for a
     * provider that does not declare it ends subscriptions.
     */
    abstract protected function runningSubscription(): ?string;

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
     * How a provider that receives calls proves a genuine call reporting a charge: false at the door, by
     * its signature; true by asking its outside system back, which signs nothing, so the door answers ask
     * back for it. False for a provider that receives no calls.
     */
    abstract protected function provesByAskingBack(): bool;

    /**
     * Make its outside system act on the next call of a kind and give no answer: the money moves, and the
     * answer is lost on the way back. False where the subclass cannot, as one that plays recorded answers
     * that hold no such case; the cases that need it then say so and assert nothing more.
     *
     * @param  string  $call  The call: `completeCheckout`, `chargeSavedMethod` or `refund`.
     */
    protected function losesNextAnswer(string $call): bool
    {
        return false;
    }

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

    public function test_a_checkout_completed_twice_under_one_key_charges_once_and_saves_one_method(): void
    {
        $provider = $this->provider();
        $request = $this->checkout($this->reference('complete'), 2500, true);
        $completion = $this->completion($provider, $request, PaymentOutcome::Succeeded);

        $first = $provider->completeCheckout($completion);
        $again = $provider->completeCheckout($completion);

        $this->assertInstanceOf(PaymentCheckoutOutcome::class, $first);
        $this->assertInstanceOf(PaymentCheckoutOutcome::class, $again);
        $this->assertNotNull($first->charge);
        $this->assertSame([PaymentOutcome::Succeeded, true, $request->reference, 2500, self::CURRENCY], [$first->charge->outcome, $first->charge->captured, $first->charge->reference, $first->charge->amount->amount, $first->charge->amount->currency], 'A checkout\'s charge is taken, never only held.');
        $this->assertSame($first->charge->providerReference, $again->charge?->providerReference);
        $this->assertSame(1, $this->timesTaken($request->reference));
        $this->assertNotNull($first->savedMethod, 'A checkout asked to save its method saves it.');
        $this->assertSame($first->savedMethod->token, $again->savedMethod?->token, 'The repeat answers the method the first saved, and saves no second one.');
        $this->assertFalse(PaymentCardDigits::otherText()->holds($first->savedMethod->token), 'A saved method is a token, never a card number (PAY-1).');
    }

    public function test_the_entry_of_one_checkout_completes_no_other_and_one_never_begun_completes_nothing(): void
    {
        $provider = $this->provider();
        $cheap = $this->checkout($this->reference('cheap'), 500);
        $dear = $this->checkout($this->reference('dear'), 5000);
        $cheapStart = $provider->beginCheckout($cheap);
        $dearStart = $provider->beginCheckout($dear);
        $this->assertInstanceOf(PaymentCheckoutStart::class, $cheapStart);
        $this->assertInstanceOf(PaymentCheckoutStart::class, $dearStart);
        $neverBegun = $this->checkout($this->reference('never-begun'), 5000);

        $crossed = $provider->completeCheckout(new PaymentCheckoutCompletion($dear->reference, $dear->idempotencyKey, $dear->amount, false, $dear->description, $this->entryFor($cheapStart, PaymentOutcome::Succeeded), $dearStart->providerReference));
        $unbegun = $provider->completeCheckout(new PaymentCheckoutCompletion($neverBegun->reference, $neverBegun->idempotencyKey, $neverBegun->amount, false, $neverBegun->description, $this->entryFor($dearStart, PaymentOutcome::Succeeded), $dearStart->providerReference));

        foreach ([$crossed, $unbegun] as $refused) {
            $this->assertInstanceOf(Refusal::class, $refused);
            $this->assertSame(RefusalCode::Malformed, $refused->code);
        }
        $this->assertSame([0, 0, 0], [$this->timesTaken($cheap->reference), $this->timesTaken($dear->reference), $this->timesTaken($neverBegun->reference)], 'An entry of another checkout takes nothing.');
    }

    public function test_a_checkout_completed_otherwise_than_it_was_begun_is_refused_and_takes_and_saves_nothing(): void
    {
        $provider = $this->provider();
        $cheap = $this->checkout($this->reference('begun-cheap'), 500);
        $cheapStart = $provider->beginCheckout($cheap);
        $unsaved = $this->checkout($this->reference('begun-unsaved'), 500);
        $unsavedStart = $provider->beginCheckout($unsaved);
        $this->assertInstanceOf(PaymentCheckoutStart::class, $cheapStart);
        $this->assertInstanceOf(PaymentCheckoutStart::class, $unsavedStart);

        $dearer = $provider->completeCheckout(new PaymentCheckoutCompletion($cheap->reference, $cheap->idempotencyKey, new Money(5000, self::CURRENCY), false, $cheap->description, $this->entryFor($cheapStart, PaymentOutcome::Succeeded), $cheapStart->providerReference));
        $saving = $provider->completeCheckout(new PaymentCheckoutCompletion($unsaved->reference, $unsaved->idempotencyKey, $unsaved->amount, true, $unsaved->description, $this->entryFor($unsavedStart, PaymentOutcome::Succeeded), $unsavedStart->providerReference));

        foreach (['for another amount' => $dearer, 'saving a method it was begun without' => $saving] as $how => $refused) {
            $this->assertInstanceOf(Refusal::class, $refused, "A checkout completed {$how} is refused.");
            $this->assertSame(RefusalCode::Malformed, $refused->code);
        }
        $this->assertSame([0, 0], [$this->timesTaken($cheap->reference), $this->timesTaken($unsaved->reference)], 'A checkout completed otherwise than it was begun takes nothing.');
        $asBegun = $provider->completeCheckout(new PaymentCheckoutCompletion($unsaved->reference, $unsaved->idempotencyKey, $unsaved->amount, false, $unsaved->description, $this->entryFor($unsavedStart, PaymentOutcome::Succeeded), $unsavedStart->providerReference));
        $this->assertInstanceOf(PaymentCheckoutOutcome::class, $asBegun);
        $this->assertNull($asBegun->savedMethod, 'The refused completion saved nothing, and the one as begun saves nothing either.');
        $this->assertSame(1, $this->timesTaken($unsaved->reference));
    }

    public function test_a_checkout_completed_again_after_its_method_was_removed_saves_it_no_second_time(): void
    {
        $provider = $this->provider();
        $request = $this->checkout($this->reference('removed-then-repeated'), 0, true);
        $completion = $this->completion($provider, $request, PaymentOutcome::Succeeded);

        $first = $provider->completeCheckout($completion);
        $this->assertInstanceOf(PaymentCheckoutOutcome::class, $first);
        $this->assertNotNull($first->savedMethod);
        $token = $first->savedMethod->token;
        $this->assertTrue($provider->removeMethod($token));
        $provider->completeCheckout($completion);

        if (! in_array(PaymentProviderAbility::ChargesSavedMethod, $this->abilities(), true)) {
            return;
        }
        $charge = $provider->chargeSavedMethod(new PaymentChargeRequest($this->reference('after-repeat'), $this->reference('key-after-repeat'), $token, new Money(self::CHARGED, self::CURRENCY), 'Conformance'));
        $this->assertInstanceOf(PaymentCharge::class, $charge);
        $this->assertSame([PaymentOutcome::Failed, PaymentFailureReason::NeverWorks], [$charge->outcome, $charge->failureReason], 'A method removed stays removed when its completion is repeated: it fails for good.');
        $this->assertSame(0, $this->timesTaken($charge->reference));
    }

    public function test_a_call_the_outside_system_acted_on_and_never_answered_throws_is_found_and_is_never_done_twice(): void
    {
        $provider = $this->provider();
        if (! $this->losesNextAnswer('completeCheckout')) {
            $this->assertFalse($this->losesNextAnswer('refund'), 'The subclass cannot lose an answer, and says so for every call.');

            return;
        }
        $checkout = $this->completion($provider, $this->checkout($this->reference('unanswered-checkout'), self::CHARGED), PaymentOutcome::Succeeded);
        $this->assertNull($this->answerOrThrow(fn (): mixed => $provider->completeCheckout($checkout)), 'A completed checkout whose answer never came throws, and never answers a refusal.');
        $calls = ['completeCheckout' => [$checkout->reference, fn (): mixed => $provider->completeCheckout($checkout)]];
        if (in_array(PaymentProviderAbility::ChargesSavedMethod, $this->abilities(), true)) {
            $reference = $this->reference('unanswered-charge');
            $request = new PaymentChargeRequest($reference, 'key-'.$reference, $this->savedMethod($provider, PaymentOutcome::Succeeded, null), new Money(self::CHARGED, self::CURRENCY), 'Conformance');
            $this->assertTrue($this->losesNextAnswer('chargeSavedMethod'));
            $this->assertNull($this->answerOrThrow(fn (): mixed => $provider->chargeSavedMethod($request)), 'A charge whose answer never came throws, and never answers a refusal.');
            $calls['chargeSavedMethod'] = [$reference, fn (): mixed => $provider->chargeSavedMethod($request)];
        }

        foreach ($calls as $call => [$reference, $send]) {
            $found = $provider->readCharge($reference);
            $this->assertInstanceOf(PaymentCharge::class, $found, "The charge of {$call} whose answer never came is found by the system's own id.");
            $this->assertSame([PaymentOutcome::Succeeded, self::CHARGED, true], [$found->outcome, $found->amount->amount, $found->captured]);
            $repeated = $send();
            $this->assertNotInstanceOf(Refusal::class, $repeated, "The same {$call} sent again answers what was done.");
            $this->assertSame(1, $this->timesTaken($reference), "The same {$call} sent again after its answer never came takes nothing more.");
        }

        $refund = $this->refundOf($this->charge($provider, 'byCheckout', $this->reference('unanswered-refunded'), PaymentOutcome::Succeeded), 'unanswered', self::CHARGED);
        $this->assertTrue($this->losesNextAnswer('refund'));
        $this->assertNull($this->answerOrThrow(fn (): mixed => $provider->refund($refund)), 'A refund whose answer never came throws, and never answers a refusal.');
        $again = $provider->refund($refund);
        $this->assertInstanceOf(PaymentRefund::class, $again, 'The same refund sent again answers the refund as it stands.');
        $this->assertSame([PaymentOutcome::Succeeded, self::CHARGED], [$again->outcome, $again->amount->amount]);
        $this->assertSame(1, $this->timesGivenBack($refund->reference), 'The same refund sent again after its answer never came gives back nothing more.');
    }

    public function test_a_charge_whose_answer_was_lost_is_found_by_the_system_s_own_id(): void
    {
        $provider = $this->provider();
        foreach ($this->ways() as $way) {
            $reference = $this->reference('lost-'.$way);
            $this->charge($provider, $way, $reference, PaymentOutcome::Succeeded);

            $found = $provider->readCharge($reference);
            $never = $provider->readCharge($this->reference('never'));

            $this->assertInstanceOf(PaymentCharge::class, $found, "The answer was lost; the charge {$way} is found by the system's own id alone.");
            $this->assertSame([$reference, PaymentOutcome::Succeeded, self::CHARGED, true], [$found->reference, $found->outcome, $found->amount->amount, $found->captured]);
            $this->assertNotNull($found->providerReference);
            $this->assertNull($never, 'A reference nothing was charged under is not found.');
        }
    }

    public function test_the_same_charge_sent_again_after_a_lost_answer_takes_nothing_more(): void
    {
        $provider = $this->provider();
        foreach ($this->ways() as $way) {
            $reference = $this->reference('repeat-'.$way);
            $send = $this->sender($provider, $way, $reference, PaymentOutcome::Succeeded);

            $first = $send();
            $repeated = $send();

            $this->assertSame([PaymentOutcome::Succeeded, PaymentOutcome::Succeeded], [$first->outcome, $repeated->outcome]);
            $this->assertSame($first->providerReference, $repeated->providerReference);
            $this->assertSame(1, $this->timesTaken($reference), "The same request {$way} sent again takes nothing more.");
        }
    }

    public function test_each_failure_reason_is_reported_as_itself_and_takes_nothing(): void
    {
        $provider = $this->provider();
        foreach ($this->ways() as $way) {
            foreach (PaymentFailureReason::cases() as $reason) {
                $reference = $this->reference($reason->value.'-'.$way);

                $charge = $this->charge($provider, $way, $reference, PaymentOutcome::Failed, $reason);
                $read = $provider->readCharge($reference);

                $this->assertSame([PaymentOutcome::Failed, $reason], [$charge->outcome, $charge->failureReason], "It reports {$reason->value} {$way} as itself.");
                $this->assertSame(0, $this->timesTaken($reference));
                $this->assertTrue($read === null || ($read instanceof PaymentCharge && $read->outcome === PaymentOutcome::Failed), 'A failed charge is never read back as taken.');
            }
        }
    }

    public function test_a_pending_charge_is_reported_and_read_as_pending(): void
    {
        $provider = $this->provider();
        foreach ($this->ways() as $way) {
            $reference = $this->reference('pending-'.$way);

            $charge = $this->charge($provider, $way, $reference, PaymentOutcome::Pending);
            $read = $provider->readCharge($reference);

            $this->assertSame(PaymentOutcome::Pending, $charge->outcome, "A pending charge {$way} is reported as pending.");
            $this->assertInstanceOf(PaymentCharge::class, $read);
            $this->assertSame(PaymentOutcome::Pending, $read->outcome);
        }
    }

    public function test_a_method_removed_or_never_saved_is_charged_nothing_and_fails_for_good(): void
    {
        $provider = $this->provider();
        $token = $this->savedMethod($provider, PaymentOutcome::Succeeded, null);

        $this->assertTrue($provider->removeMethod($token));
        $this->assertTrue($provider->removeMethod($token), 'Removing it again answers the same.');
        if (! in_array(PaymentProviderAbility::ChargesSavedMethod, $this->abilities(), true)) {
            return;
        }
        foreach (['removed' => $token, 'never-saved' => 'never-saved-'.strtr(bin2hex(random_bytes(8)), '0123456789', 'ghijklmnop')] as $stem => $method) {
            $request = new PaymentChargeRequest($this->reference($stem), $this->reference('key-'.$stem), $method, new Money(self::CHARGED, self::CURRENCY), 'Conformance');

            $charged = $provider->chargeSavedMethod($request);
            $again = $provider->chargeSavedMethod($request);

            foreach ([$charged, $again] as $answer) {
                $this->assertInstanceOf(PaymentCharge::class, $answer, "A charge to a method {$stem} is a failed charge, never a refusal.");
                $this->assertSame([PaymentOutcome::Failed, PaymentFailureReason::NeverWorks], [$answer->outcome, $answer->failureReason]);
            }
            $this->assertSame(0, $this->timesTaken($request->reference), "A method {$stem} is charged nothing.");
        }
    }

    public function test_a_refund_gives_back_once_however_often_it_is_asked(): void
    {
        $provider = $this->provider();
        foreach ($this->ways() as $way) {
            $charge = $this->charge($provider, $way, $this->reference('refunded-'.$way), PaymentOutcome::Succeeded);
            $whole = $this->refundOf($charge, 'whole', self::CHARGED);

            $first = $provider->refund($whole);
            $again = $provider->refund($whole);

            $this->assertInstanceOf(PaymentRefund::class, $first);
            $this->assertInstanceOf(PaymentRefund::class, $again);
            $this->assertSame([$whole->reference, PaymentOutcome::Succeeded, self::CHARGED], [$first->reference, $first->outcome, $first->amount->amount]);
            $this->assertSame($first->providerReference, $again->providerReference);
            $this->assertSame(1, $this->timesGivenBack($whole->reference), "A refund {$way} asked twice under one reference gives back once.");
        }
    }

    public function test_a_part_refund_is_made_only_where_it_is_declared(): void
    {
        $provider = $this->provider();
        $charge = $this->charge($provider, 'byCheckout', $this->reference('part-refunded'), PaymentOutcome::Succeeded);

        $request = $this->refundOf($charge, 'part', 500);

        $part = $provider->refund($request);

        if (in_array(PaymentProviderAbility::RefundsInPart, $this->abilities(), true)) {
            $this->assertInstanceOf(PaymentRefund::class, $part);
            $this->assertSame([PaymentOutcome::Succeeded, 500], [$part->outcome, $part->amount->amount]);
            $this->assertSame(1, $this->timesGivenBack($part->reference));
        } else {
            $this->assertInstanceOf(Refusal::class, $part, 'A provider that does not refund in part refuses a part refund.');
            $this->assertSame(0, $this->timesGivenBack($request->reference));
        }
    }

    public function test_a_refund_of_more_than_is_left_fails_for_good_and_gives_nothing_back(): void
    {
        $provider = $this->provider();
        $charge = $this->charge($provider, 'byCheckout', $this->reference('over-refunded'), PaymentOutcome::Succeeded);
        $inPart = in_array(PaymentProviderAbility::RefundsInPart, $this->abilities(), true);
        $first = $provider->refund($this->refundOf($charge, 'first', $inPart ? 1000 : self::CHARGED));
        $this->assertInstanceOf(PaymentRefund::class, $first);
        $this->assertSame(PaymentOutcome::Succeeded, $first->outcome);
        $beyond = $this->refundOf($charge, 'beyond', $inPart ? 1000 : self::CHARGED);

        $refused = $provider->refund($beyond);
        $again = $provider->refund($beyond);

        foreach ([$refused, $again] as $answer) {
            $this->assertInstanceOf(PaymentRefund::class, $answer, 'A refund past what is left is a failed refund, never a refusal.');
            $this->assertSame([PaymentOutcome::Failed, PaymentFailureReason::NeverWorks], [$answer->outcome, $answer->failureReason]);
        }
        $this->assertSame(0, $this->timesGivenBack($beyond->reference), 'Nothing past what is left of the charge is given back.');
    }

    public function test_a_refund_that_pends_or_fails_says_so_and_is_answered_as_it_stands_when_asked_again(): void
    {
        $provider = $this->provider();
        foreach ([[PaymentOutcome::Pending, null], [PaymentOutcome::Failed, PaymentFailureReason::TryAgainLater]] as [$outcome, $reason]) {
            $charge = $this->charge($provider, 'byCheckout', $this->reference('refund-'.$outcome->value), PaymentOutcome::Succeeded, null, $this->refundsEnd($outcome, $reason));
            $request = $this->refundOf($charge, $outcome->value, self::CHARGED);

            $first = $provider->refund($request);
            $again = $provider->refund($request);

            foreach ([$first, $again] as $answer) {
                $this->assertInstanceOf(PaymentRefund::class, $answer);
                $this->assertSame([$request->reference, $outcome, $reason], [$answer->reference, $answer->outcome, $answer->failureReason], "A refund that is {$outcome->value} says so, and so does its repeat.");
            }
            $this->assertSame($outcome === PaymentOutcome::Failed ? 0 : 1, $this->timesGivenBack($request->reference));
        }
    }

    public function test_a_hold_is_made_once_taken_once_and_never_past_what_it_holds(): void
    {
        $provider = $this->provider();
        if (! $provider instanceof PaymentAuthorizer || ! in_array(PaymentProviderAbility::AuthorizesWithoutCapture, $this->abilities(), true)) {
            $this->assertNotContains(PaymentProviderAbility::AuthorizesWithoutCapture, $this->abilities());

            return;
        }
        $hold = $this->holdRequest($provider);

        $held = $provider->authorize($hold);
        $heldAgain = $provider->authorize($hold);
        $read = $provider->readCharge($hold->reference);

        foreach ([$held, $heldAgain, $read] as $answer) {
            $this->assertInstanceOf(PaymentCharge::class, $answer);
            $this->assertSame([PaymentOutcome::Succeeded, false], [$answer->outcome, $answer->captured], 'A hold succeeds and is not taken.');
        }
        $this->assertInstanceOf(PaymentCharge::class, $held);
        $this->assertNotNull($held->providerReference);
        $this->assertSame([1, 0], [$this->timesTaken($hold->reference), $this->timesCaptured($hold->reference)], 'A hold asked twice is held once.');
        $refund = $provider->refund($this->refundOf($held, 'of-a-hold', self::CHARGED));
        $this->assertInstanceOf(Refusal::class, $refund, 'A hold not yet taken is never refunded.');
        $this->assertSame(RefusalCode::NotFound, $refund->code);
        $past = $provider->capture(new PaymentCaptureRequest($hold->reference, $this->reference('key-past'), $held->providerReference, new Money(self::CHARGED + 100, self::CURRENCY), new Money(self::CHARGED + 100, self::CURRENCY)));
        $this->assertInstanceOf(Refusal::class, $past, 'A capture of more than it holds is refused, whatever the request says was held.');
        $this->assertSame(0, $this->timesCaptured($hold->reference));
        $capture = new PaymentCaptureRequest($hold->reference, $this->reference('key-capture'), $held->providerReference, new Money(1500, self::CURRENCY), $held->amount);

        $taken = $provider->capture($capture);
        $takenAgain = $provider->capture($capture);
        $release = $provider->release($hold->reference, $held->providerReference);

        foreach ([$taken, $takenAgain] as $answer) {
            $this->assertInstanceOf(PaymentCharge::class, $answer);
            $this->assertSame([PaymentOutcome::Succeeded, true, 1500], [$answer->outcome, $answer->captured, $answer->amount->amount]);
        }
        $this->assertSame(1, $this->timesCaptured($hold->reference), 'A capture asked twice takes once.');
        $this->assertInstanceOf(Refusal::class, $release, 'A hold that was taken is never let go.');
        $this->assertSame(RefusalCode::Malformed, $release->code);
    }

    public function test_a_hold_let_go_stays_let_go_and_is_never_taken(): void
    {
        $provider = $this->provider();
        if (! $provider instanceof PaymentAuthorizer || ! in_array(PaymentProviderAbility::AuthorizesWithoutCapture, $this->abilities(), true)) {
            $this->assertNotContains(PaymentProviderAbility::AuthorizesWithoutCapture, $this->abilities());

            return;
        }
        $hold = $this->holdRequest($provider);
        $held = $provider->authorize($hold);
        $this->assertInstanceOf(PaymentCharge::class, $held);
        $this->assertNotNull($held->providerReference);

        $released = $provider->release($hold->reference, $held->providerReference);
        $releasedAgain = $provider->release($hold->reference, $held->providerReference);
        $read = $provider->readCharge($hold->reference);
        $heldAgain = $provider->authorize($hold);
        $taken = $provider->capture(new PaymentCaptureRequest($hold->reference, $this->reference('key-after-release'), $held->providerReference, $held->amount, $held->amount));
        $unknown = $provider->release($hold->reference, 'another-hold');

        $this->assertSame([true, true], [$released, $releasedAgain], 'Letting a hold go again answers the same.');
        foreach ([$read, $heldAgain] as $answer) {
            $this->assertInstanceOf(PaymentCharge::class, $answer);
            $this->assertSame([true, false], [$answer->released, $answer->captured], 'A hold let go is read as let go, and asking for it again holds nothing new.');
        }
        $this->assertInstanceOf(Refusal::class, $taken, 'A hold let go is never taken.');
        $this->assertInstanceOf(Refusal::class, $unknown);
        $this->assertSame(RefusalCode::NotFound, $unknown->code);
        $this->assertSame([1, 0], [$this->timesTaken($hold->reference), $this->timesCaptured($hold->reference)]);
        $neverSaved = $provider->authorize(new PaymentChargeRequest($this->reference('hold-unsaved'), $this->reference('key-hold-unsaved'), 'never-saved-'.strtr(bin2hex(random_bytes(8)), '0123456789', 'ghijklmnop'), new Money(self::CHARGED, self::CURRENCY), 'Conformance'));
        $this->assertInstanceOf(PaymentCharge::class, $neverSaved);
        $this->assertSame([PaymentOutcome::Failed, PaymentFailureReason::NeverWorks], [$neverSaved->outcome, $neverSaved->failureReason], 'A hold on a method it does not hold fails for good.');
    }

    public function test_a_subscription_ended_twice_answers_the_same(): void
    {
        $provider = $this->provider();
        $subscription = $this->runningSubscription();
        if (! $provider instanceof PaymentSubscriptionEnder || ! in_array(PaymentProviderAbility::EndsSubscriptions, $this->abilities(), true)) {
            $this->assertNull($subscription, 'A provider that does not end subscriptions names none to end.');

            return;
        }
        $this->assertNotNull($subscription);

        $ended = $provider->endSubscription($subscription);
        $endedAgain = $provider->endSubscription($subscription);
        $unknown = $provider->endSubscription('no-such-subscription');

        $this->assertSame([true, true], [$ended, $endedAgain]);
        $this->assertInstanceOf(Refusal::class, $unknown);
        $this->assertSame(RefusalCode::NotFound, $unknown->code);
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
            $this->assertInstanceOf(Refusal::class, $provider->chargeSavedMethod(new PaymentChargeRequest($this->reference('undeclared'), $this->reference('key-undeclared'), 'any-token', new Money(100, self::CURRENCY), 'A charge')));
        }
        $period = new PaymentPeriodRequest(new \DateTimeImmutable('@1700000000'), new \DateTimeImmutable('@1800000000'));
        $undeclared = $this->reference('undeclared');
        $calls = [
            PaymentProviderAbility::AdoptsSavedMethods->value => static fn (): mixed => $provider instanceof PaymentMethodAdopter ? $provider->listSavedMethods(new PaymentPageRequest) : null,
            PaymentProviderAbility::AuthorizesWithoutCapture->value => static fn (): mixed => $provider instanceof PaymentAuthorizer ? [
                $provider->authorize(new PaymentChargeRequest($undeclared, 'key-'.$undeclared, 'any-token', new Money(100, self::CURRENCY), 'A hold')),
                $provider->capture(new PaymentCaptureRequest($undeclared, 'key-'.$undeclared, 'undeclared', new Money(100, self::CURRENCY), new Money(100, self::CURRENCY))),
                $provider->release($undeclared, 'undeclared'),
            ] : null,
            PaymentProviderAbility::ReceivesHandedOverMethods->value => static fn (): mixed => $provider instanceof PaymentMethodReceiver ? $provider->readHandedOverMethod('undeclared') : null,
            PaymentProviderAbility::ReportsSettlements->value => static fn (): mixed => $provider instanceof PaymentSettlementReporter ? $provider->readSettlements($period) : null,
            PaymentProviderAbility::ReportsOutsidePayments->value => static fn (): mixed => $provider instanceof PaymentOutsideReporter ? $provider->readOutsidePayments($period) : null,
            PaymentProviderAbility::EndsSubscriptions->value => static fn (): mixed => $provider instanceof PaymentSubscriptionEnder ? $provider->endSubscription('undeclared') : null,
        ];
        foreach ($calls as $ability => $call) {
            if (in_array(PaymentProviderAbility::from($ability), $abilities, true)) {
                continue;
            }
            $answers = $call();
            foreach (is_array($answers) ? $answers : [$answers] as $answer) {
                $this->assertTrue($answer === null || $answer instanceof Refusal, "It does not declare {$ability}, so it refuses its calls.");
            }
        }
    }

    public function test_a_report_proven_and_processed_twice_is_named_alike_and_answers_the_same_report_at_the_charge_s_time(): void
    {
        $provider = $this->provider();
        $charge = $this->charge($provider, 'byCheckout', $this->reference('reported'), PaymentOutcome::Succeeded);
        $at = $charge->at->modify('+1 hour');
        $call = $this->chargeCall($charge, 'call-'.$charge->reference, $at);
        if ($call === null) {
            $this->assertNotInstanceOf(WebhookReceiver::class, $provider, 'A provider that receives calls says how its outside system sends one.');

            return;
        }
        $this->assertInstanceOf(WebhookReceiver::class, $provider);

        $first = $this->proven($provider, $call);
        $again = $this->proven($provider, $this->chargeCall($charge, 'call-'.$charge->reference, $at->modify('+30 seconds')) ?? $call);
        $stored = new IncomingCall($call->body, $call->contentType, [], $call->receivedAt);
        $processed = [$provider->process($stored), $provider->process($stored)];

        $this->assertSame([CallProofVerdict::Proven, CallProofVerdict::Proven], [$first->verdict, $again->verdict]);
        $this->assertSame([$first->recordKey, $first->senderCallId], [$again->recordKey, $again->senderCallId], 'The same call is named the same each time, so the door takes it once.');
        $this->assertContainsOnlyInstancesOf(ProcessedCall::class, $processed);
        $this->assertInstanceOf(ProcessedCall::class, $processed[0]);
        $this->assertInstanceOf(ProcessedCall::class, $processed[1]);
        $this->assertCount(1, $processed[0]->reports);
        $this->assertEquals($processed[0]->reports, $processed[1]->reports, 'Processing it again answers the same report, which the core takes once.');
        $report = $processed[0]->reports[0];
        $this->assertInstanceOf(PaymentReport::class, $report);
        $this->assertSame([$charge->reference, $charge->providerReference, PaymentOutcome::Succeeded], [$report->reference, $report->providerReference, $report->outcome]);
        $this->assertSame($charge->at->getTimestamp(), $report->at->getTimestamp(), 'A report carries the provider\'s own time for the charge, never the call\'s arrival, so reports are ordered as they happened.');
        $this->assertNotSame($at->getTimestamp(), $report->at->getTimestamp());
        $this->assertSame([self::CHARGED, self::CURRENCY], [$report->amount?->amount, $report->amount?->currency]);
    }

    /**
     * What the system finds of a call, by the path the subclass names: the door's answer for a provider
     * that proves at the door, which is then never ask back; for one that proves by asking back, the door
     * answers ask back naming a record, and the answer is that of asking back for the call as it was
     * stored, which names the same record when it proves the call.
     *
     * @param  WebhookReceiver  $receiver  The provider, receiving.
     * @param  IncomingCall  $call  The call as it arrives.
     */
    private function proven(WebhookReceiver $receiver, IncomingCall $call): CallProof
    {
        $atDoor = $receiver->prove($call);

        $this->assertInstanceOf(CallProof::class, $atDoor);
        if (! $this->provesByAskingBack()) {
            $this->assertNotSame(CallProofVerdict::AskBack, $atDoor->verdict, 'A provider that proves at the door answers proven or refused there.');

            return $atDoor;
        }
        $this->assertSame(CallProofVerdict::AskBack, $atDoor->verdict, 'A call proven by asking back is answered ask back at the door.');
        $askedBack = $receiver->askBack(new IncomingCall($call->body, $call->contentType, [], $call->receivedAt));

        $this->assertInstanceOf(CallProof::class, $askedBack);
        if ($askedBack->verdict === CallProofVerdict::Proven) {
            $this->assertSame($atDoor->recordKey, $askedBack->recordKey, 'A call proven by asking back is about the record the door named.');
        }

        return $askedBack;
    }

    /**
     * Make a call whose answer is to be lost: null when it threw, as it must; what it answered otherwise,
     * which fails the case that asked.
     *
     * @param  \Closure(): mixed  $call  The call.
     */
    private function answerOrThrow(\Closure $call): mixed
    {
        try {
            return $call();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * A reference of the test's own, of the shape of the system's own ids.
     *
     * @param  string  $stem  What it is for.
     */
    protected function reference(string $stem): string
    {
        return $stem.'-'.bin2hex(random_bytes(8));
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
     * Begin a checkout and make its completion, with an entry that ends it with an outcome, as the core
     * makes it: with the provider's own id for the checkout.
     *
     * @param  PaymentProvider  $provider  The provider.
     * @param  PaymentCheckoutRequest  $request  The checkout.
     * @param  PaymentOutcome  $outcome  How it is to end.
     * @param  ?PaymentFailureReason  $reason  Why, when it is to fail.
     * @param  array<string, mixed>  $extra  What the entry adds.
     */
    protected function completion(PaymentProvider $provider, PaymentCheckoutRequest $request, PaymentOutcome $outcome, ?PaymentFailureReason $reason = null, array $extra = []): PaymentCheckoutCompletion
    {
        $start = $provider->beginCheckout($request);
        $this->assertInstanceOf(PaymentCheckoutStart::class, $start);

        return new PaymentCheckoutCompletion($request->reference, $request->idempotencyKey, $request->amount, $request->saveMethod, $request->description, [...$this->entryFor($start, $outcome, $reason), ...$extra], $start->providerReference);
    }

    /**
     * The ways the provider charges: by checkout always, and by a saved method where it declares it.
     *
     * @return list<string>
     */
    private function ways(): array
    {
        return in_array(PaymentProviderAbility::ChargesSavedMethod, $this->abilities(), true) ? ['byCheckout', 'bySavedMethod'] : ['byCheckout'];
    }

    /**
     * Charge once, one way, with an outcome, and answer the charge.
     *
     * @param  PaymentProvider  $provider  The provider.
     * @param  string  $way  How: `byCheckout` or `bySavedMethod`.
     * @param  string  $reference  The charge's reference.
     * @param  PaymentOutcome  $outcome  How it is to end.
     * @param  ?PaymentFailureReason  $reason  Why, when it is to fail.
     * @param  array<string, mixed>  $extra  What the payer's entry adds.
     */
    private function charge(PaymentProvider $provider, string $way, string $reference, PaymentOutcome $outcome, ?PaymentFailureReason $reason = null, array $extra = []): PaymentCharge
    {
        return $this->sender($provider, $way, $reference, $outcome, $reason, $extra)();
    }

    /**
     * What sends one charge, one way, with an outcome: built once, so each time it is called the very same
     * request goes again, as a repeat after a lost answer does.
     *
     * @param  PaymentProvider  $provider  The provider.
     * @param  string  $way  How: `byCheckout` or `bySavedMethod`.
     * @param  string  $reference  The charge's reference.
     * @param  PaymentOutcome  $outcome  How it is to end.
     * @param  ?PaymentFailureReason  $reason  Why, when it is to fail.
     * @param  array<string, mixed>  $extra  What the payer's entry adds.
     * @return \Closure(): PaymentCharge
     */
    private function sender(PaymentProvider $provider, string $way, string $reference, PaymentOutcome $outcome, ?PaymentFailureReason $reason = null, array $extra = []): \Closure
    {
        if ($way === 'bySavedMethod') {
            $request = new PaymentChargeRequest($reference, 'key-'.$reference, $this->savedMethod($provider, $outcome, $reason, $extra), new Money(self::CHARGED, self::CURRENCY), 'Conformance');

            return function () use ($provider, $request): PaymentCharge {
                $charge = $provider->chargeSavedMethod($request);
                $this->assertInstanceOf(PaymentCharge::class, $charge);

                return $charge;
            };
        }
        $completion = $this->completion($provider, $this->checkout($reference, self::CHARGED), $outcome, $reason, $extra);

        return function () use ($provider, $completion): PaymentCharge {
            $outcomeOf = $provider->completeCheckout($completion);
            $this->assertInstanceOf(PaymentCheckoutOutcome::class, $outcomeOf);
            $this->assertNotNull($outcomeOf->charge);

            return $outcomeOf->charge;
        };
    }

    /**
     * The token of a method saved so that a charge to it ends with an outcome.
     *
     * @param  PaymentProvider  $provider  The provider.
     * @param  PaymentOutcome  $outcome  How a charge to it is to end.
     * @param  ?PaymentFailureReason  $reason  Why, when it is to fail.
     * @param  array<string, mixed>  $extra  What the payer's entry adds.
     */
    private function savedMethod(PaymentProvider $provider, PaymentOutcome $outcome, ?PaymentFailureReason $reason, array $extra = []): string
    {
        $request = $this->checkout($this->reference('method'), 0, true);
        $saved = $provider->completeCheckout($this->completion($provider, $request, PaymentOutcome::Succeeded, null, [...$this->chargesLater($outcome, $reason), ...$extra]));
        $this->assertInstanceOf(PaymentCheckoutOutcome::class, $saved);
        $this->assertNull($saved->charge, 'A checkout that charges nothing makes no charge.');
        $this->assertNotNull($saved->savedMethod);

        return $saved->savedMethod->token;
    }

    /**
     * A hold on a saved method that takes.
     *
     * @param  PaymentProvider  $provider  The provider.
     */
    private function holdRequest(PaymentProvider $provider): PaymentChargeRequest
    {
        $reference = $this->reference('hold');

        return new PaymentChargeRequest($reference, 'key-'.$reference, $this->savedMethod($provider, PaymentOutcome::Succeeded, null), new Money(self::CHARGED, self::CURRENCY), 'Conformance');
    }

    /**
     * A refund of a charge under a reference of its own.
     *
     * @param  PaymentCharge  $charge  The charge.
     * @param  string  $stem  What the refund is for.
     * @param  int  $amount  What it gives back.
     */
    private function refundOf(PaymentCharge $charge, string $stem, int $amount): PaymentRefundRequest
    {
        $this->assertNotNull($charge->providerReference);
        $reference = $this->reference('refund-'.$stem);

        return new PaymentRefundRequest($reference, 'key-'.$reference, $charge->reference, $charge->providerReference, new Money($amount, self::CURRENCY), $charge->amount);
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
