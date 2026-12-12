<?php

declare(strict_types=1);

namespace Tests\Support\Integrations\Conformance;

use App\Contracts\Capabilities\IncomingWebhook;
use App\Contracts\Capabilities\PaymentAuthorizer;
use App\Contracts\Capabilities\PaymentCaptureRequest;
use App\Contracts\Capabilities\PaymentCharge;
use App\Contracts\Capabilities\PaymentChargeMadeElsewhere;
use App\Contracts\Capabilities\PaymentChargeMadeElsewhereReader;
use App\Contracts\Capabilities\PaymentChargeRequest;
use App\Contracts\Capabilities\PaymentCheckoutCompletion;
use App\Contracts\Capabilities\PaymentCheckoutOutcome;
use App\Contracts\Capabilities\PaymentCheckoutRequest;
use App\Contracts\Capabilities\PaymentCheckoutStart;
use App\Contracts\Capabilities\PaymentInterface;
use App\Contracts\Capabilities\PaymentMethodAdopter;
use App\Contracts\Capabilities\PaymentMethodReceiver;
use App\Contracts\Capabilities\PaymentOutsideReporter;
use App\Contracts\Capabilities\PaymentPageRequest;
use App\Contracts\Capabilities\PaymentPeriodRequest;
use App\Contracts\Capabilities\PaymentRefund;
use App\Contracts\Capabilities\PaymentRefundRequest;
use App\Contracts\Capabilities\PaymentReport;
use App\Contracts\Capabilities\PaymentSettlementReporter;
use App\Contracts\Capabilities\PaymentSubscriptionEnder;
use App\Contracts\Capabilities\PaymentSubscriptionPayment;
use App\Contracts\Capabilities\PaymentSubscriptionPaymentPage;
use App\Contracts\Capabilities\PaymentSubscriptionPaymentReader;
use App\Contracts\Capabilities\PaymentTransactionReporter;
use App\Contracts\Capabilities\WebhookReceiver;
use App\Contracts\Capabilities\WebhookResult;
use App\Contracts\Capabilities\WebhookVerification;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\PaymentAbility;
use App\Enums\Integrations\PaymentFailureReason;
use App\Enums\Integrations\PaymentOutcome;
use App\Enums\Integrations\PaymentPresentationType;
use App\Enums\Integrations\PaymentReportType;
use App\Enums\Integrations\WebhookVerificationStatus;
use App\Support\Integrations\KeptCallCardCheck;
use App\Support\Integrations\PaymentCardDigits;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use PHPUnit\Framework\TestCase;

/**
 * The conformance suite of the `paymentInterface` contract (docs/design.md INT-5, section 8.2, PAY-16): a
 * payment plugin's own test extends it, and the plugin is accepted when it passes. It is all that
 * stands between a plugin and real money, so each rule of the contract is a test that a plugin
 * breaking it fails.
 *
 * A checkout begins as its manifest says it presents, completes into one charge and one saved method
 * however often the same completion is sent, and completes only from its own entry. Every way the
 * plugin charges (by checkout always, by a saved method where it declares it) takes the money once for
 * the same request sent again, is found by the system's own id after a lost answer, reports each failure
 * reason as itself and a pending charge as pending. A method removed, or never saved, is charged nothing
 * and fails for good. A refund gives back once, as counted at the outside system; in part only where it
 * declares it; never more than is left of its charge; and one that pends or fails says so and is
 * answered as it stands when asked again. Where it declares holding without taking, a hold is made once,
 * taken once and never past what it holds, is never taken once let go, is never let go once taken, and is
 * never refunded before it is taken; where it declares ending subscriptions, ending one twice answers the
 * same; where it declares reading subscription payments, a period is read a page at a time, each page of its
 * shape and each payment within the period, the same each time it is read, and a cursor it did not give is
 * refused as malformed. A plugin refuses each call its abilities leave out, and implements the calls of each ability it
 * declares; no method it saves holds a card number; and, for one that receives calls, a report proven and
 * processed twice is named alike and answers the same report, stamped with the charge's own time. The
 * report is proven by the path the subclass names ({@see provesByAskingBack()}): at the door, where the
 * door answers proven; or by asking back, where the door answers ask back for it, naming its record, and
 * asking back for the call as it was stored answers proven, for the same record, named by the sender's
 * id. Asking back has no age rule: a sender that signs nothing sends an event again for days until it is
 * answered, so the report arriving long after its charge is still proven, and a repeat is stopped by the
 * sender's id instead, which is why a report proven by asking back is never left unnamed. The call is
 * handed to asking back and to processing as the worker hands it: with its row's id as its idempotency
 * key, the same each time, and the headers its manifest keeps.
 *
 * A checkout completed for another amount than it was begun with, or asked to save a method it was begun
 * without, is refused and takes nothing; one completed, its method removed and completed again answers no
 * method or the one it saved, and saves none at its outside system, as counted there
 * ({@see methodsHeld()}). A refund that names a charge by another charge's id, or by an id the plugin
 * never gave, is not found and gives nothing back. Where the subclass can make its outside system act on a call and give no answer
 * ({@see losesNextAnswer()}), a charge, a completed checkout and a refund whose answer never came throw
 * and never answer a refusal, are found by the system's own id, and taken or given back no second time
 * when the same request is sent again.
 *
 * For one that receives calls, what is kept of a call reporting a charge ({@see WebhookReceiver::redact()})
 * is what asking back and processing are handed, as the system hands them; it holds nothing the card
 * check reads as a card's number and none of the details of a card the subclass says its call carries
 * ({@see neverKept()}), and processing it reports the charge. The same holds of each other type of call
 * the plugin reports ({@see sampleCalls()}), a saved card's among them where it updates saved cards:
 * what is kept of it holds nothing of a card but the display hints, and processing it gives as many
 * reports as the subclass says, which hold nothing never kept either.
 *
 * A hook that a subclass has not given fails the case that asks for it, in words that name the subclass,
 * and is never skipped.
 *
 * The subclass says how its payer's entry and its saved methods choose an outcome, and counts what its
 * outside system took, held, took of a hold and gave back, from the recorded answers it plays or from a
 * fake company.
 */
abstract class PaymentInterfaceConformance extends TestCase
{
    use FactCases;

    /**
     * The plugin under test, for what it says of itself.
     */
    #[\Override]
    protected function reportingPlugin(): object
    {
        return $this->plugin();
    }

    /** The currency the suite charges in. */
    protected const string CURRENCY = 'USD';

    /** What each charge of the suite takes, in minor units. */
    protected const int CHARGED = 1800;

    /** The most subscription payments the suite asks for on one page. */
    protected const int SUBSCRIPTION_PAGE_LIMIT = 1;

    /**
     * A plugin to try. Within one test each call answers from the same outside system.
     */
    abstract protected function plugin(): PaymentInterface;

    /**
     * The abilities its manifest declares.
     *
     * @return list<PaymentAbility>
     */
    abstract protected function abilities(): array;

    /**
     * How its manifest says it presents.
     */
    abstract protected function presents(): PaymentPresentationType;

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
     * The payment company's own id for a subscription it runs and has not ended; null for a
     * plugin that does not declare it ends subscriptions.
     */
    abstract protected function runningSubscription(): ?string;

    /**
     * A genuine call reporting a charge, as its outside system sends it; null for a plugin that
     * receives no calls.
     *
     * @param  PaymentCharge  $charge  The charge it reports.
     * @param  string  $callId  The call's own id at its sender.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    abstract protected function chargeCall(PaymentCharge $charge, string $callId, \DateTimeImmutable $at): ?IncomingWebhook;

    /**
     * How a plugin that receives calls proves a genuine call reporting a charge: false at the door, by
     * its signature; true by asking its outside system back, which signs nothing, so the door answers ask
     * back for it. False for a plugin that receives no calls.
     */
    abstract protected function provesByAskingBack(): bool;

    /**
     * The details of a card its call reporting a charge carries, as its outside system sends them, which
     * what is kept of the call must never hold: the card's first six digits, a fingerprint of it, the
     * cardholder's name, a billing address and a security code in any form, each as the call writes it.
     * None for a plugin that receives no calls.
     *
     * @return list<string>
     */
    abstract protected function neverKept(): array;

