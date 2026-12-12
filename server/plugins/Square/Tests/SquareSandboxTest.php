<?php

declare(strict_types=1);

namespace Plugins\Square\Tests;

use App\Contracts\Capabilities\ExternalPayment;
use App\Contracts\Capabilities\ExternalPaymentPage;
use App\Contracts\Capabilities\PaymentCharge;
use App\Contracts\Capabilities\PaymentChargeRequest;
use App\Contracts\Capabilities\PaymentCheckout;
use App\Contracts\Capabilities\PaymentCheckoutCompletion;
use App\Contracts\Capabilities\PaymentCheckoutRequest;
use App\Contracts\Capabilities\PaymentCheckoutResult;
use App\Contracts\Capabilities\PaymentPageRequest;
use App\Contracts\Capabilities\PaymentPeriodRequest;
use App\Contracts\Capabilities\PaymentRefund;
use App\Contracts\Capabilities\PaymentRefundRequest;
use App\Contracts\Capabilities\PaymentSettlementPage;
use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\PluginSettings;
use App\Contracts\Capabilities\SavedPaymentMethod;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\PaymentFailureReason;
use App\Enums\Integrations\PaymentOutcome;
use App\Support\Integrations\MemoryPluginCache;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\Response;
use PHPUnit\Framework\Attributes\Group;
use Plugins\Square\NotificationProof;
use Plugins\Square\NotificationReport;
use Plugins\Square\SquarePlugin;
use Plugins\Square\SquareReading;
use Plugins\Square\SquareSdk;
use Plugins\Square\SquareSettings;
use Plugins\Square\SquareTerms;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Square\Cards\Requests\GetCardsRequest;
use Square\Customers\Requests\CreateCustomerRequest;
use Square\Customers\Requests\DeleteCustomersRequest;
use Square\Customers\Requests\GetCustomersRequest;
use Square\Exceptions\SquareApiException;
use Square\Orders\Requests\BatchGetOrdersRequest;
use Square\Payments\Requests\CreatePaymentRequest;
use Square\Payments\Requests\GetPaymentsRequest;
use Square\Payments\Requests\ListPaymentsRequest;
use Square\Payouts\Requests\ListPayoutsRequest;
use Square\Refunds\Requests\RefundPaymentRequest;
use Square\SquareClient;
use Square\Types\CreateOrderRequest;
use Square\Types\Money as SquareMoney;
use Square\Types\Order;
use Square\Types\OrderLineItem;
use Square\Types\OrderLineItemAppliedTax;
use Square\Types\OrderLineItemTax;
use Square\Types\Payout;
use Tests\Support\Integrations\MemoryPluginStore;
use Tests\TestCase;

