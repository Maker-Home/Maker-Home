<?php

declare(strict_types=1);

namespace Plugins\PayPal\Tests;

use apimatic\jsonmapper\JsonMapperException;
use App\Contracts\Capabilities\PaymentCharge;
use App\Contracts\Capabilities\PaymentChargeRequest;
use App\Contracts\Capabilities\PaymentCheckout;
use App\Contracts\Capabilities\PaymentCheckoutCompletion;
use App\Contracts\Capabilities\PaymentCheckoutRequest;
use App\Contracts\Capabilities\PaymentCheckoutResult;
use App\Contracts\Capabilities\PaymentRefund;
use App\Contracts\Capabilities\PaymentRefundRequest;
use App\Contracts\Capabilities\PluginFailure;
use App\Contracts\Capabilities\PluginSettings;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\PaymentFailureReason;
use App\Enums\Integrations\PaymentOutcome;
use App\Support\Integrations\IntegrationSettings;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use PaypalServerSdkLib\Environment;
use PaypalServerSdkLib\Exceptions\ApiException;
use PaypalServerSdkLib\Http\ApiResponse;
use PaypalServerSdkLib\Http\HttpRequest;
use PaypalServerSdkLib\Http\HttpResponse;
use PHPUnit\Framework\TestCase;
use Plugins\PayPal\PayPalApi;
use Plugins\PayPal\PayPalResponse;
use Plugins\PayPal\PayPalSettings;
use Tests\Support\Integrations\StoppedClock;

/**
 * A saved card or PayPal account charged with the payer away (docs/design.md section 8.2, PAY-16, R162,
 * D277): by an order made with no payment source, kept under the charge's reference before anything is
 * captured, then captured with the vault's id and a stored credential the merchant started, under the
 * request's idempotency key, a card's sent as recurring or unscheduled as the request says. A charge PayPal turned down, and a method the vault no longer holds, fail
 * and are kept so, and a repeat asks PayPal to take nothing again. A capture PayPal may have made is
 * never answered as not done; it is read again by the reference and taken once. Nothing of the method's
 * token is in a fault.
 */
final class PayPalSavedChargeTest extends TestCase
{
    private const string ORDERS = PayPalSettings::API['sandbox'].'/v2/checkout/orders';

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
     * A saved card is charged by an order with no source captured with its vault id as the merchant's charge.
     */
    public function test_a_saved_card_is_charged_by_an_order_with_no_source_captured_with_its_vault_id_as_the_merchant_s_charge(): void
    {
        $token = $this->savedCard('charged-card-save-0001');
        $request = $this->charge('charged-card-0001', $token);

        $charge = $this->harness->plugin()->chargePaymentMethod($request);

        $this->assertInstanceOf(PaymentCharge::class, $charge);
        $this->assertSame([PaymentOutcome::Succeeded, $request->referenceId, 1800, true], [$charge->outcome, $charge->referenceId, $charge->amount->amount, $charge->captured]);
        $created = $this->made()[0];
        $this->assertArrayNotHasKey('payment_source', $created->data(), 'An order made with no payment source takes nothing by itself.');
        $this->assertSame(['currency_code' => 'USD', 'value' => '18.00'], $created->data()['purchase_units'][0]['amount']);
        $orderId = (string) array_key_last($this->harness->paypal->orders());
        $captures = $this->harness->paypal->requestsTo('POST', self::ORDERS.'/'.$orderId.'/capture');
        $this->assertCount(1, $captures);
        $this->assertSame(['card' => ['vault_id' => $token, 'stored_credential' => ['payment_initiator' => 'MERCHANT', 'payment_type' => 'UNSCHEDULED', 'usage' => 'SUBSEQUENT']]], $captures[0]->data()['payment_source']);
        $this->assertSame([$request->idempotencyKey], $captures[0]->header('PayPal-Request-Id'));
        $this->assertSame(1, $this->harness->paypal->timesTaken($request->referenceId));
    }

