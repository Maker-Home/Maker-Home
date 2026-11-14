<?php

declare(strict_types=1);

namespace Providers\PayPal\Tests;

use App\Contracts\Capabilities\PaymentCharge;
use App\Contracts\Capabilities\PaymentCheckoutCompletion;
use App\Contracts\Capabilities\PaymentCheckoutOutcome;
use App\Contracts\Capabilities\PaymentCheckoutRequest;
use App\Contracts\Capabilities\PaymentCheckoutStart;
use App\Contracts\Capabilities\PaymentRefund;
use App\Contracts\Capabilities\PaymentRefundRequest;
use App\Contracts\Capabilities\ProviderFailure;
use App\Contracts\Capabilities\ProviderTimedOut;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\PaymentFailureReason;
use App\Enums\Integrations\PaymentMethodKind;
use App\Enums\Integrations\PaymentOutcome;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use PHPUnit\Framework\TestCase;
use Providers\PayPal\PayPalSettings;

/**
 * One-time payments on PayPal's own pages (docs/design.md section 8.2, R247, PAY-16): the payer is sent
 * away with the checkout's state on both ways back, comes back and pays once however often the checkout
 * is completed, can turn back and try again on the same order, and completes only the checkout begun,
 * as it was begun, from that checkout's own return. A payment PayPal turns down is a failed charge; one
 * PayPal turned away without acting is refused as not done; and one PayPal may have acted on, failing on
 * its side or out of reach, is never answered as not done, and a repeat takes once.
 */
final class PayPalCheckoutTest extends TestCase
{
    private const string RETURN = 'https://frontend.example.org/checkout/return';

    private const string CANCEL = 'https://frontend.example.org/checkout/cancel';

    private const string STATE = 'Zq3x9KfT2mWbN8vRpL4s';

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
     * A payer sent away and returned completes once.
     */
    public function test_a_payer_sent_away_and_returned_completes_once(): void
    {
        $provider = $this->harness->provider();
        $request = $this->checkout('chk:Qm7aXz2Lp9Rt4Vb1Nc8D');

        $start = $provider->beginCheckout($request);
        $this->assertInstanceOf(PaymentCheckoutStart::class, $start);
        $orderId = (string) $start->providerReference;
        $this->harness->paypal->approve($orderId);
        $back = ['state' => self::STATE, 'token' => $orderId, 'PayerID' => 'LPLWNMTBWMFAY'];
        $first = $provider->completeCheckout($this->completion($request, $start, $back));
        $again = $this->harness->provider()->completeCheckout($this->completion($request, $start, $back));

        $this->assertSame('https://www.sandbox.paypal.com/checkoutnow?token='.$orderId, $start->presentation->address);
        $created = $this->harness->paypal->requestsTo('POST', PayPalSettings::API['sandbox'].'/v2/checkout/orders')[0];
        $this->assertSame([$request->idempotencyKey], $created->header('PayPal-Request-Id'));
        $this->assertSame(self::RETURN.'?state='.self::STATE, $created->data()['payment_source']['paypal']['experience_context']['return_url']);
        $this->assertSame(self::CANCEL.'?state='.self::STATE, $created->data()['payment_source']['paypal']['experience_context']['cancel_url']);
        $this->assertSame('chk,Qm7aXz2Lp9Rt4Vb1Nc8D', $created->data()['purchase_units'][0]['custom_id'], 'The reference is kept as a refund\'s custom_id can hold it.');
        $this->assertSame(['currency_code' => 'USD', 'value' => '25.00'], $created->data()['purchase_units'][0]['amount']);
        $this->assertInstanceOf(PaymentCheckoutOutcome::class, $first);
        $this->assertInstanceOf(PaymentCheckoutOutcome::class, $again);
        $this->assertSame([PaymentOutcome::Succeeded, $request->reference, 2500], [$first->charge?->outcome, $first->charge?->reference, $first->charge?->amount->amount]);
        $this->assertSame($first->charge?->providerReference, $again->charge?->providerReference);
        $this->assertSame(1, $this->harness->paypal->timesTaken($request->reference));
        $this->assertCount(1, $this->harness->paypal->requestsTo('POST', PayPalSettings::API['sandbox'].'/v2/checkout/orders/'.$orderId.'/capture'), 'The second completion reads the captured order and captures nothing.');
    }