    /**
     * The headers its manifest keeps once a call is stored, by lower-case name; none for a plugin that
     * receives no calls.
     *
     * @return list<string>
     */
    abstract protected function keptHeaders(): array;

    /**
     * Make its outside system act on the next call of a type and give no answer: the money moves, and the
     * answer is lost on the way back. False where the subclass cannot, as one that plays recorded answers
     * that hold no such case; the cases that need it then say so and assert nothing more.
     *
     * @param  string  $call  The call: `completeCheckout`, `chargeSavedMethod` or `refund`.
     */
    protected function losesNextAnswer(string $call): bool
    {
        return false;
    }

    /**
     * The other types of call the plugin reports, beside the charge's ({@see chargeCall()}): one of each
     * type, a saved card's event among them where it reports one. Each entry is the call as it arrives,
     * the texts of it that are never kept, and how many reports processing what is kept of it gives.
     * Empty for a plugin that receives no calls.
     *
     * @return list<array{0: IncomingWebhook, 1: list<string>, 2: int}>
     */
    abstract protected function sampleCalls(): array;

    /**
     * How many saved methods its outside system holds now, as {@see timesTaken()} counts charges.
     */
    abstract protected function methodsHeld(): int;

    public function test_its_own_test_says_what_it_found_or_why_it_could_not_test(): void
    {
        $outcome = $this->plugin()->selfTest();

        $this->assertNotSame('', trim($outcome instanceof Refusal ? $outcome->message : $outcome->detail));
    }

    public function test_a_checkout_begins_as_its_manifest_says_it_presents_and_charges_nothing(): void
    {
        $request = $this->checkout($this->reference('begin'), 2500);

        $start = $this->plugin()->beginCheckout($request);

        $this->assertInstanceOf(PaymentCheckoutStart::class, $start);
        $this->assertSame($this->presents(), $start->presentation->type);
        if ($this->presents() === PaymentPresentationType::Redirect) {
            $this->assertNotNull($start->presentation->address);
        }
        $this->assertSame(0, $this->timesTaken($request->reference));
    }

    public function test_a_checkout_completed_twice_under_one_key_charges_once_and_saves_one_method(): void
    {
        $plugin = $this->plugin();
        $request = $this->checkout($this->reference('complete'), 2500, true);
        $completion = $this->completion($plugin, $request, PaymentOutcome::Succeeded);

        $first = $plugin->completeCheckout($completion);
        $again = $plugin->completeCheckout($completion);

        $this->assertInstanceOf(PaymentCheckoutOutcome::class, $first);
        $this->assertInstanceOf(PaymentCheckoutOutcome::class, $again);
        $this->assertNotNull($first->charge);
        $this->assertSame([PaymentOutcome::Succeeded, true, $request->reference, 2500, self::CURRENCY], [$first->charge->outcome, $first->charge->captured, $first->charge->reference, $first->charge->amount->amount, $first->charge->amount->currency], 'A checkout\'s charge is taken, never only held.');
        $this->assertSame($first->charge->companyReference, $again->charge?->companyReference);
        $this->assertSame(1, $this->timesTaken($request->reference));
        $this->assertNotNull($first->savedMethod, 'A checkout asked to save its method saves it.');
        $this->assertSame($first->savedMethod->token, $again->savedMethod?->token, 'The repeat answers the method the first saved, and saves no second one.');
        $this->assertFalse(PaymentCardDigits::otherText()->holds($first->savedMethod->token), 'A saved method is a token, never a card number (PAY-1).');
    }

    public function test_the_entry_of_one_checkout_completes_no_other_and_one_never_begun_completes_nothing(): void
    {
        $plugin = $this->plugin();
        $cheap = $this->checkout($this->reference('cheap'), 500);
        $dear = $this->checkout($this->reference('dear'), 5000);
        $cheapStart = $plugin->beginCheckout($cheap);
        $dearStart = $plugin->beginCheckout($dear);
        $this->assertInstanceOf(PaymentCheckoutStart::class, $cheapStart);
        $this->assertInstanceOf(PaymentCheckoutStart::class, $dearStart);
        $neverBegun = $this->checkout($this->reference('never-begun'), 5000);

        $crossed = $plugin->completeCheckout(new PaymentCheckoutCompletion($dear->reference, $dear->idempotencyKey, $dear->amount, false, $dear->description, $this->entryFor($cheapStart, PaymentOutcome::Succeeded), $dearStart->companyReference));
        $unbegun = $plugin->completeCheckout(new PaymentCheckoutCompletion($neverBegun->reference, $neverBegun->idempotencyKey, $neverBegun->amount, false, $neverBegun->description, $this->entryFor($dearStart, PaymentOutcome::Succeeded), $dearStart->companyReference));

        foreach ([$crossed, $unbegun] as $refused) {
            $this->assertInstanceOf(Refusal::class, $refused);
            $this->assertSame(RefusalCode::Malformed, $refused->code);
        }
        $this->assertSame([0, 0, 0], [$this->timesTaken($cheap->reference), $this->timesTaken($dear->reference), $this->timesTaken($neverBegun->reference)], 'An entry of another checkout takes nothing.');
    }

    public function test_a_checkout_completed_otherwise_than_it_was_begun_is_refused_and_takes_and_saves_nothing(): void
    {
        $plugin = $this->plugin();
        $cheap = $this->checkout($this->reference('begun-cheap'), 500);
        $cheapStart = $plugin->beginCheckout($cheap);
        $unsaved = $this->checkout($this->reference('begun-unsaved'), 500);
        $unsavedStart = $plugin->beginCheckout($unsaved);
        $this->assertInstanceOf(PaymentCheckoutStart::class, $cheapStart);
        $this->assertInstanceOf(PaymentCheckoutStart::class, $unsavedStart);

        $dearer = $plugin->completeCheckout(new PaymentCheckoutCompletion($cheap->reference, $cheap->idempotencyKey, new Money(5000, self::CURRENCY), false, $cheap->description, $this->entryFor($cheapStart, PaymentOutcome::Succeeded), $cheapStart->companyReference));
        $saving = $plugin->completeCheckout(new PaymentCheckoutCompletion($unsaved->reference, $unsaved->idempotencyKey, $unsaved->amount, true, $unsaved->description, $this->entryFor($unsavedStart, PaymentOutcome::Succeeded), $unsavedStart->companyReference));

        foreach (['for another amount' => $dearer, 'saving a method it was begun without' => $saving] as $how => $refused) {
            $this->assertInstanceOf(Refusal::class, $refused, "A checkout completed {$how} is refused.");
            $this->assertSame(RefusalCode::Malformed, $refused->code);
        }
        $this->assertSame([0, 0], [$this->timesTaken($cheap->reference), $this->timesTaken($unsaved->reference)], 'A checkout completed otherwise than it was begun takes nothing.');
        $asBegun = $plugin->completeCheckout(new PaymentCheckoutCompletion($unsaved->reference, $unsaved->idempotencyKey, $unsaved->amount, false, $unsaved->description, $this->entryFor($unsavedStart, PaymentOutcome::Succeeded), $unsavedStart->companyReference));
        $this->assertInstanceOf(PaymentCheckoutOutcome::class, $asBegun);
        $this->assertNull($asBegun->savedMethod, 'The refused completion saved nothing, and the one as begun saves nothing either.');
        $this->assertSame(1, $this->timesTaken($unsaved->reference));
    }

    public function test_a_checkout_completed_again_after_its_method_was_removed_saves_it_no_second_time(): void
    {
        $plugin = $this->plugin();
        $request = $this->checkout($this->reference('removed-then-repeated'), 0, true);
        $completion = $this->completion($plugin, $request, PaymentOutcome::Succeeded);

        $first = $plugin->completeCheckout($completion);
        $this->assertInstanceOf(PaymentCheckoutOutcome::class, $first);
        $this->assertNotNull($first->savedMethod);
        $token = $first->savedMethod->token;
        $this->assertTrue($plugin->removeMethod($token));
        $held = $this->methodsHeld();

        $repeat = $plugin->completeCheckout($completion);

        if (! $repeat instanceof Refusal) {
            $this->assertInstanceOf(PaymentCheckoutOutcome::class, $repeat);
            $this->assertTrue($repeat->savedMethod === null || $repeat->savedMethod->token === $token, 'A checkout completed again after its method was removed answers no method, or the one it saved, and saves none anew.');
        }
        $this->assertSame($held, $this->methodsHeld(), 'A checkout completed again after its method was removed saves no method at its outside system.');

        if (! in_array(PaymentAbility::ChargesSavedMethod, $this->abilities(), true)) {
            return;
        }
        $charge = $plugin->chargeSavedMethod(new PaymentChargeRequest($this->reference('after-repeat'), $this->reference('key-after-repeat'), $token, new Money(self::CHARGED, self::CURRENCY), 'Conformance'));
        $this->assertInstanceOf(PaymentCharge::class, $charge);
        $this->assertSame([PaymentOutcome::Failed, PaymentFailureReason::NeverWorks], [$charge->outcome, $charge->failureReason], 'A method removed stays removed when its completion is repeated: it fails for good.');
        $this->assertSame(0, $this->timesTaken($charge->reference));
    }

