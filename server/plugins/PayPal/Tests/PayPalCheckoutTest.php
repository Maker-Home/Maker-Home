<?php

declare(strict_types=1);

namespace Plugins\PayPal\Tests;

use App\Contracts\Capabilities\PaymentCharge;
use App\Contracts\Capabilities\PaymentCheckout;
use App\Contracts\Capabilities\PaymentCheckoutCompletion;
use App\Contracts\Capabilities\PaymentCheckoutRequest;
use App\Contracts\Capabilities\PaymentCheckoutResult;
use App\Contracts\Capabilities\PaymentRefund;
use App\Contracts\Capabilities\PaymentRefundRequest;
use App\Contracts\Capabilities\PluginFailure;
use App\Contracts\Capabilities\PluginNonsense;
use App\Contracts\Capabilities\PluginTimedOut;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\PaymentFailureReason;
use App\Enums\Integrations\PaymentMethodType;
use App\Enums\Integrations\PaymentStatus;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use Illuminate\Http\Client\Request;
use PaypalServerSdkLib\Models\OrderCaptureRequest;
use PaypalServerSdkLib\Models\OrderRequest;
use PHPUnit\Framework\TestCase;
use Plugins\PayPal\PayPalPayments;
use Plugins\PayPal\PayPalSettings;