    /**
     * A saved card's charge said to be recurring is sent to PayPal as recurring, and one not said to be as unscheduled.
     */
    public function test_a_saved_card_s_recurring_charge_is_sent_as_recurring_and_any_other_as_unscheduled(): void
    {
        $token = $this->savedCard('charged-series-save-0001');
        $plugin = $this->harness->plugin();
        $sent = [];
        foreach (['charged-series-0001' => true, 'charged-single-0001' => false] as $reference => $recurring) {
            $charge = $plugin->chargePaymentMethod(new PaymentChargeRequest($reference, 'key-'.$reference, $token, new Money(1800, 'USD'), 'Monthly dues', $recurring));
            $this->assertInstanceOf(PaymentCharge::class, $charge);
            $this->assertSame(PaymentOutcome::Succeeded, $charge->outcome);
            $orderId = (string) array_key_last($this->harness->paypal->orders());
            $sent[$reference] = $this->harness->paypal->requestsTo('POST', self::ORDERS.'/'.$orderId.'/capture')[0]->data()['payment_source']['card']['stored_credential'];
        }

        $this->assertSame([
            'charged-series-0001' => ['payment_initiator' => 'MERCHANT', 'payment_type' => 'RECURRING', 'usage' => 'SUBSEQUENT'],
            'charged-single-0001' => ['payment_initiator' => 'MERCHANT', 'payment_type' => 'UNSCHEDULED', 'usage' => 'SUBSEQUENT'],
        ], $sent);
    }

    /**
     * A saved PayPal account's charge says no pattern of use, recurring or not, since it must match how the account was saved.
     */
    public function test_a_saved_paypal_account_s_recurring_charge_says_no_pattern_of_use(): void
    {
        $plugin = $this->harness->plugin();
        $save = new PaymentCheckoutRequest('charged-acct-series-save-0001', 'key-charged-acct-series-save-0001', new Money(0, 'USD'), true, 'Save an account', 'https://frontend.example.org/checkout/return', 'https://frontend.example.org/checkout/cancel', 'Zq3x9KfT2mWbN8vRpL4s');
        $start = $plugin->createCheckout($save);
        $this->assertInstanceOf(PaymentCheckout::class, $start);
        $this->harness->paypal->approve((string) $start->providerReference);
        $saved = $plugin->completeCheckout(new PaymentCheckoutCompletion($save->referenceId, 'done-'.$save->referenceId, $save->amount, true, $save->description, ['state' => 'Zq3x9KfT2mWbN8vRpL4s'], $start->providerReference));
        $this->assertInstanceOf(PaymentCheckoutResult::class, $saved);
        $token = (string) $saved->savedMethod?->token;

        $charge = $plugin->chargePaymentMethod(new PaymentChargeRequest('charged-acct-series-0001', 'key-charged-acct-series-0001', $token, new Money(1800, 'USD'), 'Monthly dues', true));

        $this->assertInstanceOf(PaymentCharge::class, $charge);
        $this->assertSame(PaymentOutcome::Succeeded, $charge->outcome);
        $orderId = (string) array_key_last($this->harness->paypal->orders());
        $capture = $this->harness->paypal->requestsTo('POST', self::ORDERS.'/'.$orderId.'/capture')[0];
        $this->assertSame(['paypal' => ['vault_id' => $token, 'stored_credential' => ['payment_initiator' => 'MERCHANT', 'usage' => 'SUBSEQUENT']]], $capture->data()['payment_source']);
    }

    /**
     * A saved PayPal account is charged as the merchant's charge of a method used before.
     */
    public function test_a_saved_paypal_account_is_charged_as_the_merchant_s_charge_of_a_method_used_before(): void
    {
        $plugin = $this->harness->plugin();
        $save = new PaymentCheckoutRequest('charged-acct-save-0001', 'key-charged-acct-save-0001', new Money(0, 'USD'), true, 'Save an account', 'https://frontend.example.org/checkout/return', 'https://frontend.example.org/checkout/cancel', 'Zq3x9KfT2mWbN8vRpL4s');
        $start = $plugin->createCheckout($save);
        $this->assertInstanceOf(PaymentCheckout::class, $start);
        $this->harness->paypal->approve((string) $start->providerReference);
        $saved = $plugin->completeCheckout(new PaymentCheckoutCompletion($save->referenceId, 'done-'.$save->referenceId, $save->amount, true, $save->description, ['state' => 'Zq3x9KfT2mWbN8vRpL4s'], $start->providerReference));
        $this->assertInstanceOf(PaymentCheckoutResult::class, $saved);
        $token = (string) $saved->savedMethod?->token;

        $charge = $plugin->chargePaymentMethod($this->charge('charged-acct-0001', $token));

        $this->assertInstanceOf(PaymentCharge::class, $charge);
        $this->assertSame(PaymentOutcome::Succeeded, $charge->outcome);
        $orderId = (string) array_key_last($this->harness->paypal->orders());
        $capture = $this->harness->paypal->requestsTo('POST', self::ORDERS.'/'.$orderId.'/capture')[0];
        $this->assertSame(['paypal' => ['vault_id' => $token, 'stored_credential' => ['payment_initiator' => 'MERCHANT', 'usage' => 'SUBSEQUENT']]], $capture->data()['payment_source']);
    }