    public function test_a_call_the_outside_system_acted_on_and_never_answered_throws_is_found_and_is_never_done_twice(): void
    {
        $plugin = $this->plugin();
        if (! $this->losesNextAnswer('completeCheckout')) {
            $this->assertFalse($this->losesNextAnswer('refund'), 'The subclass cannot lose an answer, and says so for every call.');

            return;
        }
        $checkout = $this->completion($plugin, $this->checkout($this->reference('unanswered-checkout'), self::CHARGED), PaymentOutcome::Succeeded);
        $this->assertNull($this->answerOrThrow(fn (): mixed => $plugin->completeCheckout($checkout)), 'A completed checkout whose answer never came throws, and never answers a refusal.');
        $calls = ['completeCheckout' => [$checkout->reference, fn (): mixed => $plugin->completeCheckout($checkout)]];
        if (in_array(PaymentAbility::ChargesSavedMethod, $this->abilities(), true)) {
            $reference = $this->reference('unanswered-charge');
            $request = new PaymentChargeRequest($reference, 'key-'.$reference, $this->savedMethod($plugin, PaymentOutcome::Succeeded, null), new Money(self::CHARGED, self::CURRENCY), 'Conformance');
            $this->assertTrue($this->losesNextAnswer('chargeSavedMethod'));
            $this->assertNull($this->answerOrThrow(fn (): mixed => $plugin->chargeSavedMethod($request)), 'A charge whose answer never came throws, and never answers a refusal.');
            $calls['chargeSavedMethod'] = [$reference, fn (): mixed => $plugin->chargeSavedMethod($request)];
        }

        foreach ($calls as $call => [$reference, $send]) {
            $found = $plugin->readCharge($reference);
            $this->assertInstanceOf(PaymentCharge::class, $found, "The charge of {$call} whose answer never came is found by the system's own id.");
            $this->assertSame([PaymentOutcome::Succeeded, self::CHARGED, true], [$found->outcome, $found->amount->amount, $found->captured]);
            $repeated = $send();
            $this->assertNotInstanceOf(Refusal::class, $repeated, "The same {$call} sent again answers what was done.");
            $this->assertSame(1, $this->timesTaken($reference), "The same {$call} sent again after its answer never came takes nothing more.");
        }

        $refund = $this->refundOf($this->charge($plugin, 'byCheckout', $this->reference('unanswered-refunded'), PaymentOutcome::Succeeded), 'unanswered', self::CHARGED);
        $this->assertTrue($this->losesNextAnswer('refund'));
        $this->assertNull($this->answerOrThrow(fn (): mixed => $plugin->refund($refund)), 'A refund whose answer never came throws, and never answers a refusal.');
        $again = $plugin->refund($refund);
        $this->assertInstanceOf(PaymentRefund::class, $again, 'The same refund sent again answers the refund as it stands.');
        $this->assertSame([PaymentOutcome::Succeeded, self::CHARGED], [$again->outcome, $again->amount->amount]);
        $this->assertSame(1, $this->timesGivenBack($refund->reference), 'The same refund sent again after its answer never came gives back nothing more.');
    }

    public function test_a_charge_whose_answer_was_lost_is_found_by_the_system_s_own_id(): void
    {
        $plugin = $this->plugin();
        foreach ($this->ways() as $way) {
            $reference = $this->reference('lost-'.$way);
            $this->charge($plugin, $way, $reference, PaymentOutcome::Succeeded);

            $found = $plugin->readCharge($reference);
            $never = $plugin->readCharge($this->reference('never'));

            $this->assertInstanceOf(PaymentCharge::class, $found, "The answer was lost; the charge {$way} is found by the system's own id alone.");
            $this->assertSame([$reference, PaymentOutcome::Succeeded, self::CHARGED, true], [$found->reference, $found->outcome, $found->amount->amount, $found->captured]);
            $this->assertNotNull($found->companyReference);
            $this->assertNull($never, 'A reference nothing was charged under is not found.');
        }
    }

    public function test_the_same_charge_sent_again_after_a_lost_answer_takes_nothing_more(): void
    {
        $plugin = $this->plugin();
        foreach ($this->ways() as $way) {
            $reference = $this->reference('repeat-'.$way);
            $send = $this->sender($plugin, $way, $reference, PaymentOutcome::Succeeded);

            $first = $send();
            $repeated = $send();

            $this->assertSame([PaymentOutcome::Succeeded, PaymentOutcome::Succeeded], [$first->outcome, $repeated->outcome]);
            $this->assertSame($first->companyReference, $repeated->companyReference);
            $this->assertSame(1, $this->timesTaken($reference), "The same request {$way} sent again takes nothing more.");
        }
    }

    public function test_each_failure_reason_is_reported_as_itself_and_takes_nothing(): void
    {
        $plugin = $this->plugin();
        foreach ($this->ways() as $way) {
            foreach (PaymentFailureReason::cases() as $reason) {
                $reference = $this->reference($reason->value.'-'.$way);

                $charge = $this->charge($plugin, $way, $reference, PaymentOutcome::Failed, $reason);
                $read = $plugin->readCharge($reference);

                $this->assertSame([PaymentOutcome::Failed, $reason], [$charge->outcome, $charge->failureReason], "It reports {$reason->value} {$way} as itself.");
                $this->assertSame(0, $this->timesTaken($reference));
                $this->assertTrue($read === null || ($read instanceof PaymentCharge && $read->outcome === PaymentOutcome::Failed), 'A failed charge is never read back as taken.');
            }
        }
    }

    public function test_a_pending_charge_is_reported_and_read_as_pending(): void
    {
        $plugin = $this->plugin();
        foreach ($this->ways() as $way) {
            $reference = $this->reference('pending-'.$way);

            $charge = $this->charge($plugin, $way, $reference, PaymentOutcome::Pending);
            $read = $plugin->readCharge($reference);

            $this->assertSame(PaymentOutcome::Pending, $charge->outcome, "A pending charge {$way} is reported as pending.");
            $this->assertInstanceOf(PaymentCharge::class, $read);
            $this->assertSame(PaymentOutcome::Pending, $read->outcome);
        }
    }

    public function test_a_method_removed_or_never_saved_is_charged_nothing_and_fails_for_good(): void
    {
        $plugin = $this->plugin();
        $token = $this->savedMethod($plugin, PaymentOutcome::Succeeded, null);

        $this->assertTrue($plugin->removeMethod($token));
        $this->assertTrue($plugin->removeMethod($token), 'Removing it again answers the same.');
        if (! in_array(PaymentAbility::ChargesSavedMethod, $this->abilities(), true)) {
            return;
        }
        foreach (['removed' => $token, 'never-saved' => 'never-saved-'.self::randomPart(random_bytes(8))] as $stem => $method) {
            $request = new PaymentChargeRequest($this->reference($stem), $this->reference('key-'.$stem), $method, new Money(self::CHARGED, self::CURRENCY), 'Conformance');

            $charged = $plugin->chargeSavedMethod($request);
            $again = $plugin->chargeSavedMethod($request);

            foreach ([$charged, $again] as $answer) {
                $this->assertInstanceOf(PaymentCharge::class, $answer, "A charge to a method {$stem} is a failed charge, never a refusal.");
                $this->assertSame([PaymentOutcome::Failed, PaymentFailureReason::NeverWorks], [$answer->outcome, $answer->failureReason]);
            }
            $this->assertSame(0, $this->timesTaken($request->reference), "A method {$stem} is charged nothing.");
        }
    }