/**
 * The Square plugin against Square's sandbox, in the sandbox group, which the default run leaves out:
 * run on purpose with `mh test sandbox`, with `MH_SANDBOX_SQUARE` set to a JSON object holding the
 * plugin's settings (`settings`) for a sandbox application and its sandbox seller. The suite sets the
 * sandbox setting on itself, whatever the object says. Skipped when it is not set. Every call the
 * plugin makes goes through Square's SDK, which names its own API version. It uses the
 * sandbox's own test tokens (`cnon:card-nonce-ok`, and those its documentation lists for a decline) and
 * made-up values alone. Square's list of payments shows a payment some seconds after it was made, so a
 * case that reads the list waits for it, a second at a time, up to a limit.
 *
 * What only Square can show, each proven here by the case named, or still to confirm and why:
 * - an answer names, in its `Square-Version` header, the API version it was made under, and that is the
 *   version Square's SDK named: proven by
 *   {@see test_the_test_mode_and_the_api_version_are_read_from_square_s_own_answer_before_any_write()};
 * - a declined payment is answered 400 with its errors beside the failed payment, which is listed, and
 *   each test token's code is named rightly; a card Square will not save is refused `INVALID_CARD_DATA`
 *   about `source_id`, not as a decline of its category: proven by
 *   {@see test_a_declined_card_answers_a_decline_the_plugin_names_rightly()};
 * - a card taken off file is charged no more, answered 404 `NOT_FOUND` naming `source_id`; a deleted
 *   customer's cards stay enabled and listed, and a payment of one is 404 `NOT_FOUND` naming no field:
 *   proven by {@see test_a_saved_card_is_removed_at_square()} (the second half by the recorded answers,
 *   since the plugin always takes the card off before the customer);
 * - a card is saved from a payment made with no customer and keeps the `reference_id` it is given:
 *   proven by {@see test_a_saved_card_is_charged_with_the_payer_away_as_a_renewal_is()}; that its
 *   `card.*` notifications carry it is still to confirm, since no notification reaches this machine;
 * - a key Square no longer keeps makes a repeat of a payment answer `CARD_TOKEN_USED`: still to
 *   confirm, since the sandbox's test tokens are never used up and its keys are not let go in a run;
 * - the list of payments reads by the time a payment changed (`updated_at_begin_time`, `sort_field`
 *   `UPDATED_AT`), and answers a cursor it does not take with 400 `BAD_REQUEST` naming `cursor`: proven by
 *   {@see test_a_payment_and_a_refund_made_at_square_outside_the_plugin_are_read_back()} and
 *   {@see test_a_cursor_square_does_not_take_is_answered_so_the_period_is_read_again()}; a cursor Square
 *   let go with time, and a year back by the time made, are still to confirm, since a run lasts minutes;
 * - a payment's `refunded_money` counts a refund still pending; a refund of an amount makes a return
 *   order of its own whose `return_amounts.tax_money` is nothing, and leaves the sale's order and its
 *   `net_amounts` as they were: proven by the case of payments made outside; the tax of an itemized
 *   return at the register is still to confirm, since the API makes no itemized return;
 * - the customers of a page are read in one call (`customers/bulk-retrieve`), as `responses` by id:
 *   proven by the case of payments made outside;
 * - a payout is `SENT` before it is `PAID`, and its entries' fees add up to what it paid: proven by
 *   {@see test_a_payout_square_paid_adds_up_from_its_entries()}; the entries that are themselves a fee,
 *   and their gross below nothing, are still to confirm, since the sandbox's payouts hold none;
 * - a refund of a payment too old or under dispute is refused `PAYMENT_NOT_REFUNDABLE` and
 *   `PAYMENT_NOT_REFUNDABLE_DUE_TO_DISPUTE`: still to confirm, since the sandbox's payments cannot age and
 *   no dispute was made;
 * - Square's card fields draw and take a card under the checkout page's policy, with the style and font
 *   hosts the manifest names: still to confirm in a browser, which this suite does not drive;
 * - the list of payments cuts by the time a payment was made, oldest first with `sort_order` `ASC`, and
 *   shows a new payment only some seconds late: proven by
 *   {@see test_a_lost_charge_is_found_within_the_stretch_it_was_sent_in_and_a_location_square_lacks_is_not_the_card_gone()};
 * - a payment lists every refund made of it in `refund_ids`, a refund keeps the `reason` it was asked
 *   with, and a refund asked again under its key for another amount is `CONFLICTING_PARAMETERS`: proven
 *   by {@see test_a_part_refund_then_the_rest_then_one_sent_twice_makes_one_refund_each()} (the last by
 *   the recorded answers);
 * - a customer made moments before is found by `customers/search` with its `reference_id` exactly: seen
 *   at once in the sandbox; the save-only checkout whose token Square says was used is still to confirm,
 *   since the sandbox's test tokens are not used up;
 * - a payment of a location Square does not have is 400 `BAD_REQUEST` naming `location_id`: proven by the
 *   case of the lost charge.
 */
#[Group('sandbox')]
final class SquareSandboxTest extends TestCase
{
    /** The sandbox's single-use token of a card that is taken. */
    private const string GOOD_TOKEN = 'cnon:card-nonce-ok';

    /** The most seconds a case waits for Square's list to show what was just made. */
    private const int WAIT_SECONDS = 45;

    /** How long a wait sleeps between two looks, in microseconds. */
    private const int LOOK_EVERY = 1_000_000;

    /**
     * The test mode and the api version are read from square s own answer before any write.
     */
    public function test_the_test_mode_and_the_api_version_are_read_from_square_s_own_answer_before_any_write(): void
    {
        $http = $this->app->make(Factory::class)->record();
        $outcome = $this->plugin(null, [], new SquareSdk($http))->selfTest();
        $pairs = $http->recorded()->all();

        $this->assertTrue($outcome->passed, $outcome->detail);
        $this->assertStringContainsString('in the sandbox', $outcome->detail);
        $this->assertCount(1, $pairs, 'The SDK asked Square once.');
        [$request, $response] = $pairs[0];
        $this->assertInstanceOf(Request::class, $request);
        $this->assertInstanceOf(Response::class, $response);
        $this->assertStringStartsWith('https://connect.squareupsandbox.com/v2/', $request->url(), 'The SDK called the sandbox\'s address.');
        $this->assertSame([SquareSdk::apiVersion()], $request->header('Square-Version'), 'The SDK named its own version.');
        $this->assertSame(SquareSdk::apiVersion(), $response->header('Square-Version'), 'Square answered under the version the SDK named.');
    }