    /**
     * A charge PayPal turned down is kept failed so a repeat and a read answer it and take nothing.
     */
    public function test_a_charge_paypal_turned_down_is_kept_failed_so_a_repeat_and_a_read_answer_it_and_take_nothing(): void
    {
        $this->harness->paypal->nextMethodChargesEndWith('DECLINED', 'INSTRUMENT_DECLINED');
        $token = $this->savedCard('charged-declined-save-0001');
        $request = $this->charge('charged-declined-0001', $token);
        $plugin = $this->harness->plugin();

        $first = $plugin->chargePaymentMethod($request);
        $sent = count($this->harness->paypal->requests());
        $again = $this->harness->plugin()->chargePaymentMethod($request);
        $read = $plugin->getCharge($request->referenceId);

        foreach ([$first, $again, $read] as $result) {
            $this->assertInstanceOf(PaymentCharge::class, $result);
            $this->assertSame([PaymentOutcome::Failed, PaymentFailureReason::PayerMustAct], [$result->outcome, $result->failureReason]);
        }
        $orderId = (string) array_key_last($this->harness->paypal->orders());
        $this->assertCount(1, $this->harness->paypal->requestsTo('POST', self::ORDERS.'/'.$orderId.'/capture'), 'The repeat reads the order and captures nothing.');
        $this->assertSame([], array_values(array_filter(array_slice($this->harness->paypal->requests(), $sent), static fn (Request $made): bool => $made->method() === 'POST' && $made->url() !== PayPalSettings::API['sandbox'].'/v1/oauth2/token')));
        $this->assertSame(0, $this->harness->paypal->timesTaken($request->referenceId));
    }

    /**
     * A method the vault no longer holds fails for good and makes no order.
     */
    public function test_a_method_the_vault_no_longer_holds_fails_for_good_and_makes_no_order(): void
    {
        $token = $this->savedCard('charged-removed-save-0001');
        $plugin = $this->harness->plugin();
        $this->assertTrue($plugin->deletePaymentMethod($token));
        $before = count($this->made());

        $charge = $plugin->chargePaymentMethod($this->charge('charged-removed-0001', $token));

        $this->assertInstanceOf(PaymentCharge::class, $charge);
        $this->assertSame([PaymentOutcome::Failed, PaymentFailureReason::NeverWorks], [$charge->outcome, $charge->failureReason]);
        $this->assertCount($before, $this->made(), 'No order is made for a method that is gone.');
    }

    /**
     * A method read back with no content, as the sandbox answers a deleted one, fails for good and makes no order.
     */
    public function test_a_method_read_back_with_no_content_as_the_sandbox_answers_a_deleted_one_fails_for_good_and_makes_no_order(): void
    {
        $token = $this->savedCard('charged-empty-save-0001');
        $plugin = $this->harness->plugin();
        $before = count($this->made());
        $this->harness->paypal->respondNext('GET', '#^/v3/vault/payment-tokens/#', 204, '', 'text/plain');

        $charge = $plugin->chargePaymentMethod($this->charge('charged-empty-0001', $token));

        $this->assertInstanceOf(PaymentCharge::class, $charge);
        $this->assertSame([PaymentOutcome::Failed, PaymentFailureReason::NeverWorks], [$charge->outcome, $charge->failureReason]);
        $this->assertCount($before, $this->made());
    }

    /**
     * A capture PayPal may have made throws is read by its reference and a repeat takes once.
     */
    public function test_a_capture_paypal_may_have_made_throws_is_read_by_its_reference_and_a_repeat_takes_once(): void
    {
        $token = $this->savedCard('charged-fault-save-0001');
        $request = $this->charge('charged-fault-0001', $token);
        $this->harness->paypal->captureFault = 'afterTaking';

        try {
            $this->harness->plugin()->chargePaymentMethod($request);
            $this->fail('A capture PayPal failed on its side after taking the money is never answered.');
        } catch (PluginFailure $failure) {
            $this->assertStringNotContainsString($token, $failure->getMessage(), 'A fault names no token.');
        }
        $read = $this->harness->plugin()->getCharge($request->referenceId);
        $again = $this->harness->plugin()->chargePaymentMethod($request);

        $this->assertInstanceOf(PaymentCharge::class, $read, 'The order was kept before it was captured, so the charge is read by its reference.');
        $this->assertSame([PaymentOutcome::Succeeded, 1800], [$read->outcome, $read->amount->amount]);
        $this->assertInstanceOf(PaymentCharge::class, $again);
        $this->assertSame($read->providerReference, $again->providerReference);
        $this->assertSame(1, $this->harness->paypal->timesTaken($request->referenceId));
        $this->assertCount(1, $this->made(), 'The repeat made no second order.');
        $this->assertSame([], array_values(array_filter($this->harness->log->messages('error'), static fn (string $line): bool => str_contains($line, $token))));
    }