    /**
     * One who cancels leaves the checkout open to a retry on the same order.
     */
    public function test_one_who_cancels_leaves_the_checkout_open_to_a_retry_on_the_same_order(): void
    {
        $provider = $this->harness->provider();
        $request = $this->checkout('chk-cancel-retry-0001');
        $first = $provider->beginCheckout($request);
        $this->assertInstanceOf(PaymentCheckoutStart::class, $first);

        $retry = $this->harness->provider()->beginCheckout($request);
        $this->assertInstanceOf(PaymentCheckoutStart::class, $retry);
        $this->harness->paypal->approve((string) $retry->providerReference);
        $paid = $this->harness->provider()->completeCheckout($this->completion($request, $retry, ['state' => self::STATE]));

        $this->assertSame($first->providerReference, $retry->providerReference, 'Turning back leaves the order open, and the retry goes on with it.');
        $this->assertSame($first->presentation->address, $retry->presentation->address);
        $this->assertCount(1, $this->harness->paypal->orders());
        $this->assertInstanceOf(PaymentCheckoutOutcome::class, $paid);
        $this->assertSame(PaymentOutcome::Succeeded, $paid->charge?->outcome);
        $this->assertSame(1, $this->harness->paypal->timesTaken($request->reference));
    }

    /**
     * A checkout PayPal let run out is begun on a new order.
     */
    public function test_a_checkout_paypal_let_run_out_is_begun_on_a_new_order(): void
    {
        $request = $this->checkout('chk-ran-out-0001');
        $first = $this->harness->provider()->beginCheckout($request);
        $this->assertInstanceOf(PaymentCheckoutStart::class, $first);
        $this->harness->paypal->letRunOut((string) $first->providerReference);

        $again = $this->harness->provider()->beginCheckout($request);

        $this->assertInstanceOf(PaymentCheckoutStart::class, $again);
        $this->assertNotSame($first->providerReference, $again->providerReference);
        $created = $this->harness->paypal->requestsTo('POST', PayPalSettings::API['sandbox'].'/v2/checkout/orders');
        $this->assertSame([$request->idempotencyKey.':again:'.$first->providerReference], $created[1]->header('PayPal-Request-Id'), 'A new order is not answered by the old one\'s key.');
    }

    /**
     * A checkout completed before the payer approved fails for the payer to act and takes nothing.
     */
    public function test_a_checkout_completed_before_the_payer_approved_fails_for_the_payer_to_act_and_takes_nothing(): void
    {
        $provider = $this->harness->provider();
        $request = $this->checkout('chk-not-approved-0001');
        $start = $provider->beginCheckout($request);
        $this->assertInstanceOf(PaymentCheckoutStart::class, $start);

        $outcome = $provider->completeCheckout($this->completion($request, $start, ['state' => self::STATE]));

        $this->assertInstanceOf(PaymentCheckoutOutcome::class, $outcome);
        $this->assertSame([PaymentOutcome::Failed, PaymentFailureReason::PayerMustAct], [$outcome->charge?->outcome, $outcome->charge?->failureReason]);
        $this->assertSame([], $this->harness->paypal->requestsTo('POST', PayPalSettings::API['sandbox'].'/v2/checkout/orders/'.$start->providerReference.'/capture'));
    }