    /**
     * A card is saved with no charge.
     */
    public function test_a_card_is_saved_with_no_charge(): void
    {
        $plugin = $this->plugin();
        $run = self::runId();

        $saved = $this->checkout($plugin, 'sbx-save-'.$run, 0, true, self::GOOD_TOKEN);

        $this->assertInstanceOf(PaymentCheckoutResult::class, $saved);
        $this->assertNull($saved->charge, 'Nothing is charged.');
        $this->assertInstanceOf(SavedPaymentMethod::class, $saved->savedMethod);
        $parts = SquareTerms::tokenParts($saved->savedMethod->token);
        $this->assertNotNull($parts);
        [$customer, $card] = $parts;
        $read = $this->square()->cards->get(new GetCardsRequest(['cardId' => $card]))->getCard();
        $this->assertNotNull($read);
        $this->assertSame([true, $customer, SquareTerms::cardMark((string) $this->squareSettings()->applicationId, $customer)], [$read->getEnabled(), $read->getCustomerId(), $read->getReferenceId()]);
        $this->assertTrue($plugin->deletePaymentMethod($saved->savedMethod->token));
    }

    /**
     * A saved card is charged with the payer away as a renewal is.
     */
    public function test_a_saved_card_is_charged_with_the_payer_away_as_a_renewal_is(): void
    {
        $plugin = $this->plugin();
        $run = self::runId();
        $kept = $this->checkout($plugin, 'sbx-keep-'.$run, 150, true, self::GOOD_TOKEN);
        $this->assertInstanceOf(PaymentCheckoutResult::class, $kept);
        $this->assertInstanceOf(SavedPaymentMethod::class, $kept->savedMethod, 'A card is saved from a payment made with no customer.');

        $renewal = $plugin->chargePaymentMethod(new PaymentChargeRequest('sbx-renew-'.$run, 'sbx-renew-'.$run, $kept->savedMethod->token, new Money(4500, 'USD'), 'Sandbox renewal'));

        $this->assertInstanceOf(PaymentCharge::class, $renewal);
        $this->assertSame([PaymentOutcome::Succeeded, 4500], [$renewal->outcome, $renewal->amount->amount]);
        $payment = $this->square()->payments->get(new GetPaymentsRequest(['paymentId' => (string) $renewal->providerReference]))->getPayment();
        $this->assertNotNull($payment);
        $this->assertSame(['ON_FILE', 'sbx-renew-'.$run, explode('|', $kept->savedMethod->token)[0]], [$payment->getCardDetails()?->getEntryMethod(), $payment->getReferenceId(), $payment->getCustomerId()]);
        $this->assertTrue($plugin->deletePaymentMethod($kept->savedMethod->token));
    }

    /**
     * A declined card answers a decline the plugin names rightly.
     */
    public function test_a_declined_card_answers_a_decline_the_plugin_names_rightly(): void
    {
        $plugin = $this->plugin();
        $run = self::runId();
        $tokens = [
            'cnon:card-nonce-declined' => [PaymentFailureReason::TryAgainLater, 'GENERIC_DECLINE'],
            'cnon:card-nonce-rejected-cvv' => [PaymentFailureReason::PayerMustAct, 'CVV_FAILURE'],
            'cnon:card-nonce-rejected-postalcode' => [PaymentFailureReason::PayerMustAct, 'ADDRESS_VERIFICATION_FAILURE'],
            'cnon:card-nonce-rejected-expiration' => [PaymentFailureReason::PayerMustAct, 'INVALID_EXPIRATION'],
        ];
        $place = 0;
        foreach ($tokens as $token => [$reason, $code]) {
            $declined = $this->checkout($plugin, 'sbx-decline-'.$place++.'-'.$run, 100, false, $token);

            $this->assertInstanceOf(PaymentCheckoutResult::class, $declined);
            $this->assertNotNull($declined->charge);
            $this->assertSame([PaymentOutcome::Failed, $reason, $code], [$declined->charge->outcome, $declined->charge->failureReason, $declined->charge->detail], "{$token} is declined with its reason.");
            $this->assertNotNull($declined->charge->providerReference, 'The failed payment is answered beside the errors.');
        }
        $unsaved = $this->checkout($plugin, 'sbx-unsaved-'.$run, 0, true, 'cnon:card-nonce-declined');
        $unknown = $this->checkout($plugin, 'sbx-unknown-'.$run, 100, false, 'cnon:no-such-token-here');
        $listed = $this->waitFor(fn (): ?PaymentCharge => ($read = $this->plugin()->getCharge('sbx-decline-0-'.$run)) instanceof PaymentCharge ? $read : null);

        $this->assertInstanceOf(PaymentCheckoutResult::class, $unsaved);
        $this->assertSame([null, null, PaymentFailureReason::NeverWorks], [$unsaved->charge, $unsaved->savedMethod, $unsaved->failureReason], 'A card Square will not save is the payer\'s card, refused as invalid card data.');
        $this->assertInstanceOf(Refusal::class, $unknown, 'A token Square does not know is the entry to make again.');
        $this->assertSame(RefusalCode::InvalidArgument, $unknown->code);
        $this->assertSame(PaymentOutcome::Failed, $listed->outcome, 'The declined payment is listed under its reference.');
    }