    public function test_a_charge_of_a_saved_method_is_taken_once_whether_or_not_it_is_recurring(): void
    {
        $plugin = $this->plugin();
        $this->assertFalse((new PaymentChargeRequest($this->reference('default'), $this->reference('key-default'), 'any-token', new Money(self::CHARGED, self::CURRENCY), 'Conformance'))->recurring, 'A charge is not recurring unless it is said to be.');
        if (! in_array(PaymentAbility::ChargesSavedMethod, $this->abilities(), true)) {
            return;
        }
        $token = $this->savedMethod($plugin, PaymentOutcome::Succeeded, null);
        $once = new PaymentChargeRequest($this->reference('once'), $this->reference('key-once'), $token, new Money(self::CHARGED, self::CURRENCY), 'Conformance');
        $recurring = new PaymentChargeRequest($this->reference('recurring'), $this->reference('key-recurring'), $token, new Money(self::CHARGED, self::CURRENCY), 'Conformance', true);

        foreach ([$once, $recurring] as $request) {
            $charged = $plugin->chargeSavedMethod($request);
            $again = $plugin->chargeSavedMethod($request);

            foreach ([$charged, $again] as $answer) {
                $this->assertInstanceOf(PaymentCharge::class, $answer);
                $this->assertSame([PaymentOutcome::Succeeded, $request->reference, self::CHARGED], [$answer->outcome, $answer->reference, $answer->amount->amount]);
            }
            $this->assertSame(1, $this->timesTaken($request->reference));
        }
    }

    public function test_a_refund_gives_back_once_however_often_it_is_asked(): void
    {
        $plugin = $this->plugin();
        foreach ($this->ways() as $way) {
            $charge = $this->charge($plugin, $way, $this->reference('refunded-'.$way), PaymentOutcome::Succeeded);
            $whole = $this->refundOf($charge, 'whole', self::CHARGED);

            $first = $plugin->refund($whole);
            $again = $plugin->refund($whole);

            $this->assertInstanceOf(PaymentRefund::class, $first);
            $this->assertInstanceOf(PaymentRefund::class, $again);
            $this->assertSame([$whole->reference, PaymentOutcome::Succeeded, self::CHARGED], [$first->reference, $first->outcome, $first->amount->amount]);
            $this->assertSame($first->companyReference, $again->companyReference);
            $this->assertSame(1, $this->timesGivenBack($whole->reference), "A refund {$way} asked twice under one reference gives back once.");
        }
    }

    public function test_a_refund_of_a_charge_it_did_not_take_is_not_found_and_gives_nothing_back(): void
    {
        $plugin = $this->plugin();
        $one = $this->charge($plugin, 'byCheckout', $this->reference('refunded-one'), PaymentOutcome::Succeeded);
        $other = $this->charge($plugin, 'byCheckout', $this->reference('refunded-other'), PaymentOutcome::Succeeded);
        $this->assertNotNull($other->companyReference);
        $crossed = $this->reference('refund-crossed');
        $neverGiven = $this->reference('refund-never-given');
        $requests = [
            'another charge\'s id' => new PaymentRefundRequest($crossed, 'key-'.$crossed, $one->reference, $other->companyReference, new Money(self::CHARGED, self::CURRENCY), $one->amount),
            'an id it never gave' => new PaymentRefundRequest($neverGiven, 'key-'.$neverGiven, $one->reference, 'never-given-'.self::randomPart(random_bytes(8)), new Money(self::CHARGED, self::CURRENCY), $one->amount),
        ];

        foreach ($requests as $how => $request) {
            $answer = $plugin->refund($request);

            $this->assertInstanceOf(Refusal::class, $answer, "A refund that names its charge by {$how} is refused: it did not take that charge.");
            $this->assertSame(RefusalCode::NotFound, $answer->code, "A refund that names its charge by {$how} is not found.");
            $this->assertSame(0, $this->timesGivenBack($request->reference), "A refund that names its charge by {$how} gives nothing back.");
        }
    }

    public function test_a_charge_made_elsewhere_is_given_back_once_by_its_company_s_id_where_it_is_declared(): void
    {
        $plugin = $this->plugin();
        $companyReference = $this->chargeMadeElsewhere(self::CHARGED);
        if (! in_array(PaymentAbility::RefundsChargesMadeElsewhere, $this->abilities(), true)) {
            $this->assertNull($companyReference, 'Only a plugin that declares it refunds a charge made elsewhere is given one to refund.');

            return;
        }
        $this->assertNotNull($companyReference, 'A plugin that declares it refunds a charge made elsewhere is given one by its test.');
        $whole = new Money(self::CHARGED, self::CURRENCY);
        $reference = $this->reference('refund-elsewhere');
        $request = new PaymentRefundRequest($reference, 'key-'.$reference, $this->reference('import-payment'), $companyReference, $whole, $whole, chargeMadeElsewhere: true);

        $first = $plugin->refund($request);
        $again = $plugin->refund($request);

        $this->assertInstanceOf(PaymentRefund::class, $first);
        $this->assertInstanceOf(PaymentRefund::class, $again);
        $this->assertSame([$reference, PaymentOutcome::Succeeded, self::CHARGED], [$first->reference, $first->outcome, $first->amount->amount]);
        $this->assertSame($first->companyReference, $again->companyReference);
        $this->assertSame(1, $this->timesGivenBack($reference), 'A charge made elsewhere asked twice under one reference gives back once.');

        $own = $this->charge($plugin, 'byCheckout', $this->reference('refunded-own'), PaymentOutcome::Succeeded);
        $this->assertNotNull($own->companyReference);
        $crossed = $this->reference('refund-own-as-elsewhere');
        $answer = $plugin->refund(new PaymentRefundRequest($crossed, 'key-'.$crossed, $this->reference('import-payment'), $own->companyReference, $whole, $own->amount, chargeMadeElsewhere: true));

        $this->assertInstanceOf(Refusal::class, $answer, 'A charge made through the system is never given back as one made elsewhere.');
        $this->assertSame(RefusalCode::NotFound, $answer->code);
        $this->assertSame(0, $this->timesGivenBack($crossed));
    }

    public function test_a_charge_made_elsewhere_is_read_by_its_company_s_id_and_one_made_here_says_so(): void
    {
        $plugin = $this->plugin();
        $companyReference = $this->chargeMadeElsewhere(self::CHARGED);
        if (! in_array(PaymentAbility::RefundsChargesMadeElsewhere, $this->abilities(), true)) {
            $this->assertNull($companyReference, 'Only a plugin that declares it refunds a charge made elsewhere is asked to read one.');

            return;
        }
        $this->assertInstanceOf(PaymentChargeMadeElsewhereReader::class, $plugin);
        $this->assertNotNull($companyReference);

        $read = $plugin->readChargeMadeElsewhere($companyReference);
        $own = $this->charge($plugin, 'byCheckout', $this->reference('read-own'), PaymentOutcome::Succeeded);
        $this->assertNotNull($own->companyReference);
        $ownRead = $plugin->readChargeMadeElsewhere($own->companyReference);

        $this->assertInstanceOf(PaymentChargeMadeElsewhere::class, $read);
        $this->assertSame([$companyReference, self::CHARGED, self::CURRENCY, PaymentOutcome::Succeeded, false, false], [$read->companyReference, $read->amount->amount, $read->amount->currency, $read->outcome, $read->voided, $read->madeHere]);
        $this->assertInstanceOf(PaymentChargeMadeElsewhere::class, $ownRead);
        $this->assertTrue($ownRead->madeHere, 'A charge the system made carries one of its ids.');
        $this->assertNull($plugin->readChargeMadeElsewhere($this->unknownCompanyReference()), 'An id the company has no charge of reads as none.');
    }