/**
 * One-time payments approved with PayPal's button and completed from the query of a payer PayPal's
 * script sent the whole page away (`docs/requirements/payments.md`, R247, PAY-16): the button's order carries
 * the checkout's state on both ways back, and the payer comes back and pays once however often the
 * checkout is completed, can turn back and try again on the same order, and completes only the checkout begun,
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
        $plugin = $this->harness->plugin();
        $request = $this->checkout('chk:Qm7aXz2Lp9Rt4Vb1Nc8D');

        $start = $plugin->createCheckout($request);
        $this->assertInstanceOf(PaymentCheckout::class, $start);
        $orderId = (string) $start->providerReference;
        $this->harness->paypal->approve($orderId);
        $back = ['state' => self::STATE, 'token' => $orderId, 'PayerID' => 'LPLWNMTBWMFAY'];
        $first = $plugin->completeCheckout($this->completion($request, $start, $back));
        $again = $this->harness->plugin()->completeCheckout($this->completion($request, $start, $back));

        $this->assertSame($orderId, $start->presentation->settings['paypal']);
        $handed = [];
        foreach ($this->harness->paypal->handed() as $call) {
            $handed[$call['method']] ??= $call['options'];
        }
        $this->assertInstanceOf(OrderRequest::class, $handed['createOrder']['body'] ?? null, 'The order is handed to the library as its own request model.');
        $this->assertSame($request->idempotencyKey, $handed['createOrder']['paypalRequestId'] ?? null);
        $this->assertInstanceOf(OrderCaptureRequest::class, $handed['captureOrder']['body'] ?? null);
        $this->assertSame([$orderId, 'capture-'.$request->referenceId], [$handed['captureOrder']['id'] ?? null, $handed['captureOrder']['paypalRequestId'] ?? null]);
        $created = $this->harness->paypal->requestsTo('POST', PayPalSettings::API['sandbox'].'/v2/checkout/orders')[0];
        $this->assertSame([$request->idempotencyKey], $created->header('PayPal-Request-Id'));
        $this->assertSame(self::RETURN.'?state='.self::STATE, $created->data()['payment_source']['paypal']['experience_context']['return_url']);
        $this->assertSame(self::CANCEL.'?state='.self::STATE, $created->data()['payment_source']['paypal']['experience_context']['cancel_url']);
        $this->assertSame('chk,Qm7aXz2Lp9Rt4Vb1Nc8D', $created->data()['purchase_units'][0]['custom_id'], 'The reference is kept as a refund\'s custom_id can hold it.');
        $this->assertSame(['currency_code' => 'USD', 'value' => '25.00'], $created->data()['purchase_units'][0]['amount']);
        $this->assertInstanceOf(PaymentCheckoutResult::class, $first);
        $this->assertInstanceOf(PaymentCheckoutResult::class, $again);
        $this->assertSame([PaymentStatus::Succeeded, $request->referenceId, 2500], [$first->charge?->outcome, $first->charge?->referenceId, $first->charge?->amount->amount]);
        $this->assertSame($first->charge?->providerReference, $again->charge?->providerReference);
        $this->assertSame(1, $this->harness->paypal->timesTaken($request->referenceId));
        $this->assertCount(1, $this->harness->paypal->requestsTo('POST', PayPalSettings::API['sandbox'].'/v2/checkout/orders/'.$orderId.'/capture'), 'The second completion reads the captured order and captures nothing.');
    }

    /**
     * A checkout begun carries the end PayPal gives it: three hours for an order, three days for a setup token.
     */
    public function test_a_checkout_begun_carries_the_end_paypal_gives_it(): void
    {
        $plugin = $this->harness->plugin();
        $now = $this->harness->clock->now();

        $order = $plugin->createCheckout($this->checkout('chk:End0rder9Xk2Lm4Pq7Rs1'));
        $setup = $plugin->createCheckout(new PaymentCheckoutRequest('chk-end-setup-0001', 'key-chk-end-setup-0001', new Money(0, 'USD'), true, 'Save an account', self::RETURN, self::CANCEL, self::STATE));

        $this->assertInstanceOf(PaymentCheckout::class, $order);
        $this->assertInstanceOf(PaymentCheckout::class, $setup);
        $this->assertSame([$now->modify('+3 hours')->getTimestamp(), $now->modify('+3 days')->getTimestamp()], [$order->expiresAt?->getTimestamp(), $setup->expiresAt?->getTimestamp()]);
    }

    /**
     * A checkout kept when its type was called kind still completes.
     */
    public function test_a_checkout_kept_when_its_type_was_called_kind_still_completes(): void
    {
        $plugin = $this->harness->plugin();
        $request = $this->checkout('chk:Qm7aXz2Lp9Rt4Vb1Nc8E');
        $start = $plugin->createCheckout($request);
        $this->assertInstanceOf(PaymentCheckout::class, $start);
        $kept = (array) $this->harness->store->get('checkout:'.$request->referenceId);
        $this->assertSame('order', $kept['begun'][0]['type'] ?? null, 'A checkout is kept under the name type.');
        $kept['begun'] = array_map(static function (array $one): array {
            $one['kind'] = $one['type'];
            unset($one['type']);

            return $one;
        }, (array) $kept['begun']);
        $this->harness->store->put('checkout:'.$request->referenceId, $kept);
        $orderId = (string) $start->providerReference;
        $this->harness->paypal->approve($orderId);

        $done = $this->harness->plugin()->completeCheckout($this->completion($request, $start, ['state' => self::STATE, 'token' => $orderId, 'PayerID' => 'LPLWNMTBWMFAY']));

        $this->assertInstanceOf(PaymentCheckoutResult::class, $done);
        $this->assertSame(PaymentStatus::Succeeded, $done->charge?->outcome);
    }

    /**
     * One who cancels leaves the checkout open to a retry on the same order.
     */
    public function test_one_who_cancels_leaves_the_checkout_open_to_a_retry_on_the_same_order(): void
    {
        $plugin = $this->harness->plugin();
        $request = $this->checkout('chk-cancel-retry-0001');
        $first = $plugin->createCheckout($request);
        $this->assertInstanceOf(PaymentCheckout::class, $first);

        $retry = $this->harness->plugin()->createCheckout($request);
        $this->assertInstanceOf(PaymentCheckout::class, $retry);
        $this->harness->paypal->approve((string) $retry->providerReference);
        $paid = $this->harness->plugin()->completeCheckout($this->completion($request, $retry, ['state' => self::STATE]));

        $this->assertSame($first->providerReference, $retry->providerReference, 'Turning back leaves the order open, and the retry goes on with it.');
        $this->assertSame($first->presentation->settings, $retry->presentation->settings);
        $this->assertCount(2, $this->harness->paypal->orders(), 'The button\'s order and the card fields\' twin, made once.');
        $this->assertInstanceOf(PaymentCheckoutResult::class, $paid);
        $this->assertSame(PaymentStatus::Succeeded, $paid->charge?->outcome);
        $this->assertSame(1, $this->harness->paypal->timesTaken($request->referenceId));
    }

    /**
     * A checkout PayPal let run out is begun on a new order.
     */
    public function test_a_checkout_paypal_let_run_out_is_begun_on_a_new_order(): void
    {
        $request = $this->checkout('chk-ran-out-0001');
        $first = $this->harness->plugin()->createCheckout($request);
        $this->assertInstanceOf(PaymentCheckout::class, $first);
        $this->harness->paypal->letRunOut((string) $first->providerReference);

        $again = $this->harness->plugin()->createCheckout($request);

        $this->assertInstanceOf(PaymentCheckout::class, $again);
        $this->assertNotSame($first->providerReference, $again->providerReference);
        $created = $this->harness->paypal->requestsTo('POST', PayPalSettings::API['sandbox'].'/v2/checkout/orders');
        $this->assertSame([$request->idempotencyKey.':again:'.$first->providerReference], $created[2]->header('PayPal-Request-Id'), 'A new order is not answered by the old one\'s key.');
    }

    /**
     * A checkout completed before the payer approved is refused as not done and stays open.
     */
    public function test_a_checkout_completed_before_the_payer_approved_is_refused_as_not_done_and_stays_open(): void
    {
        $plugin = $this->harness->plugin();
        $request = $this->checkout('chk-not-approved-0001');
        $start = $plugin->createCheckout($request);
        $this->assertInstanceOf(PaymentCheckout::class, $start);

        $early = $plugin->completeCheckout($this->completion($request, $start, ['state' => self::STATE]));
        $this->harness->paypal->approve((string) $start->providerReference);
        $paid = $plugin->completeCheckout($this->completion($request, $start, ['state' => self::STATE]));

        $this->assertInstanceOf(Refusal::class, $early, 'Nothing was declined: the payer can still approve.');
        $this->assertSame(RefusalCode::Unavailable, $early->code);
        $this->assertInstanceOf(PaymentCheckoutResult::class, $paid, 'The same completion under the same key then captures.');
        $this->assertSame(PaymentStatus::Succeeded, $paid->charge?->outcome);
        $this->assertSame(1, $this->harness->paypal->timesTaken($request->referenceId));
    }

    /**
     * A checkout begun again with another state goes on with a new order.
     */
    public function test_a_checkout_begun_again_with_another_state_goes_on_with_a_new_order(): void
    {
        $plugin = $this->harness->plugin();
        $request = $this->checkout('chk-new-state-0001');
        $first = $plugin->createCheckout($request);
        $this->assertInstanceOf(PaymentCheckout::class, $first);
        $state = 'Ym8pQ2wNc5Vt7Hd1Ks4J';
        $again = new PaymentCheckoutRequest($request->referenceId, $request->idempotencyKey, $request->amount, false, $request->description, self::RETURN, self::CANCEL, $state);

        $second = $plugin->createCheckout($again);
        $repeated = $plugin->createCheckout($again);
        $this->assertInstanceOf(PaymentCheckout::class, $second);
        $this->assertInstanceOf(PaymentCheckout::class, $repeated);
        $this->harness->paypal->approve((string) $second->providerReference);
        $old = $plugin->completeCheckout($this->completion($request, $first, ['state' => self::STATE]));
        $paid = $plugin->completeCheckout($this->completion($again, $second, ['state' => $state]));

        $this->assertNotSame($first->providerReference, $second->providerReference, 'The old order\'s return carries the old state, which no longer names the checkout.');
        $this->assertSame($second->providerReference, $repeated->providerReference, 'A begin repeated with the new state goes on with the new order.');
        $created = array_values(array_filter($this->harness->paypal->requestsTo('POST', PayPalSettings::API['sandbox'].'/v2/checkout/orders'), static fn (Request $made): bool => $made->url() === PayPalSettings::API['sandbox'].'/v2/checkout/orders'));
        $this->assertCount(4, $created, 'Two orders for each checkout begun.');
        $this->assertSame([$request->idempotencyKey.':again:'.$first->providerReference], $created[2]->header('PayPal-Request-Id'));
        $this->assertSame(self::RETURN.'?state='.$state, $created[2]->data()['payment_source']['paypal']['experience_context']['return_url']);
        $this->assertInstanceOf(Refusal::class, $old, 'The order begun first completes nothing now.');
        $this->assertInstanceOf(PaymentCheckoutResult::class, $paid);
        $this->assertSame(1, $this->harness->paypal->timesTaken($request->referenceId));
    }

    /**
     * A checkout begun again after its order was approved or captured is refused and the capture is still read.
     */
    public function test_a_checkout_begun_again_after_its_order_was_approved_or_captured_is_refused_and_the_capture_is_still_read(): void
    {
        $plugin = $this->harness->plugin();
        $request = $this->checkout('chk-again-after-paid-0001');
        $first = $plugin->createCheckout($request);
        $this->assertInstanceOf(PaymentCheckout::class, $first);
        $this->harness->paypal->approve((string) $first->providerReference);
        $again = new PaymentCheckoutRequest($request->referenceId, $request->idempotencyKey, $request->amount, false, $request->description, self::RETURN, self::CANCEL, 'Ym8pQ2wNc5Vt7Hd1Ks4J');

        $approved = $plugin->createCheckout($again);
        $paid = $plugin->completeCheckout($this->completion($request, $first, ['state' => self::STATE]));
        $captured = $plugin->createCheckout($again);
        $read = $plugin->getCharge($request->referenceId);

        foreach (['approved' => $approved, 'captured' => $captured] as $case => $refused) {
            $this->assertInstanceOf(Refusal::class, $refused, "{$case}: a payment the first order may hold is never taken again by a second.");
            $this->assertSame(RefusalCode::InvalidArgument, $refused->code, $case);
        }
        $this->assertCount(2, $this->harness->paypal->orders(), 'No order is made past the first checkout\'s two.');
        $this->assertInstanceOf(PaymentCheckoutResult::class, $paid);
        $this->assertInstanceOf(PaymentCharge::class, $read, 'The reference that took money is read as the charge it took.');
        $this->assertSame([PaymentStatus::Succeeded, $paid->charge?->providerReference], [$read->outcome, $read->providerReference]);
        $this->assertSame(1, $this->harness->paypal->timesTaken($request->referenceId));
    }

    /**
     * An order captured after a second was begun is answered and nothing is captured again.
     */
    public function test_an_order_captured_after_a_second_was_begun_is_answered_and_nothing_is_captured_again(): void
    {
        $plugin = $this->harness->plugin();
        $request = $this->checkout('chk-first-captured-late-0001');
        $first = $plugin->createCheckout($request);
        $this->assertInstanceOf(PaymentCheckout::class, $first);
        $state = 'Ym8pQ2wNc5Vt7Hd1Ks4J';
        $again = new PaymentCheckoutRequest($request->referenceId, $request->idempotencyKey, $request->amount, false, $request->description, self::RETURN, self::CANCEL, $state);
        $second = $plugin->createCheckout($again);
        $this->assertInstanceOf(PaymentCheckout::class, $second);
        $this->harness->paypal->approve((string) $first->providerReference);
        $this->harness->paypal->captureNow((string) $first->providerReference);
        $this->harness->paypal->approve((string) $second->providerReference);

        $paid = $plugin->completeCheckout($this->completion($again, $second, ['state' => $state]));
        $read = $plugin->getCharge($request->referenceId);

        $this->assertInstanceOf(PaymentCheckoutResult::class, $paid);
        $this->assertSame(PaymentStatus::Succeeded, $paid->charge?->outcome, 'It answers the capture the first order holds.');
        $this->assertSame([], $this->harness->paypal->requestsTo('POST', PayPalSettings::API['sandbox'].'/v2/checkout/orders/'.$second->providerReference.'/capture'), 'The second order is never captured.');
        $this->assertSame(1, $this->harness->paypal->timesTaken($request->referenceId));
        $this->assertInstanceOf(PaymentCharge::class, $read);
        $this->assertSame($paid->charge->providerReference, $read->providerReference, 'Every order begun under the reference is read.');
    }

    /**
     * A refund looks at every order begun under the charge and is never asked while none shows it.
     */
    public function test_a_refund_looks_at_every_order_begun_under_the_charge_and_is_never_asked_while_none_shows_it(): void
    {
        $plugin = $this->harness->plugin();
        $request = $this->checkout('chk-refund-orders-0001');
        $first = $plugin->createCheckout($request);
        $this->assertInstanceOf(PaymentCheckout::class, $first);
        $this->harness->paypal->letRunOut((string) $first->providerReference);
        $second = $plugin->createCheckout($request);
        $this->assertInstanceOf(PaymentCheckout::class, $second);
        $this->harness->paypal->approve((string) $second->providerReference);
        $paid = $plugin->completeCheckout($this->completion($request, $second, ['state' => self::STATE]));
        $this->assertInstanceOf(PaymentCheckoutResult::class, $paid);
        $capture = (string) $paid->charge?->providerReference;
        $refund = fn (string $reference): PaymentRefundRequest => new PaymentRefundRequest($reference, 'key-'.$reference, $request->referenceId, $capture, new Money(1000, 'USD'), new Money(2500, 'USD'));

        $given = $plugin->refund($refund('ref-orders-first-0001'));
        $this->harness->paypal->letRunOut((string) $second->providerReference);
        $unshown = $plugin->refund($refund('ref-orders-second-0001'));

        $this->assertInstanceOf(PaymentRefund::class, $given, 'An order PayPal let run out holds nothing, so the order that shows the capture is enough.');
        $this->assertSame(PaymentStatus::Succeeded, $given->outcome);
        $this->assertInstanceOf(Refusal::class, $unshown, 'With no order showing the capture, whether it was given back cannot be read (R162).');
        $this->assertSame(RefusalCode::Unavailable, $unshown->code);
        $this->assertCount(1, $this->harness->paypal->requestsTo('POST', PayPalSettings::API['sandbox'].'/v2/payments/captures/'.$capture.'/refund'), 'PayPal is asked for nothing on the request id alone.');
        $this->assertSame(0, $this->harness->paypal->timesGivenBack('ref-orders-second-0001'));
        $errors = array_values(array_filter($this->harness->log->entries(), static fn (array $entry): bool => $entry['level'] === 'error'));
        $this->assertCount(1, $errors, 'It lasts until an admin acts, so it is logged at error.');
        $this->assertSame(['reference' => $request->referenceId], $errors[0]['context']);
    }

    /**
     * A checkout begun again as often as the plugin begins one is refused and begins nothing.
     */
    public function test_a_checkout_begun_again_as_often_as_the_plugin_begins_one_is_refused_and_begins_nothing(): void
    {
        $plugin = $this->harness->plugin();
        $request = $this->checkout('chk-begun-often-0001');
        $state = static fn (int $index): PaymentCheckoutRequest => new PaymentCheckoutRequest($request->referenceId, $request->idempotencyKey, $request->amount, false, $request->description, self::RETURN, self::CANCEL, sprintf('Zq3x9KfT2mWbN8vR%04d', $index));
        for ($index = 0; $index < PayPalPayments::MOST_BEGUN; $index++) {
            $this->assertInstanceOf(PaymentCheckout::class, $plugin->createCheckout($state($index)));
        }

        $refused = $plugin->createCheckout($state(PayPalPayments::MOST_BEGUN));

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(RefusalCode::InvalidArgument, $refused->code);
        $this->assertCount(2 * PayPalPayments::MOST_BEGUN, $this->harness->paypal->orders(), 'No order is put in an older one\'s place, and none is made past the most.');
    }

    /**
     * A return from another checkout, or naming none, completes nothing.
     */
    public function test_a_return_from_another_checkout_or_naming_none_completes_nothing(): void
    {
        $plugin = $this->harness->plugin();
        $request = $this->checkout('chk-other-return-0001');
        $other = $this->checkout('chk-other-checkout-0001');
        $start = $plugin->createCheckout($request);
        $otherStart = $plugin->createCheckout($other);
        $this->assertInstanceOf(PaymentCheckout::class, $start);
        $this->assertInstanceOf(PaymentCheckout::class, $otherStart);
        $this->harness->paypal->approve((string) $start->providerReference);
        $this->harness->paypal->approve((string) $otherStart->providerReference);
        $completion = $this->completion($request, $start, []);

        $answers = [
            'its query names another order' => $plugin->completeCheckout($this->completion($request, $start, ['token' => (string) $otherStart->providerReference])),
            'it names another checkout' => $plugin->completeCheckout($this->completion($request, $otherStart, ['token' => (string) $start->providerReference])),
            'its query names none' => $plugin->completeCheckout(new PaymentCheckoutCompletion($request->referenceId, $completion->idempotencyKey, $request->amount, false, $request->description, ['state' => self::STATE], $start->providerReference)),
            'it names none' => $plugin->completeCheckout(new PaymentCheckoutCompletion($request->referenceId, $completion->idempotencyKey, $request->amount, false, $request->description, $completion->entry)),
        ];

        foreach ($answers as $case => $result) {
            $this->assertInstanceOf(Refusal::class, $result, $case);
            $this->assertSame(RefusalCode::InvalidArgument, $result->code, $case);
        }
        $this->assertSame([0, 0], [$this->harness->paypal->timesTaken($request->referenceId), $this->harness->paypal->timesTaken($other->referenceId)]);
        $this->assertSame([], $this->harness->paypal->requestsTo('POST', PayPalSettings::API['sandbox'].'/v2/checkout/orders/'.$start->providerReference.'/capture'), 'PayPal is not asked to capture.');
    }

    /**
     * A checkout completed otherwise than it was begun, or never begun, completes nothing.
     */
    public function test_a_checkout_completed_otherwise_than_it_was_begun_or_never_begun_completes_nothing(): void
    {
        $plugin = $this->harness->plugin();
        $request = $this->checkout('chk-begun-otherwise-0001');
        $start = $plugin->createCheckout($request);
        $this->assertInstanceOf(PaymentCheckout::class, $start);
        $this->harness->paypal->approve((string) $start->providerReference);
        $back = ['token' => (string) $start->providerReference];

        $answers = [
            'another amount' => $plugin->completeCheckout(new PaymentCheckoutCompletion($request->referenceId, 'capture-'.$request->referenceId, new Money(500, 'USD'), false, $request->description, $back, $start->providerReference)),
            'another saving' => $plugin->completeCheckout(new PaymentCheckoutCompletion($request->referenceId, 'capture-'.$request->referenceId, $request->amount, true, $request->description, $back, $start->providerReference)),
            'never begun' => $plugin->completeCheckout(new PaymentCheckoutCompletion('chk-never-begun-0001', 'capture-chk-never-begun-0001', $request->amount, false, $request->description, $back, $start->providerReference)),
            'begun again otherwise' => $plugin->createCheckout(new PaymentCheckoutRequest($request->referenceId, $request->idempotencyKey, $request->amount, true, $request->description, self::RETURN, self::CANCEL, self::STATE)),
        ];

        foreach ($answers as $case => $result) {
            $this->assertInstanceOf(Refusal::class, $result, $case);
            $this->assertSame(RefusalCode::InvalidArgument, $result->code, $case);
        }
        $this->assertSame(0, $this->harness->paypal->timesTaken($request->referenceId));
    }

    /**
     * PayPal failing before anything is sent is refused as not done and a repeat takes once.
     */
    public function test_paypal_failing_before_anything_is_sent_is_refused_as_not_done_and_a_repeat_takes_once(): void
    {
        $request = $this->checkout('chk-failing-0001');
        $start = $this->harness->plugin()->createCheckout($request);
        $this->assertInstanceOf(PaymentCheckout::class, $start);
        $this->harness->paypal->approve((string) $start->providerReference);
        $this->harness->paypal->failing = true;

        $failed = $this->harness->plugin()->completeCheckout($this->completion($request, $start, []));
        $sent = $this->harness->paypal->requestsTo('POST', PayPalSettings::API['sandbox'].'/v2/checkout/orders/'.$start->providerReference.'/capture');
        $this->harness->paypal->failing = false;
        $read = $this->harness->plugin()->getCharge($request->referenceId);
        $repeated = $this->harness->plugin()->completeCheckout($this->completion($request, $start, []));

        $this->assertInstanceOf(Refusal::class, $failed);
        $this->assertSame(RefusalCode::Unavailable, $failed->code);
        $this->assertSame([], $sent, 'PayPal failed at the access token the library asks for first, and nothing else was sent.');
        $this->assertNull($read, 'Nothing was taken, so the charge is not found.');
        $this->assertInstanceOf(PaymentCheckoutResult::class, $repeated);
        $this->assertSame(PaymentStatus::Succeeded, $repeated->charge?->outcome);
        $this->assertSame(1, $this->harness->paypal->timesTaken($request->referenceId));
    }

    /**
     * A capture PayPal may have made is never answered as not done and a repeat takes once.
     */
    public function test_a_capture_paypal_may_have_made_is_never_answered_as_not_done_and_a_repeat_takes_once(): void
    {
        foreach (['afterTaking' => 1, 'beforeTaking' => 0] as $fault => $takenFirst) {
            $request = $this->checkout('chk-capture-'.$fault.'-0001');
            $plugin = $this->harness->plugin();
            $start = $plugin->createCheckout($request);
            $this->assertInstanceOf(PaymentCheckout::class, $start);
            $this->harness->paypal->approve((string) $start->providerReference);
            $this->harness->paypal->captureFault = $fault;

            try {
                $plugin->completeCheckout($this->completion($request, $start, []));
                $this->fail("A capture PayPal failed on ({$fault}) is answered.");
            } catch (PluginFailure) {
                $this->assertSame($takenFirst, $this->harness->paypal->timesTaken($request->referenceId));
            }
            $repeated = $plugin->completeCheckout($this->completion($request, $start, []));

            $this->assertInstanceOf(PaymentCheckoutResult::class, $repeated, $fault);
            $this->assertSame(PaymentStatus::Succeeded, $repeated->charge?->outcome, $fault);
            $this->assertSame(1, $this->harness->paypal->timesTaken($request->referenceId), "The repeat after a capture that failed {$fault} takes once.");
        }
    }

    /**
     * An order that ran out or was voided, before the capture or between its read and its capture, is a failed charge.
     */
    public function test_an_order_that_ran_out_or_was_voided_is_a_failed_charge_and_takes_nothing(): void
    {
        $cases = [
            'ran out before the completion' => function (string $id): void {
                $this->harness->paypal->letRunOut($id);
            },
            'voided' => function (string $id): void {
                $this->harness->paypal->void($id);
            },
            'ran out after it was read' => function (string $id): void {
                $this->harness->paypal->afterNextRead($id, 'runOut');
            },
        ];
        foreach ($cases as $case => $change) {
            $request = $this->checkout('chk-gone-'.substr(md5($case), 0, 12));
            $plugin = $this->harness->plugin();
            $start = $plugin->createCheckout($request);
            $this->assertInstanceOf(PaymentCheckout::class, $start);
            $this->harness->paypal->approve((string) $start->providerReference);
            $change((string) $start->providerReference);

            $outcome = $plugin->completeCheckout($this->completion($request, $start, []));

            $this->assertInstanceOf(PaymentCheckoutResult::class, $outcome, $case);
            $this->assertSame([PaymentStatus::Failed, PaymentFailureReason::PayerMustAct], [$outcome->charge?->outcome, $outcome->charge?->failureReason], $case);
            $this->assertSame(0, $this->harness->paypal->timesTaken($request->referenceId), $case);
        }
    }

    /**
     * An order captured between its read and its capture answers that capture or throws when it cannot be read.
     */
    public function test_an_order_captured_between_its_read_and_its_capture_answers_that_capture_or_throws_when_it_cannot_be_read(): void
    {
        $request = $this->checkout('chk-captured-meanwhile-0001');
        $plugin = $this->harness->plugin();
        $start = $plugin->createCheckout($request);
        $this->assertInstanceOf(PaymentCheckout::class, $start);
        $this->harness->paypal->approve((string) $start->providerReference);
        $this->harness->paypal->afterNextRead((string) $start->providerReference, 'captured');

        $outcome = $plugin->completeCheckout($this->completion($request, $start, []));

        $this->assertInstanceOf(PaymentCheckoutResult::class, $outcome);
        $this->assertSame(PaymentStatus::Succeeded, $outcome->charge?->outcome);
        $this->assertSame(1, $this->harness->paypal->timesTaken($request->referenceId));

        $unreadable = $this->checkout('chk-captured-unreadable-0001');
        $begun = $plugin->createCheckout($unreadable);
        $this->assertInstanceOf(PaymentCheckout::class, $begun);
        $this->harness->paypal->approve((string) $begun->providerReference);
        $this->harness->paypal->afterNextRead((string) $begun->providerReference, 'capturedThenUnreadable');

        $this->expectException(PluginFailure::class);

        $plugin->completeCheckout($this->completion($unreadable, $begun, []));
    }

    /**
     * A capture PayPal turned away over its limit is refused as not done and takes nothing.
     */
    public function test_a_capture_paypal_turned_away_over_its_limit_is_refused_as_not_done_and_takes_nothing(): void
    {
        $request = $this->checkout('chk-capture-limited-0001');
        $plugin = $this->harness->plugin();
        $start = $plugin->createCheckout($request);
        $this->assertInstanceOf(PaymentCheckout::class, $start);
        $this->harness->paypal->approve((string) $start->providerReference);
        $this->harness->paypal->captureFault = 'limited';

        $limited = $plugin->completeCheckout($this->completion($request, $start, []));

        $this->assertInstanceOf(Refusal::class, $limited);
        $this->assertSame(RefusalCode::Unavailable, $limited->code);
        $this->assertSame(0, $this->harness->paypal->timesTaken($request->referenceId));
    }

    /**
     * A capture or a refund PayPal answers with a conflict is never answered as not done.
     */
    public function test_a_capture_or_a_refund_paypal_answers_with_a_conflict_is_never_answered_as_not_done(): void
    {
        $conflict = (string) json_encode(['name' => 'RESOURCE_CONFLICT', 'details' => [['issue' => 'PREVIOUS_REQUEST_IN_PROGRESS', 'description' => 'A previous request on this resource is in progress.']], 'debug_id' => 'f1d1b2a3c4e6']);
        $request = $this->checkout('chk-capture-conflict-0001');
        $plugin = $this->harness->plugin();
        $start = $plugin->createCheckout($request);
        $this->assertInstanceOf(PaymentCheckout::class, $start);
        $this->harness->paypal->approve((string) $start->providerReference);
        $this->harness->paypal->respondNext('POST', '#/capture$#', 409, $conflict);
        $faults = [];
        try {
            $plugin->completeCheckout($this->completion($request, $start, []));
        } catch (PluginFailure $failure) {
            $faults[] = $failure->getMessage();
        }
        $paid = $plugin->completeCheckout($this->completion($request, $start, []));
        $this->assertInstanceOf(PaymentCheckoutResult::class, $paid);
        $this->harness->paypal->respondNext('POST', '#/refund$#', 409, $conflict);
        try {
            $plugin->refund(new PaymentRefundRequest('ref-conflict-0001', 'key-ref-conflict-0001', $request->referenceId, (string) $paid->charge?->providerReference, new Money(1000, 'USD'), new Money(2500, 'USD')));
        } catch (PluginFailure $failure) {
            $faults[] = $failure->getMessage();
        }

        $this->assertCount(2, $faults, 'A conflict may come while the first request still moves the money, so neither is answered as not done.');
        $this->assertStringContainsString('409', $faults[0] ?? '');
    }

    /**
     * A 404 that is not PayPal's own word is never taken as the thing being gone.
     */
    public function test_a_404_that_is_not_paypal_s_own_word_is_never_taken_as_the_thing_being_gone(): void
    {
        $page = '<html><body><h1>404 Not Found</h1></body></html>';
        $request = $this->checkout('chk-edge-404-0001');
        $plugin = $this->harness->plugin();
        $start = $plugin->createCheckout($request);
        $this->assertInstanceOf(PaymentCheckout::class, $start);
        $this->harness->paypal->approve((string) $start->providerReference);
        $orders = '#^/v2/checkout/orders/[A-Z0-9]+$#';

        $this->harness->paypal->respondNext('GET', $orders, 404, $page, 'text/html');
        $read = $plugin->getCharge($request->referenceId);
        $this->harness->paypal->respondNext('GET', $orders, 404, $page, 'text/html');
        $begunAgain = $plugin->createCheckout($request);
        $this->harness->paypal->respondNext('GET', $orders, 404, $page, 'text/html');
        $completed = $plugin->completeCheckout($this->completion($request, $start, []));
        $this->harness->paypal->respondNext('DELETE', '#^/v3/vault/payment-tokens/#', 404, $page, 'text/html');
        $removed = null;
        try {
            $removed = $plugin->deletePaymentMethod('vanyaccount00000002');
        } catch (PluginFailure) {
        }

        foreach (['a read of the charge' => $read, 'a checkout begun again' => $begunAgain, 'a completion' => $completed] as $case => $result) {
            $this->assertInstanceOf(Refusal::class, $result, $case);
            $this->assertSame(RefusalCode::Unavailable, $result->code, $case);
        }
        $this->assertNull($removed, 'A removal answered by a page that is not PayPal\'s is never answered as done.');
        $this->assertCount(2, $this->harness->paypal->orders(), 'No second checkout was begun under the reference.');
        $this->assertSame(0, $this->harness->paypal->timesTaken($request->referenceId));
    }

    /**
     * Removing a saved account when PayPal fails on its side is never answered as not done.
     */
    public function test_removing_a_saved_account_when_paypal_fails_on_its_side_is_never_answered_as_not_done(): void
    {
        $plugin = $this->harness->plugin();
        $this->assertTrue($plugin->deletePaymentMethod('vnosuchaccount0001'), 'An account PayPal does not have is removed already.');
        $this->harness->paypal->failing = true;

        $this->expectException(PluginFailure::class);

        $plugin->deletePaymentMethod('vanyaccount00000001');
    }

    /**
     * Paypal out of reach is a time out and never an answer, or a refusal while no token is held.
     */
    public function test_paypal_out_of_reach_is_a_time_out_and_never_an_answer_or_a_refusal_while_no_token_is_held(): void
    {
        $plugin = $this->harness->plugin();
        $this->assertTrue($plugin->deletePaymentMethod('vnosuchaccount0002'), 'The library holds a token now.');
        $before = $this->harness->paypal->requests();
        $this->harness->paypal->unreachable = true;

        $atToken = $this->harness->plugin()->createCheckout($this->checkout('chk-unreachable-0002'));
        $timedOut = null;
        try {
            $plugin->createCheckout($this->checkout('chk-unreachable-0001'));
        } catch (PluginTimedOut $fault) {
            $timedOut = $fault;
        }

        $this->assertInstanceOf(Refusal::class, $atToken, 'Out of reach before the library holds a token, nothing else was sent, and the call is refused.');
        $this->assertSame(RefusalCode::Unavailable, $atToken->code);
        $this->assertInstanceOf(PluginTimedOut::class, $timedOut, 'Out of reach with a token held, the call may have reached PayPal.');
        $this->assertSame(['POST '.PayPalSettings::API['sandbox'].'/v1/oauth2/token', 'POST '.PayPalSettings::API['sandbox'].'/v2/checkout/orders'], array_map(static fn (Request $made): string => $made->method().' '.$made->url(), array_slice($this->harness->paypal->requests(), count($before))));
    }

    /**
     * A fault of a call about a saved account names no token and no credential.
     */
    public function test_a_fault_of_a_call_about_a_saved_account_names_no_token_and_no_credential(): void
    {
        $token = 'v8kk8451tsecretaccount';
        $plugin = $this->harness->plugin();
        $plugin->createCheckout($this->checkout('chk-token-then-fail-0001'));
        $this->harness->paypal->unreachable = true;
        $faults = [];
        try {
            $plugin->deletePaymentMethod($token);
        } catch (PluginTimedOut $timedOut) {
            $faults[] = $timedOut->getMessage();
        }
        $this->harness->paypal->unreachable = false;
        $this->harness->paypal->failing = true;
        try {
            $plugin->deletePaymentMethod($token);
        } catch (PluginFailure $failure) {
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
        $start = $this->harness->plugin()->createCheckout($request);
        $this->assertInstanceOf(PaymentCheckout::class, $start);
        $this->harness->paypal->approve((string) $start->providerReference);
        $this->harness->paypal->endWith((string) $start->providerReference, 'PENDING');

        $this->harness->plugin()->completeCheckout($this->completion($request, $start, []));
        $read = $this->harness->plugin()->getCharge($request->referenceId);

        $this->assertInstanceOf(PaymentCharge::class, $read);
        $this->assertSame([PaymentStatus::Pending, 'PENDING ECHECK'], [$read->outcome, $read->detail]);
    }

    /**
     * A checkout that only saves keeps the payer's account in the vault.
     */
    public function test_a_checkout_that_only_saves_keeps_the_payer_s_account_in_the_vault(): void
    {
        $plugin = $this->harness->plugin();
        $request = new PaymentCheckoutRequest('chk-save-only-0001', 'key-chk-save-only-0001', new Money(0, 'USD'), true, 'Save an account', self::RETURN, self::CANCEL, self::STATE);
        $start = $plugin->createCheckout($request);
        $this->assertInstanceOf(PaymentCheckout::class, $start);
        $this->harness->paypal->approve((string) $start->providerReference);

        $saved = $plugin->completeCheckout(new PaymentCheckoutCompletion($request->referenceId, $request->idempotencyKey, $request->amount, true, $request->description, ['state' => self::STATE, 'approval_token_id' => (string) $start->providerReference, 'approval_session_id' => 'AS-'.$start->providerReference], $start->providerReference));

        $this->assertSame([$start->providerReference, true], [$start->presentation->settings['paypal'], $this->harness->paypal->isSetup((string) $start->providerReference)], 'The button saves the account on a setup token.');
        $this->assertInstanceOf(PaymentCheckoutResult::class, $saved);
        $this->assertNull($saved->charge);
        $this->assertSame([PaymentMethodType::PaymentAccount, 'PayPal', null], [$saved->savedMethod?->type, $saved->savedMethod?->brand, $saved->savedMethod?->lastFour]);
    }

    /**
     * A save only checkout is bound by its state and by a setup token its return names.
     */
    public function test_a_save_only_checkout_is_bound_by_its_state_and_by_a_setup_token_its_return_names(): void
    {
        $plugin = $this->harness->plugin();
        $request = new PaymentCheckoutRequest('chk-save-return-0001', 'key-chk-save-return-0001', new Money(0, 'USD'), true, 'Save an account', self::RETURN, self::CANCEL, self::STATE);
        $other = new PaymentCheckoutRequest('chk-save-other-0001', 'key-chk-save-other-0001', new Money(0, 'USD'), true, 'Save an account', self::RETURN, self::CANCEL, self::STATE);
        $start = $plugin->createCheckout($request);
        $otherStart = $plugin->createCheckout($other);
        $this->assertInstanceOf(PaymentCheckout::class, $start);
        $this->assertInstanceOf(PaymentCheckout::class, $otherStart);
        $this->harness->paypal->approve((string) $start->providerReference);
        $complete = fn (array $query): mixed => $plugin->completeCheckout(new PaymentCheckoutCompletion($request->referenceId, $request->idempotencyKey, $request->amount, true, $request->description, ['state' => self::STATE, ...$query], $start->providerReference));

        $another = $complete(['approval_token_id' => (string) $otherStart->providerReference]);
        $saved = $complete(['approval_session_id' => 'AS-7HU1234567890123']);

        $this->assertInstanceOf(Refusal::class, $another, 'A return that names another setup token completes nothing.');
        $this->assertSame(RefusalCode::InvalidArgument, $another->code);
        $this->assertInstanceOf(PaymentCheckoutResult::class, $saved, 'The guide names no setup token on the return, so the state binds it.');
        $this->assertNotNull($saved->savedMethod);
    }

    /**
     * A refund already made under its reference is answered without asking again.
     */
    public function test_a_refund_already_made_under_its_reference_is_answered_without_asking_again(): void
    {
        $request = $this->checkout('chk-refund-made-0001');
        $start = $this->harness->plugin()->createCheckout($request);
        $this->assertInstanceOf(PaymentCheckout::class, $start);
        $this->harness->paypal->approve((string) $start->providerReference);
        $paid = $this->harness->plugin()->completeCheckout($this->completion($request, $start, []));
        $this->assertInstanceOf(PaymentCheckoutResult::class, $paid);
        $capture = (string) $paid->charge?->providerReference;
        $refund = new PaymentRefundRequest('ref:Ab12Cd34Ef56Gh78', 'key-ref-Ab12Cd34Ef56', $request->referenceId, $capture, new Money(1000, 'USD'), new Money(2500, 'USD'));

        $first = $this->harness->plugin()->refund($refund);
        $again = $this->harness->plugin()->refund(new PaymentRefundRequest('ref:Ab12Cd34Ef56Gh78', 'key-ref-other-0001', $request->referenceId, $capture, new Money(1000, 'USD'), new Money(2500, 'USD')));

        $this->assertInstanceOf(PaymentRefund::class, $first);
        $this->assertInstanceOf(PaymentRefund::class, $again);
        $this->assertSame([PaymentStatus::Succeeded, 1000], [$first->outcome, $first->amount->amount]);
        $this->assertSame($first->providerReference, $again->providerReference);
        $this->assertCount(1, $this->harness->paypal->requestsTo('POST', PayPalSettings::API['sandbox'].'/v2/payments/captures/'.$capture.'/refund'), 'The repeat found its refund on the order and asked for none.');
        $this->assertSame(1, $this->harness->paypal->timesGivenBack($refund->referenceId));
    }

    /**
     * A refund past what is left of its capture never works and gives nothing back.
     */
    public function test_a_refund_past_what_is_left_of_its_capture_never_works_and_gives_nothing_back(): void
    {
        $request = $this->checkout('chk-refund-refused-0001');
        $start = $this->harness->plugin()->createCheckout($request);
        $this->assertInstanceOf(PaymentCheckout::class, $start);
        $this->harness->paypal->approve((string) $start->providerReference);
        $paid = $this->harness->plugin()->completeCheckout($this->completion($request, $start, []));
        $this->assertInstanceOf(PaymentCheckoutResult::class, $paid);
        $capture = (string) $paid->charge?->providerReference;
        $refund = fn (string $reference, int $amount): PaymentRefundRequest => new PaymentRefundRequest($reference, 'key-'.$reference, $request->referenceId, $capture, new Money($amount, 'USD'), new Money(2500, 'USD'));

        $part = $this->harness->plugin()->refund($refund('ref-part-of-capture-0001', 2000));
        $past = $this->harness->plugin()->refund($refund('ref-past-what-is-left-0001', 600));
        $rest = $this->harness->plugin()->refund($refund('ref-rest-of-capture-0001', 500));
        $more = $this->harness->plugin()->refund($refund('ref-after-the-whole-0001', 100));
        $unknown = $this->harness->plugin()->refund(new PaymentRefundRequest('ref-unknown-capture-0001', 'key-ref-unknown-0001', 'chk-not-ours-0001', 'NOSUCHCAPTURE0001', new Money(100, 'USD'), new Money(100, 'USD')));

        $this->assertSame([PaymentStatus::Succeeded, PaymentStatus::Succeeded], [$part instanceof PaymentRefund ? $part->outcome : null, $rest instanceof PaymentRefund ? $rest->outcome : null]);
        foreach ([$past, $more] as $refused) {
            $this->assertInstanceOf(PaymentRefund::class, $refused);
            $this->assertSame([PaymentStatus::Failed, PaymentFailureReason::NeverWorks], [$refused->outcome, $refused->failureReason]);
        }
        $this->assertSame([0, 0], [$this->harness->paypal->timesGivenBack('ref-past-what-is-left-0001'), $this->harness->paypal->timesGivenBack('ref-after-the-whole-0001')]);
        $this->assertInstanceOf(Refusal::class, $unknown);
        $this->assertSame(RefusalCode::NotFound, $unknown->code);
    }

    /**
     * A refund is asked for only once its order was read.
     */
    public function test_a_refund_is_asked_for_only_once_its_order_was_read(): void
    {
        $request = $this->checkout('chk-refund-unread-0001');
        $plugin = $this->harness->plugin();
        $start = $plugin->createCheckout($request);
        $this->assertInstanceOf(PaymentCheckout::class, $start);
        $this->harness->paypal->approve((string) $start->providerReference);
        $paid = $plugin->completeCheckout($this->completion($request, $start, []));
        $this->assertInstanceOf(PaymentCheckoutResult::class, $paid);
        $capture = (string) $paid->charge?->providerReference;
        $refund = new PaymentRefundRequest('ref-order-unread-0001', 'key-ref-order-unread-0001', $request->referenceId, $capture, new Money(1000, 'USD'), new Money(2500, 'USD'));
        $first = $plugin->refund($refund);
        $this->assertInstanceOf(PaymentRefund::class, $first);
        $limited = (string) json_encode(['name' => 'RATE_LIMIT_REACHED', 'message' => 'Too many requests. Blocked due to rate limiting.']);
        $this->harness->paypal->respondNext('GET', '#^/v2/checkout/orders/[A-Z0-9]+$#', 429, $limited);

        $repeat = $plugin->refund(new PaymentRefundRequest('ref-order-unread-0001', 'key-ref-order-unread-other', $request->referenceId, $capture, new Money(1000, 'USD'), new Money(2500, 'USD')));

        $this->assertInstanceOf(Refusal::class, $repeat, 'A repeat never rests on the request id alone (R162).');
        $this->assertSame(RefusalCode::Unavailable, $repeat->code);
        $this->assertCount(1, $this->harness->paypal->requestsTo('POST', PayPalSettings::API['sandbox'].'/v2/payments/captures/'.$capture.'/refund'));
        $this->assertSame(1, $this->harness->paypal->timesGivenBack($refund->referenceId));
    }

    /**
     * A reference longer than paypal keeps is sent as its digest and its refund is found by it.
     */
    public function test_a_reference_longer_than_paypal_keeps_is_sent_as_its_digest_and_its_refund_is_found_by_it(): void
    {
        $long = 'chk:'.str_repeat('Lm3pQ7xZ', 15).'Ab12';
        $this->assertSame(128, strlen($long));
        $request = $this->checkout($long);
        $plugin = $this->harness->plugin();
        $start = $plugin->createCheckout($request);
        $this->assertInstanceOf(PaymentCheckout::class, $start);
        $this->harness->paypal->approve((string) $start->providerReference);
        $paid = $plugin->completeCheckout($this->completion($request, $start, []));
        $this->assertInstanceOf(PaymentCheckoutResult::class, $paid);
        $capture = (string) $paid->charge?->providerReference;
        $reference = 'ref:'.str_repeat('Rf8kW2nB', 15).'Cd34';
        $refund = fn (string $key): PaymentRefundRequest => new PaymentRefundRequest($reference, $key, $long, $capture, new Money(1000, 'USD'), new Money(2500, 'USD'));

        $first = $plugin->refund($refund('key-long-refund-0001'));
        $again = $plugin->refund($refund('key-long-refund-0002'));
        $read = $plugin->getCharge($long);

        $this->assertSame([PaymentStatus::Succeeded, $long], [$paid->charge?->outcome, $paid->charge?->referenceId]);
        $this->assertInstanceOf(PaymentCharge::class, $read);
        $this->assertSame($long, $read->referenceId);
        $this->assertInstanceOf(PaymentRefund::class, $first, 'PayPal takes 127 characters of a custom_id, so the refund is not turned away on every try.');
        $this->assertSame([PaymentStatus::Succeeded, $reference], [$first->outcome, $first->referenceId]);
        $this->assertInstanceOf(PaymentRefund::class, $again);
        $this->assertSame($first->providerReference, $again->providerReference, 'The repeat finds its refund under the digest.');
        $this->assertCount(1, $this->harness->paypal->requestsTo('POST', PayPalSettings::API['sandbox'].'/v2/payments/captures/'.$capture.'/refund'));
    }

    /**
     * A refund PayPal may have made is never answered as not done.
     */
    public function test_a_refund_paypal_may_have_made_is_never_answered_as_not_done(): void
    {
        $request = $this->checkout('chk-refund-failing-0001');
        $plugin = $this->harness->plugin();
        $start = $plugin->createCheckout($request);
        $this->assertInstanceOf(PaymentCheckout::class, $start);
        $this->harness->paypal->approve((string) $start->providerReference);
        $paid = $plugin->completeCheckout($this->completion($request, $start, []));
        $this->assertInstanceOf(PaymentCheckoutResult::class, $paid);
        $this->harness->paypal->failing = true;

        $this->expectException(PluginFailure::class);

        $plugin->refund(new PaymentRefundRequest('ref-while-failing-0001', 'key-ref-while-failing-0001', 'chk-not-kept-here-0001', (string) $paid->charge?->providerReference, new Money(2500, 'USD'), new Money(2500, 'USD')));
    }

    /**
     * A capture or a refund naming an amount that does not read is nonsense and never the amount asked.
     */
    public function test_a_capture_or_a_refund_naming_an_amount_that_does_not_read_is_nonsense_and_never_the_amount_asked(): void
    {
        $request = $this->checkout('chk-unread-amount-0001');
        $plugin = $this->harness->plugin();
        $start = $plugin->createCheckout($request);
        $this->assertInstanceOf(PaymentCheckout::class, $start);
        $orderId = (string) $start->providerReference;
        $this->harness->paypal->approve($orderId);
        $order = static fn (array $amount): string => (string) json_encode(['id' => $orderId, 'status' => 'COMPLETED', 'purchase_units' => [['custom_id' => 'chk-unread-amount-0001', 'payments' => ['captures' => [array_filter(['id' => 'CAPTUREUNREAD0001', 'status' => 'COMPLETED', 'amount' => $amount, 'custom_id' => 'chk-unread-amount-0001'])]]]]]);
        $this->harness->paypal->respondNext('POST', '#/capture$#', 201, $order(['currency_code' => 'USD', 'value' => '25.0O']));
        try {
            $plugin->completeCheckout($this->completion($request, $start, ['state' => self::STATE]));
            $this->fail('A capture whose amount does not read is never answered as what was asked.');
        } catch (PluginNonsense) {
        }
        $this->harness->paypal->respondNext('POST', '#/capture$#', 201, $order([]));
        $named = $plugin->completeCheckout($this->completion($request, $start, ['state' => self::STATE]));
        $this->harness->paypal->respondNext('POST', '#/refund$#', 201, (string) json_encode(['id' => 'REFUNDUNREAD00001', 'status' => 'COMPLETED', 'amount' => ['currency_code' => 'USD', 'value' => 'ten']]));

        $this->assertInstanceOf(PaymentCheckoutResult::class, $named);
        $this->assertSame(2500, $named->charge?->amount->amount, 'Only a capture that names no amount is taken at the amount asked.');
        $this->expectException(PluginNonsense::class);

        $plugin->refund(new PaymentRefundRequest('ref-unread-amount-0001', 'key-ref-unread-amount-0001', 'chk-not-kept-here-0002', 'CAPTUREUNREAD0001', new Money(1000, 'USD'), new Money(2500, 'USD')));
    }

    /**
     * A forint checkout is sent in whole units and read back in minor units.
     */
    public function test_a_forint_checkout_is_sent_in_whole_units_and_read_back_in_minor_units(): void
    {
        $plugin = $this->harness->plugin();
        $request = new PaymentCheckoutRequest('chk-forint-whole-0001', 'key-chk-forint-whole-0001', new Money(500000, 'HUF'), false, 'Monthly dues', self::RETURN, self::CANCEL, self::STATE);
        $start = $plugin->createCheckout($request);
        $this->assertInstanceOf(PaymentCheckout::class, $start);
        $this->harness->paypal->approve((string) $start->providerReference);

        $paid = $plugin->completeCheckout(new PaymentCheckoutCompletion($request->referenceId, 'capture-'.$request->referenceId, $request->amount, false, $request->description, ['token' => (string) $start->providerReference, 'state' => self::STATE], $start->providerReference));
        $read = $plugin->getCharge($request->referenceId);

        $created = $this->harness->paypal->requestsTo('POST', PayPalSettings::API['sandbox'].'/v2/checkout/orders')[0];
        $this->assertSame(['currency_code' => 'HUF', 'value' => '5000'], $created->data()['purchase_units'][0]['amount']);
        $this->assertInstanceOf(PaymentCheckoutResult::class, $paid);
        $this->assertSame([500000, 'HUF'], [$paid->charge?->amount->amount, $paid->charge?->amount->currency]);
        $this->assertInstanceOf(PaymentCharge::class, $read);
        $this->assertSame(500000, $read->amount->amount);
    }

    /**
     * A part of a whole unit is refused for a checkout and fails for good for a refund and asks nobody.
     */
    public function test_a_part_of_a_whole_unit_is_refused_for_a_checkout_and_fails_for_good_for_a_refund_and_asks_nobody(): void
    {
        $plugin = $this->harness->plugin();

        $begun = $plugin->createCheckout(new PaymentCheckoutRequest('chk-forint-part-0001', 'key-chk-forint-part-0001', new Money(500050, 'HUF'), false, 'Monthly dues', self::RETURN, self::CANCEL, self::STATE));
        $refund = $plugin->refund(new PaymentRefundRequest('ref-dollar-part-0001', 'key-ref-dollar-part-0001', 'chk-dollar-whole-0001', 'CAPTUREDOLLAR0001', new Money(10050, 'TWD'), new Money(100000, 'TWD')));

        $this->assertInstanceOf(Refusal::class, $begun);
        $this->assertSame(RefusalCode::InvalidArgument, $begun->code);
        $this->assertInstanceOf(PaymentRefund::class, $refund);
        $this->assertSame([PaymentStatus::Failed, PaymentFailureReason::NeverWorks], [$refund->outcome, $refund->failureReason]);
        $this->assertSame([], $this->harness->paypal->requests(), 'Nothing PayPal cannot take is sent to it.');
    }

    /**
     * Settings that are not complete refuse with the setting named and call nobody.
     */
    public function test_settings_that_are_not_complete_refuse_with_the_setting_named_and_call_nobody(): void
    {
        $result = $this->harness->plugin(['clientSecret' => null])->createCheckout($this->checkout('chk-unset-settings-0001'));
        $test = $this->harness->plugin(['clientId' => 'short'])->selfTest();

        $this->assertInstanceOf(Refusal::class, $result);
        $this->assertSame([RefusalCode::Unavailable, ['clientId']], [$result->code, array_keys($result->fields)]);
        $this->assertFalse($test->passed);
        $this->assertSame([], $this->harness->paypal->requests());
    }

    /**
     * Its own test proves the credentials and says what is not yet set.
     */
    public function test_its_own_test_proves_the_credentials_and_says_what_is_not_yet_set(): void
    {
        $passed = $this->harness->plugin(['webhookId' => null])->selfTest();
        $refused = $this->harness->plugin(['clientSecret' => 'WrongSecretValue0123456789'])->selfTest();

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
     * @param  PaymentCheckout  $start  How it began.
     * @param  array<string, string>  $query  The query.
     */
    private function completion(PaymentCheckoutRequest $request, PaymentCheckout $start, array $query): PaymentCheckoutCompletion
    {
        return new PaymentCheckoutCompletion($request->referenceId, 'capture-'.$request->referenceId, $request->amount, false, $request->description, ['token' => (string) $start->providerReference, ...$query], $start->providerReference);
    }
}