    /**
     * A send repeated under the same key makes no second payment.
     */
    public function test_a_send_repeated_under_the_same_key_makes_no_second_payment(): void
    {
        $plugin = $this->plugin();
        $run = self::runId();
        $reference = 'sbx-repeat-'.$run;
        $begun = $plugin->createCheckout(new PaymentCheckoutRequest($reference, $reference, new Money(250, 'USD'), true, 'Sandbox repeat'));
        $this->assertInstanceOf(PaymentCheckout::class, $begun);
        $completion = new PaymentCheckoutCompletion($reference, $reference, new Money(250, 'USD'), true, 'Sandbox repeat', ['sourceId' => self::GOOD_TOKEN, 'checkout' => $begun->providerReference], $begun->providerReference);

        $first = $plugin->completeCheckout($completion);
        $again = $this->plugin()->completeCheckout($completion);
        $this->assertInstanceOf(PaymentCheckoutResult::class, $first);
        $this->assertInstanceOf(PaymentCheckoutResult::class, $again);
        $this->assertNotNull($first->savedMethod);
        $renewal = new PaymentChargeRequest('sbx-repeat-renew-'.$run, 'sbx-repeat-renew-'.$run, $first->savedMethod->token, new Money(300, 'USD'), 'Sandbox repeat renewal');
        $charged = $plugin->chargePaymentMethod($renewal);
        $chargedAgain = $this->plugin()->chargePaymentMethod($renewal);

        $this->assertSame($first->charge?->providerReference, $again->charge?->providerReference, 'The repeat answers the payment the first made.');
        $this->assertSame($first->savedMethod->token, $again->savedMethod?->token, 'The repeat answers the card the first saved.');
        $this->assertInstanceOf(PaymentCharge::class, $charged);
        $this->assertInstanceOf(PaymentCharge::class, $chargedAgain);
        $this->assertSame($charged->providerReference, $chargedAgain->providerReference);
        $this->waitFor(fn (): ?bool => $this->paymentsUnder($reference) > 0 && $this->paymentsUnder('sbx-repeat-renew-'.$run) > 0 ? true : null);
        $this->assertSame([1, 1], [$this->paymentsUnder($reference), $this->paymentsUnder('sbx-repeat-renew-'.$run)], 'Square holds one payment under each reference.');
        $this->assertTrue($plugin->deletePaymentMethod($first->savedMethod->token));
    }

    /**
     * A part refund then the rest then one sent twice makes one refund each.
     */
    public function test_a_part_refund_then_the_rest_then_one_sent_twice_makes_one_refund_each(): void
    {
        $plugin = $this->plugin();
        $run = self::runId();
        $paid = $this->checkout($plugin, 'sbx-refunded-'.$run, 300, false, self::GOOD_TOKEN);
        $this->assertInstanceOf(PaymentCheckoutResult::class, $paid);
        $payment = (string) $paid->charge?->providerReference;
        $part = new PaymentRefundRequest('sbx-part-'.$run, 'sbx-part-a-'.$run, 'sbx-refunded-'.$run, $payment, new Money(100, 'USD'), new Money(300, 'USD'));
        $rest = new PaymentRefundRequest('sbx-rest-'.$run, 'sbx-rest-'.$run, 'sbx-refunded-'.$run, $payment, new Money(200, 'USD'), new Money(300, 'USD'));

        $first = $plugin->refund($part);
        $partAgain = $plugin->refund(new PaymentRefundRequest('sbx-part-'.$run, 'sbx-part-b-'.$run, 'sbx-refunded-'.$run, $payment, new Money(100, 'USD'), new Money(300, 'USD')));
        $theRest = $plugin->refund($rest);
        $restAgain = $this->plugin()->refund($rest);
        $past = $plugin->refund(new PaymentRefundRequest('sbx-past-'.$run, 'sbx-past-'.$run, 'sbx-refunded-'.$run, $payment, new Money(1, 'USD'), new Money(300, 'USD')));
        $read = $this->square()->payments->get(new GetPaymentsRequest(['paymentId' => $payment]))->getPayment();

        $this->assertInstanceOf(PaymentRefund::class, $first);
        $this->assertInstanceOf(PaymentRefund::class, $partAgain);
        $this->assertInstanceOf(PaymentRefund::class, $theRest);
        $this->assertInstanceOf(PaymentRefund::class, $restAgain);
        $this->assertNotSame(PaymentOutcome::Failed, $first->outcome, 'Square answers a refund pending, and completes it seconds later.');
        $this->assertSame($first->providerReference, $partAgain->providerReference, 'The refund the payment lists under the same reference is the answer.');
        $this->assertSame($theRest->providerReference, $restAgain->providerReference);
        $this->assertInstanceOf(PaymentRefund::class, $past);
        $this->assertSame([PaymentOutcome::Failed, PaymentFailureReason::NeverWorks, null], [$past->outcome, $past->failureReason, $past->providerReference], 'Nothing is left to give back.');
        $this->assertNotNull($read);
        $this->assertCount(2, $read->getRefundIds() ?? [], 'One refund each.');
        $this->assertSame(300, $read->getRefundedMoney()?->getAmount());
    }