    /**
     * A return from another checkout, or naming none, completes nothing.
     */
    public function test_a_return_from_another_checkout_or_naming_none_completes_nothing(): void
    {
        $provider = $this->harness->provider();
        $request = $this->checkout('chk-other-return-0001');
        $other = $this->checkout('chk-other-checkout-0001');
        $start = $provider->beginCheckout($request);
        $otherStart = $provider->beginCheckout($other);
        $this->assertInstanceOf(PaymentCheckoutStart::class, $start);
        $this->assertInstanceOf(PaymentCheckoutStart::class, $otherStart);
        $this->harness->paypal->approve((string) $start->providerReference);
        $this->harness->paypal->approve((string) $otherStart->providerReference);
        $completion = $this->completion($request, $start, []);

        $answers = [
            'its query names another order' => $provider->completeCheckout($this->completion($request, $start, ['token' => (string) $otherStart->providerReference])),
            'it names another checkout' => $provider->completeCheckout($this->completion($request, $otherStart, ['token' => (string) $start->providerReference])),
            'its query names none' => $provider->completeCheckout(new PaymentCheckoutCompletion($request->reference, $completion->idempotencyKey, $request->amount, false, $request->description, ['state' => self::STATE], $start->providerReference)),
            'it names none' => $provider->completeCheckout(new PaymentCheckoutCompletion($request->reference, $completion->idempotencyKey, $request->amount, false, $request->description, $completion->entry)),
        ];

        foreach ($answers as $case => $answer) {
            $this->assertInstanceOf(Refusal::class, $answer, $case);
            $this->assertSame(RefusalCode::Malformed, $answer->code, $case);
        }
        $this->assertSame([0, 0], [$this->harness->paypal->timesTaken($request->reference), $this->harness->paypal->timesTaken($other->reference)]);
        $this->assertSame([], $this->harness->paypal->requestsTo('POST', PayPalSettings::API['sandbox'].'/v2/checkout/orders/'.$start->providerReference.'/capture'), 'PayPal is not asked to capture.');
    }

    /**
     * A checkout completed otherwise than it was begun, or never begun, completes nothing.
     */
    public function test_a_checkout_completed_otherwise_than_it_was_begun_or_never_begun_completes_nothing(): void
    {
        $provider = $this->harness->provider();
        $request = $this->checkout('chk-begun-otherwise-0001');
        $start = $provider->beginCheckout($request);
        $this->assertInstanceOf(PaymentCheckoutStart::class, $start);
        $this->harness->paypal->approve((string) $start->providerReference);
        $back = ['token' => (string) $start->providerReference];

        $answers = [
            'another amount' => $provider->completeCheckout(new PaymentCheckoutCompletion($request->reference, 'capture-'.$request->reference, new Money(500, 'USD'), false, $request->description, $back, $start->providerReference)),
            'another saving' => $provider->completeCheckout(new PaymentCheckoutCompletion($request->reference, 'capture-'.$request->reference, $request->amount, true, $request->description, $back, $start->providerReference)),
            'never begun' => $provider->completeCheckout(new PaymentCheckoutCompletion('chk-never-begun-0001', 'capture-chk-never-begun-0001', $request->amount, false, $request->description, $back, $start->providerReference)),
            'begun again otherwise' => $provider->beginCheckout(new PaymentCheckoutRequest($request->reference, $request->idempotencyKey, $request->amount, true, $request->description, self::RETURN, self::CANCEL, self::STATE)),
        ];

        foreach ($answers as $case => $answer) {
            $this->assertInstanceOf(Refusal::class, $answer, $case);
            $this->assertSame(RefusalCode::Malformed, $answer->code, $case);
        }
        $this->assertSame(0, $this->harness->paypal->timesTaken($request->reference));
    }