    /**
     * A charge sent again under its reference for another amount is refused and takes nothing more.
     */
    public function test_a_charge_sent_again_under_its_reference_for_another_amount_is_refused_and_takes_nothing_more(): void
    {
        $token = $this->savedCard('charged-other-save-0001');
        $plugin = $this->harness->plugin();
        $plugin->chargePaymentMethod($this->charge('charged-other-0001', $token));

        $other = $plugin->chargePaymentMethod(new PaymentChargeRequest('charged-other-0001', 'key-charged-other-0001', $token, new Money(2000, 'USD'), 'Monthly dues'));

        $this->assertInstanceOf(Refusal::class, $other);
        $this->assertSame(RefusalCode::InvalidArgument, $other->code);
        $this->assertSame(1, $this->harness->paypal->timesTaken('charged-other-0001'));
    }

    /**
     * A charge to a saved method is given back from the order made for it.
     */
    public function test_a_charge_to_a_saved_method_is_given_back_from_the_order_made_for_it(): void
    {
        $token = $this->savedCard('charged-refund-save-0001');
        $plugin = $this->harness->plugin();
        $charge = $plugin->chargePaymentMethod($this->charge('charged-refund-0001', $token));
        $this->assertInstanceOf(PaymentCharge::class, $charge);

        $refund = $plugin->refund(new PaymentRefundRequest('charged-refund-back-0001', 'key-charged-refund-back-0001', $charge->referenceId, (string) $charge->providerReference, new Money(800, 'USD'), $charge->amount));

        $this->assertInstanceOf(PaymentRefund::class, $refund);
        $this->assertSame([PaymentOutcome::Succeeded, 800], [$refund->outcome, $refund->amount->amount]);
        $this->assertSame(1, $this->harness->paypal->timesGivenBack('charged-refund-back-0001'));
    }

    /**
     * A part of a unit PayPal takes whole fails for good and asks nobody.
     */
    public function test_a_part_of_a_unit_paypal_takes_whole_fails_for_good_and_asks_nobody(): void
    {
        $charge = $this->harness->plugin()->chargePaymentMethod(new PaymentChargeRequest('charged-forint-0001', 'key-charged-forint-0001', 'vsampletoken', new Money(500050, 'HUF'), 'Monthly dues'));

        $this->assertInstanceOf(PaymentCharge::class, $charge);
        $this->assertSame([PaymentOutcome::Failed, PaymentFailureReason::NeverWorks], [$charge->outcome, $charge->failureReason]);
        $this->assertSame([], $this->harness->paypal->requests());
    }

    /**
     * With the sandbox setting off every call goes to PayPal's live system.
     */
    public function test_with_the_sandbox_setting_off_every_call_goes_to_paypal_s_live_system(): void
    {
        $api = new PayPalApi(new Factory, new StoppedClock(new \DateTimeImmutable('@1800000000')));
        $environment = static fn (?bool $sandbox): string => $api->client(PayPalSettings::read(new PluginSettings(array_filter([...PayPalHarness::settings(), PayPalSettings::SANDBOX_SETTING => $sandbox], static fn (string|bool|null $value): bool => $value !== null))))->getEnvironment();

        $this->assertSame([Environment::PRODUCTION, Environment::PRODUCTION, Environment::SANDBOX], [$environment(false), $environment(null), $environment(true)], 'Off, or not set, is the live system, and the library is always told which.');
    }