    /**
     * A payment and a refund made at square outside the plugin are read back.
     */
    public function test_a_payment_and_a_refund_made_at_square_outside_the_plugin_are_read_back(): void
    {
        $settings = $this->squareSettings();
        $run = self::runId();
        $location = (string) $settings->locationId;
        $from = $this->now()->modify('-1 minute');
        // Made at Square outside the plugin, as the register or another tool would.
        $square = $this->square();
        $order = (string) $square->orders->create(new CreateOrderRequest(['idempotencyKey' => 'sbx-order-'.$run, 'order' => new Order([
            'locationId' => $location,
            'lineItems' => [new OrderLineItem(['name' => 'Sample day pass', 'quantity' => '1', 'basePriceMoney' => self::dollars(1000), 'appliedTaxes' => [new OrderLineItemAppliedTax(['taxUid' => 'sample-tax'])]])],
            'taxes' => [new OrderLineItemTax(['uid' => 'sample-tax', 'name' => 'Sample tax', 'percentage' => '7.5', 'scope' => 'LINE_ITEM'])],
        ])]))->getOrder()?->getId();
        $customer = (string) $square->customers->create(new CreateCustomerRequest(['idempotencyKey' => 'sbx-buyer-'.$run, 'givenName' => 'Sample', 'familyName' => 'Buyer', 'emailAddress' => 'sample.buyer.'.$run.'@example.org']))->getCustomer()?->getId();
        $payment = (string) $square->payments->create(new CreatePaymentRequest(['idempotencyKey' => 'sbx-desk-'.$run, 'sourceId' => self::GOOD_TOKEN, 'amountMoney' => self::dollars(1075), 'orderId' => $order, 'customerId' => $customer, 'locationId' => $location, 'autocomplete' => true]))->getPayment()?->getId();
        $refund = $square->refunds->refundPayment(new RefundPaymentRequest(['idempotencyKey' => 'sbx-desk-refund-'.$run, 'paymentId' => $payment, 'amountMoney' => self::dollars(500), 'reason' => 'Sample return']))->getRefund();
        $this->assertNotSame(['', '', ''], [$order, $customer, $payment]);
        $this->assertNotNull($refund);

        $read = $this->waitFor(fn (): ?ExternalPayment => $this->findExternalPayment($payment, $from));
        $orders = $square->orders->batchGet(new BatchGetOrdersRequest(['locationId' => $location, 'orderIds' => [$order]]))->getOrders() ?? [];
        $square->customers->delete(new DeleteCustomersRequest(['customerId' => $customer]));

        $this->assertNull($read->referenceId, 'A payment made outside the plugin carries no reference of the system\'s.');
        $this->assertSame([1075, 75, 500, null], [$read->amount->amount, $read->tax?->amount, $read->givenBack?->amount, $read->givenBackTax], 'A refund of an amount gives back no tax by Square\'s own reckoning.');
        $this->assertSame(['sample.buyer.'.$run.'@example.org', $customer], [$read->payerAddress, $read->providerCustomerReference], 'The customer is read for the address.');
        $this->assertCount(1, $orders);
        $this->assertSame(75, $orders[0]->getNetAmounts()?->getTaxMoney()?->getAmount(), 'The sale\'s order is left as it was.');
    }

    /**
     * A cursor square does not take is answered so the period is read again.
     */
    public function test_a_cursor_square_does_not_take_is_answered_so_the_period_is_read_again(): void
    {
        $now = $this->now();

        $page = $this->plugin()->listExternalPayments(new PaymentPeriodRequest($now->modify('-1 hour'), $now, new PaymentPageRequest('0:no-such-cursor')));

        $this->assertInstanceOf(Refusal::class, $page);
        $this->assertSame(RefusalCode::Unavailable, $page->code);
    }