    /**
     * PayPal failing before anything is sent is refused as not done and a repeat takes once.
     */
    public function test_paypal_failing_before_anything_is_sent_is_refused_as_not_done_and_a_repeat_takes_once(): void
    {
        $request = $this->checkout('chk-failing-0001');
        $start = $this->harness->provider()->beginCheckout($request);
        $this->assertInstanceOf(PaymentCheckoutStart::class, $start);
        $this->harness->paypal->approve((string) $start->providerReference);
        $this->harness->paypal->failing = true;

        $failed = $this->harness->provider()->completeCheckout($this->completion($request, $start, []));
        $sent = $this->harness->paypal->requestsTo('POST', PayPalSettings::API['sandbox'].'/v2/checkout/orders/'.$start->providerReference.'/capture');
        $this->harness->paypal->failing = false;
        $read = $this->harness->provider()->readCharge($request->reference);
        $repeated = $this->harness->provider()->completeCheckout($this->completion($request, $start, []));

        $this->assertInstanceOf(Refusal::class, $failed);
        $this->assertSame(RefusalCode::Unavailable, $failed->code);
        $this->assertSame([], $sent, 'PayPal failed at the access token, and nothing else was sent.');
        $this->assertNull($read, 'Nothing was taken, so the charge is not found.');
        $this->assertInstanceOf(PaymentCheckoutOutcome::class, $repeated);
        $this->assertSame(PaymentOutcome::Succeeded, $repeated->charge?->outcome);
        $this->assertSame(1, $this->harness->paypal->timesTaken($request->reference));
    }

    /**
     * A capture PayPal may have made is never answered as not done and a repeat takes once.
     */
    public function test_a_capture_paypal_may_have_made_is_never_answered_as_not_done_and_a_repeat_takes_once(): void
    {
        foreach (['afterTaking' => 1, 'beforeTaking' => 0] as $fault => $takenFirst) {
            $request = $this->checkout('chk-capture-'.$fault.'-0001');
            $provider = $this->harness->provider();
            $start = $provider->beginCheckout($request);
            $this->assertInstanceOf(PaymentCheckoutStart::class, $start);
            $this->harness->paypal->approve((string) $start->providerReference);
            $this->harness->paypal->captureFault = $fault;

            try {
                $provider->completeCheckout($this->completion($request, $start, []));
                $this->fail("A capture PayPal failed on ({$fault}) is answered.");
            } catch (ProviderFailure) {
                $this->assertSame($takenFirst, $this->harness->paypal->timesTaken($request->reference));
            }
            $repeated = $provider->completeCheckout($this->completion($request, $start, []));

            $this->assertInstanceOf(PaymentCheckoutOutcome::class, $repeated, $fault);
            $this->assertSame(PaymentOutcome::Succeeded, $repeated->charge?->outcome, $fault);
            $this->assertSame(1, $this->harness->paypal->timesTaken($request->reference), "The repeat after a capture that failed {$fault} takes once.");
        }
    }

    /**
     * A capture PayPal turned away over its limit is refused as not done and takes nothing.
     */
    public function test_a_capture_paypal_turned_away_over_its_limit_is_refused_as_not_done_and_takes_nothing(): void
    {
        $request = $this->checkout('chk-capture-limited-0001');
        $provider = $this->harness->provider();
        $start = $provider->beginCheckout($request);
        $this->assertInstanceOf(PaymentCheckoutStart::class, $start);
        $this->harness->paypal->approve((string) $start->providerReference);
        $this->harness->paypal->captureFault = 'limited';

        $limited = $provider->completeCheckout($this->completion($request, $start, []));

        $this->assertInstanceOf(Refusal::class, $limited);
        $this->assertSame(RefusalCode::Unavailable, $limited->code);
        $this->assertSame(0, $this->harness->paypal->timesTaken($request->reference));
    }

    /**
     * Removing a saved account when PayPal fails on its side is never answered as not done.
     */
    public function test_removing_a_saved_account_when_paypal_fails_on_its_side_is_never_answered_as_not_done(): void
    {
        $provider = $this->harness->provider();
        $this->assertTrue($provider->removeMethod('vnosuchaccount0001'), 'An account PayPal does not have is removed already.');
        $this->harness->paypal->failing = true;

        $this->expectException(ProviderFailure::class);

        $provider->removeMethod('vanyaccount00000001');
    }

    /**
     * Paypal out of reach is a time out and never an answer.
     */
    public function test_paypal_out_of_reach_is_a_time_out_and_never_an_answer(): void
    {
        $this->harness->paypal->unreachable = true;

        $this->expectException(ProviderTimedOut::class);

        $this->harness->provider()->beginCheckout($this->checkout('chk-unreachable-0001'));
    }