    /**
     * The library's client keeps its time limit inside the registry's and tries nothing again.
     */
    public function test_the_library_s_client_keeps_its_time_limit_inside_the_registry_s_and_tries_nothing_again(): void
    {
        $api = new PayPalApi(new Factory, new StoppedClock(new \DateTimeImmutable('@1800000000')));
        $settings = PayPalSettings::read(new PluginSettings(PayPalHarness::settings()));

        $client = $api->client($settings);
        $again = $api->client($settings);
        $other = $api->client(PayPalSettings::read(new PluginSettings([...PayPalHarness::settings(), 'clientSecret' => 'AnotherSecretValue0123456789'])));

        $this->assertSame([PayPalApi::TIMEOUT_SECONDS, false, 0], [$client->getTimeout(), $client->shouldEnableRetries(), $client->getNumberOfRetries()]);
        $this->assertLessThan(IntegrationSettings::DEFAULT_CALL_SECONDS, PayPalApi::TIMEOUT_SECONDS);
        $this->assertSame($client, $again, 'One client, and so one access token, serves every call with the same settings.');
        $this->assertNotSame($client, $other, 'Credentials changed make a client of their own.');
        $this->assertSame([], $this->harness->paypal->requests(), 'Making a client sends nothing.');
    }

    /**
     * An answer the library cannot read, or one past the size limit, is a fault and never an answer.
     */
    public function test_an_answer_the_library_cannot_read_or_one_past_the_size_limit_is_a_fault_and_never_an_answer(): void
    {
        $settings = PayPalSettings::read(new PluginSettings(PayPalHarness::settings()));
        $unread = new PayPalApi(new Factory, new StoppedClock(new \DateTimeImmutable('@1800000000')), static fn (string $method, array $options): ApiResponse => throw new JsonMapperException('Required property "id" of class Order is missing.'));
        $large = new PayPalApi(new Factory, new StoppedClock(new \DateTimeImmutable('@1800000000')), static fn (string $method, array $options): ApiResponse => new ApiResponse(new HttpRequest('GET'), 200, null, [], null, '{"id":"'.str_repeat('A', PayPalApi::MAXIMUM_BYTES).'"}'));
        $faults = [];

        foreach ([$unread, $large] as $api) {
            try {
                $api->getOrder($settings, 'AB12345CD678901EF');
            } catch (PluginFailure $failure) {
                $faults[] = $failure->getMessage();
            }
        }

        $this->assertSame(["PayPal's answer to GET /v2/checkout/orders/{id} is not of the shape its documentation gives.", "PayPal's answer to GET /v2/checkout/orders/{id} was larger than the plugin takes."], $faults);
    }

    /**
     * A failure the library raises with PayPal's answer in it is read as that answer.
     */
    public function test_a_failure_the_library_raises_with_paypal_s_answer_in_it_is_read_as_that_answer(): void
    {
        $settings = PayPalSettings::read(new PluginSettings(PayPalHarness::settings()));
        $api = new PayPalApi(new Factory, new StoppedClock(new \DateTimeImmutable('@1800000000')), static fn (string $method, array $options): ApiResponse => throw new ApiException('HTTP Response Not OK', new HttpRequest('GET'), new HttpResponse(404, [], '{"name":"RESOURCE_NOT_FOUND","message":"The specified resource does not exist."}')));

        $result = $api->getOrder($settings, 'AB12345CD678901EF');

        $this->assertInstanceOf(PayPalResponse::class, $result);
        $this->assertTrue($result->notFound());
    }

    /**
     * A card saved on the card fields with nothing charged: its token.
     *
     * @param  string  $reference  The checkout's reference.
     */
    private function savedCard(string $reference): string
    {
        $plugin = $this->harness->plugin();
        $request = new PaymentCheckoutRequest($reference, 'key-'.$reference, new Money(0, 'USD'), true, 'Save a card');
        $start = $plugin->createCheckout($request);
        $this->assertInstanceOf(PaymentCheckout::class, $start);
        $id = (string) $start->providerReference;
        $this->harness->paypal->approve($id);
        $saved = $plugin->completeCheckout(new PaymentCheckoutCompletion($reference, 'done-'.$reference, $request->amount, true, $request->description, ['checkout' => $id, 'setupToken' => $id], $id));
        $this->assertInstanceOf(PaymentCheckoutResult::class, $saved);
        $this->assertNotNull($saved->savedMethod);

        return $saved->savedMethod->token;
    }

    /**
     * A charge of 18.00 to a saved method.
     *
     * @param  string  $reference  Its reference.
     * @param  string  $token  The method's token.
     */
    private function charge(string $reference, string $token): PaymentChargeRequest
    {
        return new PaymentChargeRequest($reference, 'key-'.$reference, $token, new Money(1800, 'USD'), 'Monthly dues');
    }

    /**
     * Every order made, in order: the calls that make one, and no capture.
     *
     * @return list<Request>
     */
    private function made(): array
    {
        return array_values(array_filter($this->harness->paypal->requestsTo('POST', self::ORDERS), static fn (Request $made): bool => $made->url() === self::ORDERS));
    }
}