    /**
     * A saved card is removed at square.
     */
    public function test_a_saved_card_is_removed_at_square(): void
    {
        $plugin = $this->plugin();
        $run = self::runId();
        $saved = $this->checkout($plugin, 'sbx-remove-'.$run, 0, true, self::GOOD_TOKEN);
        $this->assertInstanceOf(PaymentCheckoutResult::class, $saved);
        $this->assertInstanceOf(SavedPaymentMethod::class, $saved->savedMethod);
        $parts = SquareTerms::tokenParts($saved->savedMethod->token);
        $this->assertNotNull($parts);
        [$customer, $card] = $parts;

        $removed = $plugin->deletePaymentMethod($saved->savedMethod->token);
        $read = $this->square()->cards->get(new GetCardsRequest(['cardId' => $card]))->getCard();
        try {
            $this->square()->customers->get(new GetCustomersRequest(['customerId' => $customer]));
            $customerStatus = 200;
        } catch (SquareApiException $refused) {
            $customerStatus = $refused->getStatusCode();
        }
        $after = $plugin->chargePaymentMethod(new PaymentChargeRequest('sbx-after-'.$run, 'sbx-after-'.$run, $saved->savedMethod->token, new Money(100, 'USD'), 'Sandbox after'));
        $again = $plugin->deletePaymentMethod($saved->savedMethod->token);

        $this->assertTrue($removed);
        $this->assertNotNull($read);
        $this->assertFalse($read->getEnabled(), 'Square holds the card disabled.');
        $this->assertSame(404, $customerStatus, 'The customer it was kept under is deleted.');
        $this->assertInstanceOf(PaymentCharge::class, $after);
        $this->assertSame([PaymentOutcome::Failed, PaymentFailureReason::NeverWorks], [$after->outcome, $after->failureReason], 'A card taken off file is charged no more, and fails for good.');
        $this->assertTrue($again, 'A card taken off already is done already.');
    }

    /**
     * What square lists for the hour equals what the plugin recorded to the cent.
     */
    public function test_what_square_lists_for_the_hour_equals_what_the_plugin_recorded_to_the_cent(): void
    {
        $plugin = $this->plugin();
        $run = self::runId();
        $from = $this->now()->modify('-1 minute');
        $sale = $this->checkout($plugin, 'sbx-hour-sale-'.$run, 1234, true, self::GOOD_TOKEN);
        $this->assertInstanceOf(PaymentCheckoutResult::class, $sale);
        $this->assertNotNull($sale->charge);
        $this->assertNotNull($sale->savedMethod);
        $renewal = $plugin->chargePaymentMethod(new PaymentChargeRequest('sbx-hour-renew-'.$run, 'sbx-hour-renew-'.$run, $sale->savedMethod->token, new Money(567, 'USD'), 'Sandbox hour'));
        $this->assertInstanceOf(PaymentCharge::class, $renewal);
        $refund = $plugin->refund(new PaymentRefundRequest('sbx-hour-refund-'.$run, 'sbx-hour-refund-'.$run, 'sbx-hour-sale-'.$run, (string) $sale->charge->providerReference, new Money(200, 'USD'), new Money(1234, 'USD')));
        $this->assertInstanceOf(PaymentRefund::class, $refund);
        $recorded = [(string) $sale->charge->providerReference => $sale->charge, (string) $renewal->providerReference => $renewal];

        $listed = $this->waitFor(function () use ($recorded, $from): ?array {
            $own = array_filter($this->listExternalPayments($from), static fn (ExternalPayment $payment): bool => isset($recorded[$payment->providerReference]));

            return count($own) === count($recorded) ? array_values($own) : null;
        });

        foreach ($listed as $payment) {
            $charge = $recorded[$payment->providerReference];
            $this->assertSame([$charge->referenceId, $charge->amount->amount, $charge->amount->currency], [$payment->referenceId, $payment->amount->amount, $payment->amount->currency], 'Each payment Square lists carries the system\'s reference and the amount recorded.');
        }
        $this->assertSame(1234 + 567, array_sum(array_map(static fn (ExternalPayment $payment): int => $payment->amount->amount, $listed)));
        $this->assertSame($refund->amount->amount, array_sum(array_map(static fn (ExternalPayment $payment): int => $payment->givenBack->amount ?? 0, $listed)), 'What was given back is what the refund recorded.');
        $this->assertTrue($plugin->deletePaymentMethod($sale->savedMethod->token));
    }