    /**
     * A fault of a call about a saved account names no token and no credential.
     */
    public function test_a_fault_of_a_call_about_a_saved_account_names_no_token_and_no_credential(): void
    {
        $token = 'v8kk8451tsecretaccount';
        $provider = $this->harness->provider();
        $provider->beginCheckout($this->checkout('chk-token-then-fail-0001'));
        $this->harness->paypal->unreachable = true;
        $faults = [];
        try {
            $provider->removeMethod($token);
        } catch (ProviderTimedOut $timedOut) {
            $faults[] = $timedOut->getMessage();
        }
        $this->harness->paypal->unreachable = false;
        $this->harness->paypal->failing = true;
        try {
            $provider->removeMethod($token);
        } catch (ProviderFailure $failure) {
            $faults[] = $failure->getMessage();
        }

        $this->assertCount(2, $faults);
        foreach ($faults as $fault) {
            foreach ([$token, RecordedPayPal::CLIENT_SECRET, RecordedPayPal::ACCESS_TOKEN, RecordedPayPal::CLIENT_ID] as $secret) {
                $this->assertStringNotContainsString($secret, $fault);
            }
        }
        $this->assertStringContainsString('DELETE /v3/vault/payment-tokens/{id}', $faults[0] ?? '', 'The call is named by its shape.');
        $this->assertSame([], $this->harness->log->entries(), 'Nothing is logged.');
    }

    /**
     * A pending capture is read as pending with PayPal's reason.
     */
    public function test_a_pending_capture_is_read_as_pending_with_paypal_s_reason(): void
    {
        $request = $this->checkout('chk-pending-0001');
        $start = $this->harness->provider()->beginCheckout($request);
        $this->assertInstanceOf(PaymentCheckoutStart::class, $start);
        $this->harness->paypal->approve((string) $start->providerReference);
        $this->harness->paypal->endWith((string) $start->providerReference, 'PENDING');

        $this->harness->provider()->completeCheckout($this->completion($request, $start, []));
        $read = $this->harness->provider()->readCharge($request->reference);

        $this->assertInstanceOf(PaymentCharge::class, $read);
        $this->assertSame([PaymentOutcome::Pending, 'PENDING ECHECK'], [$read->outcome, $read->detail]);
    }

    /**
     * A checkout that only saves keeps the payer's account in the vault.
     */
    public function test_a_checkout_that_only_saves_keeps_the_payer_s_account_in_the_vault(): void
    {
        $provider = $this->harness->provider();
        $request = new PaymentCheckoutRequest('chk-save-only-0001', 'key-chk-save-only-0001', new Money(0, 'USD'), true, 'Save an account', self::RETURN, self::CANCEL, self::STATE);
        $start = $provider->beginCheckout($request);
        $this->assertInstanceOf(PaymentCheckoutStart::class, $start);
        $this->harness->paypal->approve((string) $start->providerReference);

        $saved = $provider->completeCheckout(new PaymentCheckoutCompletion($request->reference, $request->idempotencyKey, $request->amount, true, $request->description, ['state' => self::STATE, 'approval_token_id' => (string) $start->providerReference, 'approval_session_id' => 'AS-'.$start->providerReference], $start->providerReference));

        $this->assertStringStartsWith('https://www.sandbox.paypal.com/agreements/approve', (string) $start->presentation->address);
        $this->assertInstanceOf(PaymentCheckoutOutcome::class, $saved);
        $this->assertNull($saved->charge);
        $this->assertSame([PaymentMethodKind::PaymentAccount, 'PayPal', null], [$saved->savedMethod?->kind, $saved->savedMethod?->brand, $saved->savedMethod?->lastFour]);
    }