    public function test_a_charge_made_elsewhere_is_given_back_only_where_it_was_taken_whole_and_not_voided(): void
    {
        $plugin = $this->plugin();
        if (! in_array(PaymentAbility::RefundsChargesMadeElsewhere, $this->abilities(), true)) {
            $this->assertNull($this->chargeMadeElsewhereAs(self::CHARGED, 'voided'));

            return;
        }
        $whole = new Money(self::CHARGED, self::CURRENCY);
        $other = $this->chargeMadeElsewhere(self::CHARGED);
        $this->assertNotNull($other);
        $cases = [
            'charged another amount' => [$other, new Money(self::CHARGED + 100, self::CURRENCY)],
            'voided' => [$this->chargeMadeElsewhereAs(self::CHARGED, 'voided'), $whole],
            'not taken' => [$this->chargeMadeElsewhereAs(self::CHARGED, 'notTaken'), $whole],
        ];
        foreach ($cases as $how => [$companyReference, $charged]) {
            $this->assertNotNull($companyReference, "A plugin that declares it refunds a charge made elsewhere is given one {$how}.");
            $reference = $this->reference('refund-elsewhere-'.str_replace(' ', '-', $how));
            $answer = $plugin->refund(new PaymentRefundRequest($reference, 'key-'.$reference, $this->reference('import-payment'), $companyReference, $whole, $charged, chargeMadeElsewhere: true));

            $this->assertInstanceOf(Refusal::class, $answer, "A charge made elsewhere {$how} is not given back.");
            $this->assertSame(RefusalCode::NotFound, $answer->code, $how);
            $this->assertSame(0, $this->timesGivenBack($reference), "A charge made elsewhere {$how} gives nothing back.");
        }
    }

    public function test_a_part_refund_is_made_only_where_it_is_declared(): void
    {
        $plugin = $this->plugin();
        $charge = $this->charge($plugin, 'byCheckout', $this->reference('part-refunded'), PaymentOutcome::Succeeded);

        $request = $this->refundOf($charge, 'part', 500);

        $part = $plugin->refund($request);

        if (in_array(PaymentAbility::RefundsInPart, $this->abilities(), true)) {
            $this->assertInstanceOf(PaymentRefund::class, $part);
            $this->assertSame([PaymentOutcome::Succeeded, 500], [$part->outcome, $part->amount->amount]);
            $this->assertSame(1, $this->timesGivenBack($part->reference));
        } else {
            $this->assertInstanceOf(Refusal::class, $part, 'A plugin that does not refund in part refuses a part refund.');
            $this->assertSame(0, $this->timesGivenBack($request->reference));
        }
    }

    public function test_a_refund_of_more_than_is_left_fails_for_good_and_gives_nothing_back(): void
    {
        $plugin = $this->plugin();
        $charge = $this->charge($plugin, 'byCheckout', $this->reference('over-refunded'), PaymentOutcome::Succeeded);
        $inPart = in_array(PaymentAbility::RefundsInPart, $this->abilities(), true);
        $first = $plugin->refund($this->refundOf($charge, 'first', $inPart ? 1000 : self::CHARGED));
        $this->assertInstanceOf(PaymentRefund::class, $first);
        $this->assertSame(PaymentOutcome::Succeeded, $first->outcome);
        $beyond = $this->refundOf($charge, 'beyond', $inPart ? 1000 : self::CHARGED);

        $refused = $plugin->refund($beyond);
        $again = $plugin->refund($beyond);

        foreach ([$refused, $again] as $answer) {
            $this->assertInstanceOf(PaymentRefund::class, $answer, 'A refund past what is left is a failed refund, never a refusal.');
            $this->assertSame([PaymentOutcome::Failed, PaymentFailureReason::NeverWorks], [$answer->outcome, $answer->failureReason]);
        }
        $this->assertSame(0, $this->timesGivenBack($beyond->reference), 'Nothing past what is left of the charge is given back.');
    }

    public function test_a_refund_that_pends_or_fails_says_so_and_is_answered_as_it_stands_when_asked_again(): void
    {
        $plugin = $this->plugin();
        foreach ([[PaymentOutcome::Pending, null], [PaymentOutcome::Failed, PaymentFailureReason::TryAgainLater]] as [$outcome, $reason]) {
            $charge = $this->charge($plugin, 'byCheckout', $this->reference('refund-'.$outcome->value), PaymentOutcome::Succeeded, null, $this->refundsEnd($outcome, $reason));
            $request = $this->refundOf($charge, $outcome->value, self::CHARGED);

            $first = $plugin->refund($request);
            $again = $plugin->refund($request);

            foreach ([$first, $again] as $answer) {
                $this->assertInstanceOf(PaymentRefund::class, $answer);
                $this->assertSame([$request->reference, $outcome, $reason], [$answer->reference, $answer->outcome, $answer->failureReason], "A refund that is {$outcome->value} says so, and so does its repeat.");
            }
            $this->assertSame($outcome === PaymentOutcome::Failed ? 0 : 1, $this->timesGivenBack($request->reference));
        }
    }

    public function test_a_hold_is_made_once_taken_once_and_never_past_what_it_holds(): void
    {
        $plugin = $this->plugin();
        if (! $plugin instanceof PaymentAuthorizer || ! in_array(PaymentAbility::AuthorizesWithoutCapture, $this->abilities(), true)) {
            $this->assertNotContains(PaymentAbility::AuthorizesWithoutCapture, $this->abilities());

            return;
        }
        $hold = $this->holdRequest($plugin);

        $held = $plugin->authorize($hold);
        $heldAgain = $plugin->authorize($hold);
        $read = $plugin->readCharge($hold->reference);

        foreach ([$held, $heldAgain, $read] as $answer) {
            $this->assertInstanceOf(PaymentCharge::class, $answer);
            $this->assertSame([PaymentOutcome::Succeeded, false], [$answer->outcome, $answer->captured], 'A hold succeeds and is not taken.');
        }
        $this->assertInstanceOf(PaymentCharge::class, $held);
        $this->assertNotNull($held->companyReference);
        $this->assertSame([1, 0], [$this->timesTaken($hold->reference), $this->timesCaptured($hold->reference)], 'A hold asked twice is held once.');
        $refund = $plugin->refund($this->refundOf($held, 'of-a-hold', self::CHARGED));
        $this->assertInstanceOf(Refusal::class, $refund, 'A hold not yet taken is never refunded.');
        $this->assertSame(RefusalCode::NotFound, $refund->code);
        $past = $plugin->capture(new PaymentCaptureRequest($hold->reference, $this->reference('key-past'), $held->companyReference, new Money(self::CHARGED + 100, self::CURRENCY), new Money(self::CHARGED + 100, self::CURRENCY)));
        $this->assertInstanceOf(Refusal::class, $past, 'A capture of more than it holds is refused, whatever the request says was held.');
        $this->assertSame(0, $this->timesCaptured($hold->reference));
        $capture = new PaymentCaptureRequest($hold->reference, $this->reference('key-capture'), $held->companyReference, new Money(1500, self::CURRENCY), $held->amount);

        $taken = $plugin->capture($capture);
        $takenAgain = $plugin->capture($capture);
        $release = $plugin->release($hold->reference, $held->companyReference);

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
        $plugin = $this->plugin();
        if (! $plugin instanceof PaymentAuthorizer || ! in_array(PaymentAbility::AuthorizesWithoutCapture, $this->abilities(), true)) {
            $this->assertNotContains(PaymentAbility::AuthorizesWithoutCapture, $this->abilities());

            return;
        }
        $hold = $this->holdRequest($plugin);
        $held = $plugin->authorize($hold);
        $this->assertInstanceOf(PaymentCharge::class, $held);
        $this->assertNotNull($held->companyReference);

        $released = $plugin->release($hold->reference, $held->companyReference);
        $releasedAgain = $plugin->release($hold->reference, $held->companyReference);
        $read = $plugin->readCharge($hold->reference);
        $heldAgain = $plugin->authorize($hold);
        $taken = $plugin->capture(new PaymentCaptureRequest($hold->reference, $this->reference('key-after-release'), $held->companyReference, $held->amount, $held->amount));
        $unknown = $plugin->release($hold->reference, 'another-hold');

        $this->assertSame([true, true], [$released, $releasedAgain], 'Letting a hold go again answers the same.');
        foreach ([$read, $heldAgain] as $answer) {
            $this->assertInstanceOf(PaymentCharge::class, $answer);
            $this->assertSame([true, false], [$answer->released, $answer->captured], 'A hold let go is read as let go, and asking for it again holds nothing new.');
        }
        $this->assertInstanceOf(Refusal::class, $taken, 'A hold let go is never taken.');
        $this->assertInstanceOf(Refusal::class, $unknown);
        $this->assertSame(RefusalCode::NotFound, $unknown->code);
        $this->assertSame([1, 0], [$this->timesTaken($hold->reference), $this->timesCaptured($hold->reference)]);
        $neverSaved = $plugin->authorize(new PaymentChargeRequest($this->reference('hold-unsaved'), $this->reference('key-hold-unsaved'), 'never-saved-'.self::randomPart(random_bytes(8)), new Money(self::CHARGED, self::CURRENCY), 'Conformance'));
        $this->assertInstanceOf(PaymentCharge::class, $neverSaved);
        $this->assertSame([PaymentOutcome::Failed, PaymentFailureReason::NeverWorks], [$neverSaved->outcome, $neverSaved->failureReason], 'A hold on a method it does not hold fails for good.');
    }