    /**
     * A payout square paid adds up from its entries.
     */
    public function test_a_payout_square_paid_adds_up_from_its_entries(): void
    {
        $settings = $this->squareSettings();
        $paid = [];
        // The first page of the location's payouts alone, as the SDK's pager reads it.
        foreach ($this->square()->payouts->list(new ListPayoutsRequest(['locationId' => (string) $settings->locationId, 'limit' => 20]))->getPages() as $page) {
            $paid = array_values(array_filter($page->getItems(), static fn (Payout $payout): bool => $payout->getStatus() === 'PAID'));

            break;
        }
        if ($paid === []) {
            $this->markTestSkipped('The sandbox seller has no payout Square paid yet.');
        }
        $at = SquareTerms::time($paid[0]->getCreatedAt());
        $this->assertNotNull($at);

        $page = $this->plugin()->listSettlements(new PaymentPeriodRequest($at->modify('-1 second'), $at->modify('+1 second')));

        $this->assertInstanceOf(PaymentSettlementPage::class, $page);
        $found = array_values(array_filter($page->settlements, static fn (object $settlement): bool => $settlement->providerReference === $paid[0]->getId()));
        $this->assertCount(1, $found);
        $settlement = $found[0];
        $this->assertSame($paid[0]->getAmountMoney()?->getAmount(), $settlement->net->amount);
        $this->assertSame($settlement->net->amount, $settlement->gross->amount - ($settlement->returned->amount ?? 0) - $settlement->fees->amount + ($settlement->adjustments->amount ?? 0), 'What it paid out is what its charges took, less what was given back and its fees.');
        $this->assertNull($settlement->adjustments, 'Its entries account for all it paid out.');
    }

    /**
     * A lost charge is found within the stretch it was sent in, and a location square lacks is not the card gone.
     */
    public function test_a_lost_charge_is_found_within_the_stretch_it_was_sent_in_and_a_location_square_lacks_is_not_the_card_gone(): void
    {
        $store = new MemoryPluginStore;
        $run = self::runId();
        $plugin = $this->plugin($store);
        $saved = $this->checkout($plugin, 'sbx-stretch-'.$run, 0, true, self::GOOD_TOKEN);
        $this->assertInstanceOf(PaymentCheckoutResult::class, $saved);
        $this->assertNotNull($saved->savedMethod);
        $charge = $plugin->chargePaymentMethod(new PaymentChargeRequest('sbx-stretch-charge-'.$run, 'sbx-stretch-charge-'.$run, $saved->savedMethod->token, new Money(100, 'USD'), 'Sandbox charge'));
        $this->assertInstanceOf(PaymentCharge::class, $charge);

        $soon = $this->plugin($store)->getCharge('sbx-stretch-charge-'.$run);
        $found = $this->waitFor(fn (): ?PaymentCharge => ($read = $this->plugin($store)->getCharge('sbx-stretch-charge-'.$run)) instanceof PaymentCharge ? $read : null);
        $elsewhere = $this->plugin($store, ['locationId' => 'LNOSUCHLOCATION1'])->chargePaymentMethod(new PaymentChargeRequest('sbx-elsewhere-'.$run, 'sbx-elsewhere-'.$run, $saved->savedMethod->token, new Money(100, 'USD'), 'Sandbox elsewhere'));

        $this->assertNotNull($soon, 'Moments after it was sent, a charge Square\'s list may not show yet is never answered as none.');
        $this->assertSame($charge->providerReference, $found->providerReference, 'Its id forgotten, the charge is read from the payments made while it was sent.');
        $this->assertInstanceOf(Refusal::class, $elsewhere, 'A location Square does not have is never the card gone for good.');
        $this->assertSame(RefusalCode::Unavailable, $elsewhere->code);
        $this->assertTrue($plugin->deletePaymentMethod($saved->savedMethod->token));
    }

    /**
     * Begin and complete a checkout with one of the sandbox's test tokens.
     *
     * @param  SquarePlugin  $plugin  The plugin.
     * @param  string  $reference  The checkout's reference, its key too.
     * @param  int  $cents  What it charges.
     * @param  bool  $save  Whether it saves the card.
     * @param  string  $token  The sandbox's test token.
     */
    private function checkout(SquarePlugin $plugin, string $reference, int $cents, bool $save, string $token): PaymentCheckoutResult|Refusal
    {
        $begun = $plugin->createCheckout(new PaymentCheckoutRequest($reference, $reference, new Money($cents, 'USD'), $save, 'Sandbox checkout'));
        $this->assertInstanceOf(PaymentCheckout::class, $begun);

        return $plugin->completeCheckout(new PaymentCheckoutCompletion($reference, $reference, new Money($cents, 'USD'), $save, 'Sandbox checkout', ['sourceId' => $token, 'checkout' => $begun->providerReference], $begun->providerReference));
    }

    /**
     * Every payment the plugin reads in from a moment to now, every page.
     *
     * @param  \DateTimeImmutable  $from  The moment.
     * @return list<ExternalPayment>
     */
    private function listExternalPayments(\DateTimeImmutable $from): array
    {
        $until = $this->now()->modify('+1 minute');
        $payments = [];
        $cursor = null;
        do {
            $page = $this->plugin()->listExternalPayments(new PaymentPeriodRequest($from, $until, new PaymentPageRequest($cursor)));
            $this->assertInstanceOf(ExternalPaymentPage::class, $page);
            $payments = [...$payments, ...$page->payments];
            $cursor = $page->nextCursor;
        } while ($cursor !== null);

        return $payments;
    }