    /**
     * A refund already made under its reference is answered without asking again.
     */
    public function test_a_refund_already_made_under_its_reference_is_answered_without_asking_again(): void
    {
        $request = $this->checkout('chk-refund-made-0001');
        $start = $this->harness->provider()->beginCheckout($request);
        $this->assertInstanceOf(PaymentCheckoutStart::class, $start);
        $this->harness->paypal->approve((string) $start->providerReference);
        $paid = $this->harness->provider()->completeCheckout($this->completion($request, $start, []));
        $this->assertInstanceOf(PaymentCheckoutOutcome::class, $paid);
        $capture = (string) $paid->charge?->providerReference;
        $refund = new PaymentRefundRequest('ref:Ab12Cd34Ef56Gh78', 'key-ref-Ab12Cd34Ef56', $request->reference, $capture, new Money(1000, 'USD'), new Money(2500, 'USD'));

        $first = $this->harness->provider()->refund($refund);
        $again = $this->harness->provider()->refund(new PaymentRefundRequest('ref:Ab12Cd34Ef56Gh78', 'key-ref-other-0001', $request->reference, $capture, new Money(1000, 'USD'), new Money(2500, 'USD')));

        $this->assertInstanceOf(PaymentRefund::class, $first);
        $this->assertInstanceOf(PaymentRefund::class, $again);
        $this->assertSame([PaymentOutcome::Succeeded, 1000], [$first->outcome, $first->amount->amount]);
        $this->assertSame($first->providerReference, $again->providerReference);
        $this->assertCount(1, $this->harness->paypal->requestsTo('POST', PayPalSettings::API['sandbox'].'/v2/payments/captures/'.$capture.'/refund'), 'The repeat found its refund on the order and asked for none.');
        $this->assertSame(1, $this->harness->paypal->timesGivenBack($refund->reference));
    }

    /**
     * A refund past what is left of its capture never works and gives nothing back.
     */
    public function test_a_refund_past_what_is_left_of_its_capture_never_works_and_gives_nothing_back(): void
    {
        $request = $this->checkout('chk-refund-refused-0001');
        $start = $this->harness->provider()->beginCheckout($request);
        $this->assertInstanceOf(PaymentCheckoutStart::class, $start);
        $this->harness->paypal->approve((string) $start->providerReference);
        $paid = $this->harness->provider()->completeCheckout($this->completion($request, $start, []));
        $this->assertInstanceOf(PaymentCheckoutOutcome::class, $paid);
        $capture = (string) $paid->charge?->providerReference;
        $refund = fn (string $reference, int $amount): PaymentRefundRequest => new PaymentRefundRequest($reference, 'key-'.$reference, $request->reference, $capture, new Money($amount, 'USD'), new Money(2500, 'USD'));

        $part = $this->harness->provider()->refund($refund('ref-part-of-capture-0001', 2000));
        $past = $this->harness->provider()->refund($refund('ref-past-what-is-left-0001', 600));
        $rest = $this->harness->provider()->refund($refund('ref-rest-of-capture-0001', 500));
        $more = $this->harness->provider()->refund($refund('ref-after-the-whole-0001', 100));
        $unknown = $this->harness->provider()->refund(new PaymentRefundRequest('ref-unknown-capture-0001', 'key-ref-unknown-0001', 'chk-not-ours-0001', 'NOSUCHCAPTURE0001', new Money(100, 'USD'), new Money(100, 'USD')));

        $this->assertSame([PaymentOutcome::Succeeded, PaymentOutcome::Succeeded], [$part instanceof PaymentRefund ? $part->outcome : null, $rest instanceof PaymentRefund ? $rest->outcome : null]);
        foreach ([$past, $more] as $refused) {
            $this->assertInstanceOf(PaymentRefund::class, $refused);
            $this->assertSame([PaymentOutcome::Failed, PaymentFailureReason::NeverWorks], [$refused->outcome, $refused->failureReason]);
        }
        $this->assertSame([0, 0], [$this->harness->paypal->timesGivenBack('ref-past-what-is-left-0001'), $this->harness->paypal->timesGivenBack('ref-after-the-whole-0001')]);
        $this->assertInstanceOf(Refusal::class, $unknown);
        $this->assertSame(RefusalCode::NotFound, $unknown->code);
    }