    public function test_a_subscription_ended_twice_answers_the_same(): void
    {
        $plugin = $this->plugin();
        $subscription = $this->runningSubscription();
        if (! $plugin instanceof PaymentSubscriptionEnder || ! in_array(PaymentAbility::EndsSubscriptions, $this->abilities(), true)) {
            $this->assertNull($subscription, 'A plugin that does not end subscriptions names none to end.');

            return;
        }
        $this->assertNotNull($subscription);

        $ended = $plugin->endSubscription($subscription);
        $endedAgain = $plugin->endSubscription($subscription);
        $unknown = $plugin->endSubscription('no-such-subscription');

        $this->assertSame([true, true], [$ended, $endedAgain]);
        $this->assertInstanceOf(Refusal::class, $unknown);
        $this->assertSame(RefusalCode::NotFound, $unknown->code);
    }

    public function test_subscription_payments_are_read_a_page_at_a_time_the_same_each_time_and_a_cursor_it_did_not_give_is_malformed(): void
    {
        $plugin = $this->plugin();
        $period = $this->subscriptionPaymentsTaken();
        if (! in_array(PaymentAbility::ReadsSubscriptionPayments, $this->abilities(), true)) {
            $this->assertNull($period, 'A plugin that does not read subscription payments is given none to read.');

            return;
        }
        $this->assertNotNull($period, static::class.' declares it reads subscription payments, so it gives payments to read.');
        $this->assertInstanceOf(PaymentSubscriptionPaymentReader::class, $plugin);

        [$payments, $pages] = $this->subscriptionPaymentsRead($plugin, $period);
        [$again] = $this->subscriptionPaymentsRead($plugin, $period);
        $foreign = $plugin->readSubscriptionPayments(new PaymentPeriodRequest($period->from, $period->until, new PaymentPageRequest('not-a-cursor-it-gave', self::SUBSCRIPTION_PAGE_LIMIT)));

        $this->assertGreaterThanOrEqual(2, count($payments), 'The period holds the payments it was given.');
        $this->assertGreaterThan(1, $pages, 'The period is read over more than one page.');
        foreach ($payments as $payment) {
            $this->assertTrue($payment->at >= $period->from && $payment->at < $period->until, 'A payment read is one taken within the period.');
        }
        $this->assertEquals($payments, $again, 'A period read twice answers the same.');
        $this->assertInstanceOf(Refusal::class, $foreign);
        $this->assertSame(RefusalCode::Malformed, $foreign->code, 'A cursor it did not give is refused as malformed.');
    }