    /**
     * The payment the plugin reads in by Square's id, made since a moment; null while it is not listed.
     *
     * @param  string  $id  Square's id for the payment.
     * @param  \DateTimeImmutable  $from  The moment.
     */
    private function findExternalPayment(string $id, \DateTimeImmutable $from): ?ExternalPayment
    {
        foreach ($this->listExternalPayments($from) as $payment) {
            if ($payment->providerReference === $id) {
                return $payment;
            }
        }

        return null;
    }

    /**
     * How many payments of the last hour Square lists under a reference.
     *
     * @param  string  $reference  The reference.
     */
    private function paymentsUnder(string $reference): int
    {
        $count = 0;
        // The SDK's pager reads every page in turn, following Square's cursor.
        foreach ($this->square()->payments->list(new ListPaymentsRequest(['locationId' => (string) $this->squareSettings()->locationId, 'beginTime' => SquareTerms::timeText($this->now()->modify('-1 hour')), 'limit' => 100])) as $payment) {
            $count += $payment->getReferenceId() === $reference ? 1 : 0;
        }

        return $count;
    }

    /**
     * Wait for Square's list to show what was just made: look again a second apart until a look answers
     * something, and fail past the limit.
     *
     * @template T
     *
     * @param  \Closure(): ?T  $look  One look; null while it is not shown.
     * @return T
     */
    private function waitFor(\Closure $look): mixed
    {
        $deadline = microtime(true) + self::WAIT_SECONDS;
        do {
            $found = $look();
            if ($found !== null) {
                return $found;
            }
            usleep(self::LOOK_EVERY);
        } while (microtime(true) < $deadline);
        $this->fail('Square\'s list did not show it within '.self::WAIT_SECONDS.' seconds.');
    }

    /**
     * The time now, from the clock the plugin is given.
     */
    private function now(): \DateTimeImmutable
    {
        return $this->app->make(ClockInterface::class)->now();
    }

    /**
     * A run's own part of its references: random, in letters alone, so no run of digits reads as a card's number.
     */
    private static function runId(): string
    {
        return strtr(bin2hex(random_bytes(6)), '0123456789', 'ghijklmnop');
    }

    /**
     * Square's SDK client under the sandbox's settings, as the plugin makes it.
     */
    private function square(): SquareClient
    {
        return $this->app->make(SquareSdk::class)->client($this->squareSettings());
    }

    /**
     * An amount in dollars as Square's SDK takes it.
     *
     * @param  int  $cents  The amount, in cents.
     */
    private static function dollars(int $cents): SquareMoney
    {
        return new SquareMoney(['amount' => $cents, 'currency' => 'USD']);
    }

    /**
     * The sandbox's settings, read as the plugin reads them.
     */
    private function squareSettings(): SquareSettings
    {
        return SquareSettings::read(new PluginSettings($this->settings()));
    }

    /**
     * The plugin with the sandbox's settings, made as the registry makes it.
     *
     * @param  ?MemoryPluginStore  $store  Its store, kept across plugins where given.
     * @param  array<string, string|bool>  $changes  Settings that differ from the sandbox's.
     * @param  ?SquareSdk  $sdk  Square's SDK, where a case keeps what it sent; the container's otherwise.
     */
    private function plugin(?MemoryPluginStore $store = null, array $changes = [], ?SquareSdk $sdk = null): SquarePlugin
    {
        $sdk ??= $this->app->make(SquareSdk::class);
        $clock = $this->app->make(ClockInterface::class);

        return new SquarePlugin(
            new PluginContext('Square', new PluginSettings([...$this->settings(), ...$changes]), $store ?? new MemoryPluginStore, new MemoryPluginCache($clock)),
            $sdk,
            new NotificationProof,
            new SquareReading($sdk, $this->app->make(LoggerInterface::class)),
            new NotificationReport,
            $clock,
            $this->app->make(LoggerInterface::class),
        );
    }

    /**
     * The sandbox's settings; the test is skipped when none are given.
     *
     * @return array<string, string|bool>
     */
    private function settings(): array
    {
        $given = $this->app->make(Repository::class)->get('sandbox.Square');
        $sandbox = is_string($given) ? json_decode($given, true) : null;
        if (! is_array($sandbox) || ! is_array($sandbox['settings'] ?? null)) {
            $this->markTestSkipped('MH_SANDBOX_SQUARE is not set to the sandbox\'s settings.');
        }
        $settings = [];
        foreach ($sandbox['settings'] as $key => $value) {
            if (is_string($key) && (is_string($value) || is_bool($value))) {
                $settings[$key] = $value;
            }
        }
        // A run against the sandbox holds the plugin to it, as a development site does.
        $settings['sandbox'] = true;

        return $settings;
    }
}