    /**
     * A refund PayPal may have made is never answered as not done.
     */
    public function test_a_refund_paypal_may_have_made_is_never_answered_as_not_done(): void
    {
        $request = $this->checkout('chk-refund-failing-0001');
        $provider = $this->harness->provider();
        $start = $provider->beginCheckout($request);
        $this->assertInstanceOf(PaymentCheckoutStart::class, $start);
        $this->harness->paypal->approve((string) $start->providerReference);
        $paid = $provider->completeCheckout($this->completion($request, $start, []));
        $this->assertInstanceOf(PaymentCheckoutOutcome::class, $paid);
        $this->harness->paypal->failing = true;

        $this->expectException(ProviderFailure::class);

        $provider->refund(new PaymentRefundRequest('ref-while-failing-0001', 'key-ref-while-failing-0001', 'chk-not-kept-here-0001', (string) $paid->charge?->providerReference, new Money(2500, 'USD'), new Money(2500, 'USD')));
    }

    /**
     * One access token serves every call of a provider.
     */
    public function test_one_access_token_serves_every_call_of_a_provider(): void
    {
        $provider = $this->harness->provider();
        $provider->beginCheckout($this->checkout('chk-token-first-0001'));
        $provider->beginCheckout($this->checkout('chk-token-second-0001'));

        $this->assertCount(1, $this->harness->paypal->requestsTo('POST', PayPalSettings::API['sandbox'].'/v1/oauth2/token'));
    }

    /**
     * Settings that are not complete refuse with the setting named and call nobody.
     */
    public function test_settings_that_are_not_complete_refuse_with_the_setting_named_and_call_nobody(): void
    {
        $answer = $this->harness->provider(['clientSecret' => null])->beginCheckout($this->checkout('chk-unset-settings-0001'));
        $test = $this->harness->provider(['environment' => 'production'])->selfTest();

        $this->assertInstanceOf(Refusal::class, $answer);
        $this->assertSame([RefusalCode::Unavailable, ['clientId']], [$answer->code, array_keys($answer->fields)]);
        $this->assertFalse($test->passed);
        $this->assertSame([], $this->harness->paypal->requests());
    }

    /**
     * Its own test proves the credentials and says what is not yet set.
     */
    public function test_its_own_test_proves_the_credentials_and_says_what_is_not_yet_set(): void
    {
        $passed = $this->harness->provider(['webhookId' => null])->selfTest();
        $refused = $this->harness->provider(['clientSecret' => 'WrongSecretValue0123456789'])->selfTest();

        $this->assertTrue($passed->passed);
        $this->assertStringContainsString('sandbox', $passed->detail);
        $this->assertStringContainsString('webhook', $passed->detail);
        $this->assertFalse($refused->passed);
        $this->assertStringNotContainsString('WrongSecretValue', $refused->detail);
    }

    /**
     * A checkout of 25.00 on PayPal's pages.
     *
     * @param  string  $reference  Its reference.
     */
    private function checkout(string $reference): PaymentCheckoutRequest
    {
        return new PaymentCheckoutRequest($reference, 'key-'.$reference, new Money(2500, 'USD'), false, 'Monthly dues', self::RETURN, self::CANCEL, self::STATE);
    }

    /**
     * Its completion, naming the checkout as its beginning answered it, with the query the payer came
     * back with, to which PayPal adds the order's id.
     *
     * @param  PaymentCheckoutRequest  $request  The checkout.
     * @param  PaymentCheckoutStart  $start  How it began.
     * @param  array<string, string>  $query  The query.
     */
    private function completion(PaymentCheckoutRequest $request, PaymentCheckoutStart $start, array $query): PaymentCheckoutCompletion
    {
        return new PaymentCheckoutCompletion($request->reference, 'capture-'.$request->reference, $request->amount, false, $request->description, ['token' => (string) $start->providerReference, ...$query], $start->providerReference);
    }
}