    public function test_a_plugin_refuses_each_call_its_abilities_leave_out_and_implements_each_it_declares(): void
    {
        $plugin = $this->plugin();
        $abilities = $this->abilities();
        foreach (PaymentAbility::cases() as $ability) {
            $interface = $ability->interface();
            if ($interface !== null && in_array($ability, $abilities, true)) {
                $this->assertInstanceOf($interface, $plugin, "It declares {$ability->value}, so it implements its calls.");
            }
        }
        if (! in_array(PaymentAbility::ChargesSavedMethod, $abilities, true)) {
            $this->assertInstanceOf(Refusal::class, $plugin->chargeSavedMethod(new PaymentChargeRequest($this->reference('undeclared'), $this->reference('key-undeclared'), 'any-token', new Money(100, self::CURRENCY), 'A charge')));
        }
        $period = new PaymentPeriodRequest(new \DateTimeImmutable('@1700000000'), new \DateTimeImmutable('@1800000000'));
        $undeclared = $this->reference('undeclared');
        $calls = [
            PaymentAbility::AdoptsSavedMethods->value => static fn (): mixed => $plugin instanceof PaymentMethodAdopter ? $plugin->listSavedMethods(new PaymentPageRequest) : null,
            PaymentAbility::AuthorizesWithoutCapture->value => static fn (): mixed => $plugin instanceof PaymentAuthorizer ? [
                $plugin->authorize(new PaymentChargeRequest($undeclared, 'key-'.$undeclared, 'any-token', new Money(100, self::CURRENCY), 'A hold')),
                $plugin->capture(new PaymentCaptureRequest($undeclared, 'key-'.$undeclared, 'undeclared', new Money(100, self::CURRENCY), new Money(100, self::CURRENCY))),
                $plugin->release($undeclared, 'undeclared'),
            ] : null,
            PaymentAbility::ReceivesHandedOverMethods->value => static fn (): mixed => $plugin instanceof PaymentMethodReceiver ? $plugin->readHandedOverMethod('undeclared') : null,
            PaymentAbility::ReportsSettlements->value => static fn (): mixed => $plugin instanceof PaymentSettlementReporter ? $plugin->readSettlements($period) : null,
            PaymentAbility::ReportsOutsidePayments->value => static fn (): mixed => $plugin instanceof PaymentOutsideReporter ? $plugin->readOutsidePayments($period) : null,
            PaymentAbility::ReportsTransactions->value => static fn (): mixed => $plugin instanceof PaymentTransactionReporter ? $plugin->readTransactions($period) : null,
            PaymentAbility::ReadsSubscriptionPayments->value => static fn (): mixed => $plugin instanceof PaymentSubscriptionPaymentReader ? $plugin->readSubscriptionPayments($period) : null,
            PaymentAbility::EndsSubscriptions->value => static fn (): mixed => $plugin instanceof PaymentSubscriptionEnder ? $plugin->endSubscription('undeclared') : null,
        ];
        foreach ($calls as $ability => $call) {
            if (in_array(PaymentAbility::from($ability), $abilities, true)) {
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
        $plugin = $this->plugin();
        $charge = $this->charge($plugin, 'byCheckout', $this->reference('reported'), PaymentOutcome::Succeeded);
        $at = $charge->at->modify('+1 hour');
        $call = $this->chargeCall($charge, 'call-'.$charge->reference, $at);
        if ($call === null) {
            $this->assertNotInstanceOf(WebhookReceiver::class, $plugin, 'A plugin that receives calls says how its outside system sends one.');

            return;
        }
        $this->assertInstanceOf(WebhookReceiver::class, $plugin);

        $first = $this->proven($plugin, $call);
        $again = $this->proven($plugin, $this->chargeCall($charge, 'call-'.$charge->reference, $at->modify('+30 seconds')) ?? $call);
        $stored = $this->kept($plugin, $call);
        $processed = [$plugin->handle($stored), $plugin->handle($stored)];

        $this->assertSame([WebhookVerificationStatus::Verified, WebhookVerificationStatus::Verified], [$first->status, $again->status]);
        if ($this->provesByAskingBack()) {
            $this->assertNotNull($first->eventId, 'A report proven by asking back is named, since no age rule stops it being posted again.');
        }
        $this->assertSame([$first->recordKey, $first->eventId], [$again->recordKey, $again->eventId], 'The same call is named the same each time, so the door takes it once.');
        $this->assertContainsOnlyInstancesOf(WebhookResult::class, $processed);
        $this->assertInstanceOf(WebhookResult::class, $processed[0]);
        $this->assertInstanceOf(WebhookResult::class, $processed[1]);
        $this->assertCount(1, $processed[0]->reports);
        $this->assertEquals($processed[0]->reports, $processed[1]->reports, 'Processing it again answers the same report, which the core takes once.');
        $report = $processed[0]->reports[0];
        $this->assertInstanceOf(PaymentReport::class, $report);
        $this->assertSame([$charge->reference, $charge->companyReference, PaymentOutcome::Succeeded], [$report->reference, $report->companyReference, $report->outcome]);
        $this->assertSame($charge->at->getTimestamp(), $report->at->getTimestamp(), 'A report carries the payment company\'s own time for the charge, never the call\'s arrival, so reports are ordered as they happened.');
        $this->assertNotSame($at->getTimestamp(), $report->at->getTimestamp());
        $this->assertSame([self::CHARGED, self::CURRENCY], [$report->amount?->amount, $report->amount?->currency]);
    }

    public function test_what_is_kept_of_a_call_reporting_a_charge_holds_nothing_of_its_card_but_the_hints_and_reports_the_charge(): void
    {
        $plugin = $this->plugin();
        $charge = $this->charge($plugin, 'byCheckout', $this->reference('kept'), PaymentOutcome::Succeeded);
        $call = $this->chargeCall($charge, 'call-'.$charge->reference, $charge->at->modify('+1 hour'));
        if ($call === null) {
            $this->assertSame([], $this->neverKept(), 'A plugin that receives no calls keeps nothing of one.');

            return;
        }
        $this->assertInstanceOf(WebhookReceiver::class, $plugin);
        $this->assertNotSame([], $this->neverKept(), 'A plugin that receives calls says what of a card its call carries.');
        $this->assertSame(WebhookVerificationStatus::Verified, $this->proven($plugin, $call)->status);

        $kept = $this->kept($plugin, $call);

        $this->assertFalse(PaymentCardDigits::otherText()->holds($kept->body), 'What is kept of a call holds what could be a card\'s number.');
        foreach ($this->neverKept() as $text) {
            $this->assertStringContainsString($text, $call->body, 'A detail never kept is one the call carries.');
            $this->assertStringNotContainsString($text, $kept->body, 'What is kept of a call holds a detail of a card that is never kept.');
        }
        $processed = $plugin->handle($kept);
        $this->assertInstanceOf(WebhookResult::class, $processed);
        $this->assertCount(1, $processed->reports);
        $report = $processed->reports[0];
        $this->assertInstanceOf(PaymentReport::class, $report);
        $this->assertSame([$charge->reference, $charge->companyReference, PaymentOutcome::Succeeded, self::CHARGED], [$report->reference, $report->companyReference, $report->outcome, $report->amount?->amount], 'What is kept of a call reports the charge.');
    }

    public function test_what_is_kept_of_each_other_type_of_call_holds_nothing_of_a_card_but_the_hints_and_is_reported(): void
    {
        $plugin = $this->plugin();
        $samples = $this->sampleCalls();
        if (! $plugin instanceof WebhookReceiver) {
            $this->assertSame([], $samples, 'A plugin that receives no calls gives no sample of one.');

            return;
        }
        $this->assertNotSame([], $samples, 'A plugin that receives calls gives a sample of each other type of call it reports.');
        $types = [];

        foreach ($samples as $index => [$call, $never, $reports]) {
            $this->assertSame(WebhookVerificationStatus::Verified, $this->proven($plugin, $call, false)->status, "Sample call {$index} is proven.");
            $kept = $this->kept($plugin, $call);

            $this->assertFalse(KeptCallCardCheck::holds($kept->body, $call, $plugin), "What is kept of sample call {$index} holds what could be a card's number, read as the guard reads it.");
            foreach ($never as $text) {
                $this->assertStringContainsString($text, $call->body, "A detail never kept is one sample call {$index} carries.");
                $this->assertStringNotContainsString($text, $kept->body, "What is kept of sample call {$index} holds a detail of a card that is never kept.");
            }
            $processed = $plugin->handle($kept);
            $this->assertInstanceOf(WebhookResult::class, $processed, "What is kept of sample call {$index} is processed.");
            $this->assertCount($reports, $processed->reports, "What is kept of sample call {$index} gives the reports the call gives.");
            foreach ($processed->reports as $report) {
                if ($report instanceof PaymentReport) {
                    $types[] = $report->type;
                }
                $written = json_encode($report, JSON_THROW_ON_ERROR);
                $this->assertFalse(PaymentCardDigits::otherText()->holds($written), "A report of sample call {$index} holds what could be a card's number.");
                foreach ($never as $text) {
                    $this->assertStringNotContainsString($text, $written, "A report of sample call {$index} holds a detail of a card that is never kept.");
                }
            }
        }
        if (in_array(PaymentAbility::UpdatesExpiredCards, $this->abilities(), true)) {
            $this->assertContains(PaymentReportType::MethodUpdated, $types, 'A plugin that updates saved cards gives a sample of a saved card\'s event.');
        }
    }

    /**
     * A call as the worker hands it once it is stored: what the plugin keeps of it, asked as the door asks
     * it of the call as it arrived, with its type, the headers its manifest keeps, and its row's id as the
     * idempotency key, the same each time it is handed.
     *
     * @param  WebhookReceiver  $receiver  The plugin, receiving.
     * @param  IncomingWebhook  $call  The call as it arrives.
     */
    protected function kept(WebhookReceiver $receiver, IncomingWebhook $call): IncomingWebhook
    {
        $kept = $receiver->redact($call);

        $this->assertIsString($kept, 'A plugin says what is kept of a call it took.');

        return new IncomingWebhook($kept, $call->contentType, array_intersect_key($call->headers, array_flip($this->keptHeaders())), $call->receivedAt, 'StoredCallRow00000000001');
    }

    /**
     * What the system finds of a call, by the path the subclass names for a call reporting a charge: the
     * door's answer for a plugin that proves at the door, which is then never ask back; for one that
     * proves by asking back, the door answers ask back naming a record, and the answer is that of asking
     * back for the call as it was stored, which names the same record when it proves the call. A sample of
     * another type of call goes by the path its door answers, since one plugin may prove one type at the
     * door and ask back for another, as one that takes both signed calls and unsigned ones of an older
     * type does.
     *
     * @param  WebhookReceiver  $receiver  The plugin, receiving.
     * @param  IncomingWebhook  $call  The call as it arrives.
     * @param  bool  $ofACharge  True for a call reporting a charge, false for a sample of another type.
     */
    private function proven(WebhookReceiver $receiver, IncomingWebhook $call, bool $ofACharge = true): WebhookVerification
    {
        $atDoor = $receiver->verify($call);

        $this->assertInstanceOf(WebhookVerification::class, $atDoor);
        $byAskingBack = $ofACharge ? $this->provesByAskingBack() : $atDoor->status === WebhookVerificationStatus::VerifyWithSender;
        if (! $byAskingBack) {
            $this->assertNotSame(WebhookVerificationStatus::VerifyWithSender, $atDoor->status, 'A plugin that proves at the door answers proven or refused there.');

            return $atDoor;
        }
        $this->assertSame(WebhookVerificationStatus::VerifyWithSender, $atDoor->status, 'A call proven by asking back is answered ask back at the door.');
        $askedBack = $receiver->verifyWithSender($this->kept($receiver, $call));

        $this->assertInstanceOf(WebhookVerification::class, $askedBack);
        if ($askedBack->status === WebhookVerificationStatus::Verified) {
            $this->assertSame($atDoor->recordKey, $askedBack->recordKey, 'A call proven by asking back is about the record the door named.');
            $this->assertNotNull($askedBack->eventId, 'A call proven by asking back names the sender\'s id for it.');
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
        return $stem.'-'.self::randomPart(random_bytes(8));
    }

    /**
     * The random part of an id of the suite's own: the bytes in hex with each digit written as a letter
     * (0 as g to 9 as p), so no run of digits in it, however the bytes fall, reads as a card's number and
     * a run of the suite never fails by chance.
     *
     * @param  string  $bytes  The random bytes.
     */
    public static function randomPart(string $bytes): string
    {
        return strtr(bin2hex($bytes), '0123456789', 'ghijklmnop');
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
            'state-'.self::randomPart(random_bytes(12)),
        );
    }

    /**
     * Begin a checkout and make its completion, with an entry that ends it with an outcome, as the core
     * makes it: with the payment company's own id for the checkout.
     *
     * @param  PaymentInterface  $plugin  The plugin.
     * @param  PaymentCheckoutRequest  $request  The checkout.
     * @param  PaymentOutcome  $outcome  How it is to end.
     * @param  ?PaymentFailureReason  $reason  Why, when it is to fail.
     * @param  array<string, mixed>  $extra  What the entry adds.
     */
    protected function completion(PaymentInterface $plugin, PaymentCheckoutRequest $request, PaymentOutcome $outcome, ?PaymentFailureReason $reason = null, array $extra = []): PaymentCheckoutCompletion
    {
        $start = $plugin->beginCheckout($request);
        $this->assertInstanceOf(PaymentCheckoutStart::class, $start);

        return new PaymentCheckoutCompletion($request->reference, $request->idempotencyKey, $request->amount, $request->saveMethod, $request->description, [...$this->entryFor($start, $outcome, $reason), ...$extra], $start->companyReference);
    }

    /**
     * The ways the plugin charges: by checkout always, and by a saved method where it declares it.
     *
     * @return list<string>
     */
    private function ways(): array
    {
        return in_array(PaymentAbility::ChargesSavedMethod, $this->abilities(), true) ? ['byCheckout', 'bySavedMethod'] : ['byCheckout'];
    }

    /**
     * Charge once, one way, with an outcome, and answer the charge.
     *
     * @param  PaymentInterface  $plugin  The plugin.
     * @param  string  $way  How: `byCheckout` or `bySavedMethod`.
     * @param  string  $reference  The charge's reference.
     * @param  PaymentOutcome  $outcome  How it is to end.
     * @param  ?PaymentFailureReason  $reason  Why, when it is to fail.
     * @param  array<string, mixed>  $extra  What the payer's entry adds.
     */
    private function charge(PaymentInterface $plugin, string $way, string $reference, PaymentOutcome $outcome, ?PaymentFailureReason $reason = null, array $extra = []): PaymentCharge
    {
        return $this->sender($plugin, $way, $reference, $outcome, $reason, $extra)();
    }

    /**
     * What sends one charge, one way, with an outcome: built once, so each time it is called the very same
     * request goes again, as a repeat after a lost answer does.
     *
     * @param  PaymentInterface  $plugin  The plugin.
     * @param  string  $way  How: `byCheckout` or `bySavedMethod`.
     * @param  string  $reference  The charge's reference.
     * @param  PaymentOutcome  $outcome  How it is to end.
     * @param  ?PaymentFailureReason  $reason  Why, when it is to fail.
     * @param  array<string, mixed>  $extra  What the payer's entry adds.
     * @return \Closure(): PaymentCharge
     */
    private function sender(PaymentInterface $plugin, string $way, string $reference, PaymentOutcome $outcome, ?PaymentFailureReason $reason = null, array $extra = []): \Closure
    {
        if ($way === 'bySavedMethod') {
            $request = new PaymentChargeRequest($reference, 'key-'.$reference, $this->savedMethod($plugin, $outcome, $reason, $extra), new Money(self::CHARGED, self::CURRENCY), 'Conformance');

            return function () use ($plugin, $request): PaymentCharge {
                $charge = $plugin->chargeSavedMethod($request);
                $this->assertInstanceOf(PaymentCharge::class, $charge);

                return $charge;
            };
        }
        $completion = $this->completion($plugin, $this->checkout($reference, self::CHARGED), $outcome, $reason, $extra);

        return function () use ($plugin, $completion): PaymentCharge {
            $outcomeOf = $plugin->completeCheckout($completion);
            $this->assertInstanceOf(PaymentCheckoutOutcome::class, $outcomeOf);
            $this->assertNotNull($outcomeOf->charge);

            return $outcomeOf->charge;
        };
    }

    /**
     * The token of a method saved so that a charge to it ends with an outcome.
     *
     * @param  PaymentInterface  $plugin  The plugin.
     * @param  PaymentOutcome  $outcome  How a charge to it is to end.
     * @param  ?PaymentFailureReason  $reason  Why, when it is to fail.
     * @param  array<string, mixed>  $extra  What the payer's entry adds.
     */
    private function savedMethod(PaymentInterface $plugin, PaymentOutcome $outcome, ?PaymentFailureReason $reason, array $extra = []): string
    {
        $request = $this->checkout($this->reference('method'), 0, true);
        $saved = $plugin->completeCheckout($this->completion($plugin, $request, PaymentOutcome::Succeeded, null, [...$this->chargesLater($outcome, $reason), ...$extra]));
        $this->assertInstanceOf(PaymentCheckoutOutcome::class, $saved);
        $this->assertNull($saved->charge, 'A checkout that charges nothing makes no charge.');
        $this->assertNotNull($saved->savedMethod);

        return $saved->savedMethod->token;
    }

    /**
     * A hold on a saved method that takes.
     *
     * @param  PaymentInterface  $plugin  The plugin.
     */
    private function holdRequest(PaymentInterface $plugin): PaymentChargeRequest
    {
        $reference = $this->reference('hold');

        return new PaymentChargeRequest($reference, 'key-'.$reference, $this->savedMethod($plugin, PaymentOutcome::Succeeded, null), new Money(self::CHARGED, self::CURRENCY), 'Conformance');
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
        $this->assertNotNull($charge->companyReference);
        $reference = $this->reference('refund-'.$stem);

        return new PaymentRefundRequest($reference, 'key-'.$reference, $charge->reference, $charge->companyReference, new Money($amount, self::CURRENCY), $charge->amount);
    }

    /**
     * A charge the payment company made before the system, which carries none of the system's ids, taken
     * whole in the suite's currency: the company's own id for it. Null for a plugin that does not declare
     * {@see PaymentAbility::RefundsChargesMadeElsewhere}; a plugin that declares it gives one.
     *
     * @param  int  $amount  What it took, in minor units.
     */
    protected function chargeMadeElsewhere(int $amount): ?string
    {
        return null;
    }

    /**
     * A charge the payment company made before the system that is not as one to give back, in the suite's
     * currency: `voided`, taken and voided since, or `notTaken`, which failed. Null for a plugin that does
     * not declare {@see PaymentAbility::RefundsChargesMadeElsewhere}; a plugin that declares it gives one.
     *
     * @param  int  $amount  What it charged, in minor units.
     * @param  string  $as  `voided` or `notTaken`.
     */
    protected function chargeMadeElsewhereAs(int $amount, string $as): ?string
    {
        return null;
    }

    /**
     * Payments the payment company took for the subscriptions it runs itself, at least two, made at its
     * outside system so that a read of the period, {@see SUBSCRIPTION_PAGE_LIMIT} to a page, takes more than
     * one page: the period that holds them. Null for a plugin that does not declare
     * {@see PaymentAbility::ReadsSubscriptionPayments}; a plugin that declares it gives one.
     */
    protected function subscriptionPaymentsTaken(): ?PaymentPeriodRequest
    {
        return null;
    }

    /**
     * Every payment a period answers, following its cursors, with how many pages it took; at most a hundred.
     *
     * @param  PaymentSubscriptionPaymentReader  $plugin  The plugin.
     * @param  PaymentPeriodRequest  $period  The period.
     * @return array{0: list<PaymentSubscriptionPayment>, 1: int}
     */
    private function subscriptionPaymentsRead(PaymentSubscriptionPaymentReader $plugin, PaymentPeriodRequest $period): array
    {
        $payments = [];
        $cursor = null;
        for ($pages = 1; $pages <= 100; $pages++) {
            $page = $plugin->readSubscriptionPayments(new PaymentPeriodRequest($period->from, $period->until, new PaymentPageRequest($cursor, self::SUBSCRIPTION_PAGE_LIMIT)));
            $this->assertInstanceOf(PaymentSubscriptionPaymentPage::class, $page, 'Each page of a period is read.');
            $this->assertLessThanOrEqual(self::SUBSCRIPTION_PAGE_LIMIT, count($page->payments), 'A page holds no more than its limit.');
            array_push($payments, ...$page->payments);
            if ($page->nextCursor === null) {
                return [$payments, $pages];
            }
            $cursor = $page->nextCursor;
        }
        $this->fail('A period of a few payments ends within a hundred pages.');
    }

    /**
     * An id of the payment company's form that it holds no charge under.
     */
    protected function unknownCompanyReference(): string
    {
        return 'unknown'.bin2hex(random_bytes(6));
    }

    /**
     * What the payer's entry adds, at saving, so later charges to the method end with an outcome. A
     * plugin whose saved methods take their later outcome from somewhere else answers nothing.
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
