<?php

declare(strict_types=1);

namespace Plugins\PayPal\Tests;

use App\Contracts\Capabilities\PaymentCheckoutCompletion;
use App\Contracts\Capabilities\PaymentCheckoutOutcome;
use App\Contracts\Capabilities\PaymentCheckoutRequest;
use App\Contracts\Capabilities\PaymentCheckoutStart;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\PaymentMethodType;
use App\Enums\Integrations\PaymentOutcome;
use App\Enums\Integrations\PaymentPresentationType;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use Illuminate\Http\Client\Request;
use PHPUnit\Framework\TestCase;
use Plugins\PayPal\CheckoutFields;
use Plugins\PayPal\PayPalSettings;
use Plugins\PayPal\PayPalValues;

/**
 * PayPal's button and card fields on the checkout page (docs/design.md PAY-1, PAY-2, SEC-18, D277, D294):
 * a checkout begins one order for each payment source the page draws, PayPal's and a card's, or two setup
 * tokens for one that only saves, both kept under the checkout's reference before anything is captured,
 * and shows them under the REST app's client id, with no secret, the nonce's attribute named. Whichever
 * PayPal approved is captured once, from the script's entry or from the query of a payer PayPal's script
 * sent the whole page away, its twin read first and never captured, and only an entry of that checkout
 * completes it. A checkout given no way back that saves draws the card fields alone, since PayPal makes no
 * such order or setup token for its button.
 */
final class PayPalCheckoutFieldsTest extends TestCase
{
    private const string ORDERS = PayPalSettings::API['sandbox'].'/v2/checkout/orders';

    private const string SETUPS = PayPalSettings::API['sandbox'].'/v3/vault/setup-tokens';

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
     * A checkout begins an order for the button and one for the card fields keeps both and takes nothing.
     */
    public function test_a_checkout_begins_an_order_for_the_button_and_one_for_the_card_fields_keeps_both_and_takes_nothing(): void
    {
        $request = $this->checkout('fields-begin-0001', 2500, false);

        $start = $this->harness->plugin()->beginCheckout($request);

        $this->assertInstanceOf(PaymentCheckoutStart::class, $start);
        $presentation = $start->presentation;
        $settings = $presentation->settings;
        $this->assertSame(PaymentPresentationType::Fields, $presentation->type);
        $this->assertSame(['https://www.paypal.com/sdk/js?client-id='.RecordedPayPal::CLIENT_ID.'&components=buttons,card-fields&currency=USD&intent=capture&disable-funding=paylater,credit'], $presentation->scripts, 'Neither Pay Later nor PayPal Credit is offered.');
        $this->assertSame('data-csp-nonce', $presentation->nonceAttribute, 'PayPal\'s script reads the page\'s nonce from this attribute.');
        $this->assertSame(['type', 'checkout', 'paypal', 'card'], array_keys($settings));
        $this->assertSame(['order', $start->companyReference, $start->companyReference], [$settings['type'], $settings['checkout'], $settings['paypal']], 'The checkout\'s id is the button\'s order.');
        $this->assertIsString($settings['card']);
        $this->assertNotSame($settings['paypal'], $settings['card']);
        $this->assertSame(array_fill(0, 5, CheckoutFields::HOSTS), [$presentation->hosts->scriptHosts, $presentation->hosts->frameHosts, $presentation->hosts->connectHosts, $presentation->hosts->imageHosts, $presentation->hosts->styleHosts]);
        $this->assertSame([], $presentation->hosts->fontHosts);
        $this->assertStringNotContainsString(RecordedPayPal::CLIENT_SECRET, (string) json_encode([$presentation->scripts, $settings]), 'The page is given no secret.');
        $created = $this->made(self::ORDERS);
        $this->assertCount(2, $created, 'One order for each payment source the page draws.');
        $this->assertSame([[$request->idempotencyKey], [$request->idempotencyKey.':card']], [$created[0]->header('PayPal-Request-Id'), $created[1]->header('PayPal-Request-Id')]);
        $paypal = $created[0]->data()['payment_source'];
        $this->assertSame(['paypal'], array_keys($paypal));
        $this->assertSame([self::RETURN.'?state='.self::STATE, self::CANCEL.'?state='.self::STATE], [$paypal['paypal']['experience_context']['return_url'], $paypal['paypal']['experience_context']['cancel_url']], 'PayPal\'s script may send the whole page away, so the button\'s order carries the way back.');
        $this->assertArrayNotHasKey('attributes', $paypal['paypal'], 'Nothing is saved.');
        $this->assertSame(['card' => ['attributes' => ['verification' => ['method' => 'SCA_WHEN_REQUIRED']]]], $created[1]->data()['payment_source'], 'The card fields\' order carries a card as its source, no card at all, and is not kept in the vault.');
        foreach ($created as $order) {
            $this->assertSame([PayPalValues::customId($request->reference), ['currency_code' => 'USD', 'value' => '25.00']], [$order->data()['purchase_units'][0]['custom_id'], $order->data()['purchase_units'][0]['amount']]);
        }
        $kept = (array) $this->harness->store->get('checkout:'.$request->reference);
        $this->assertSame([$settings['paypal'], $settings['card']], [$kept['begun'][0]['paypal'] ?? null, $kept['begun'][0]['card'] ?? null], 'Both are kept before anything is captured.');
        $this->assertSame(0, $this->harness->paypal->timesTaken($request->reference));
    }

    /**
     * A checkout that only saves begins a setup token for the button and one for the card fields.
     */
    public function test_a_checkout_that_only_saves_begins_a_setup_token_for_the_button_and_one_for_the_card_fields(): void
    {
        $request = $this->checkout('fields-setups-0001', 0, true);

        $start = $this->harness->plugin()->beginCheckout($request);

        $this->assertInstanceOf(PaymentCheckoutStart::class, $start);
        $made = $this->made(self::SETUPS);
        $this->assertCount(2, $made);
        $this->assertSame([], $this->harness->paypal->requestsTo('POST', self::ORDERS), 'A checkout that only saves makes no order.');
        $paypal = $made[0]->data()['payment_source']['paypal'];
        $this->assertSame(['MERCHANT', 'SETUP_NOW', self::RETURN.'?state='.self::STATE], [$paypal['usage_type'], $paypal['experience_context']['user_action'], $paypal['experience_context']['return_url']]);
        $this->assertSame(['card' => ['verification_method' => 'SCA_WHEN_REQUIRED', 'experience_context' => ['return_url' => self::RETURN.'?state='.self::STATE, 'cancel_url' => self::CANCEL.'?state='.self::STATE, 'user_action' => 'CONTINUE']]], $made[1]->data()['payment_source'], 'PayPal keeps a card setup token that asks for the bank\'s check without these addresses unapproved.');
        $this->assertSame(['setup', $start->companyReference], [$start->presentation->settings['type'], $start->presentation->settings['paypal']]);
        $this->assertTrue($this->harness->paypal->isSetup((string) $start->presentation->settings['card']));
    }

    /**
     * A card typed into the fields is captured once its twin read first and never captured.
     */
    public function test_a_card_typed_into_the_fields_is_captured_once_its_twin_read_first_and_never_captured(): void
    {
        $plugin = $this->harness->plugin();
        $request = $this->checkout('fields-card-save-0001', 2500, true);
        $start = $plugin->beginCheckout($request);
        $this->assertInstanceOf(PaymentCheckoutStart::class, $start);
        [$paypal, $card] = $this->ids($start);
        $this->harness->paypal->approve($card);
        $completion = $this->completion($request, $start, ['checkout' => (string) $start->companyReference, 'orderId' => $card]);

        $first = $plugin->completeCheckout($completion);
        $again = $this->harness->plugin()->completeCheckout($completion);

        $this->assertSame(['store_in_vault' => 'ON_SUCCESS'], $this->made(self::ORDERS)[1]->data()['payment_source']['card']['attributes']['vault']);
        foreach ([$first, $again] as $outcome) {
            $this->assertInstanceOf(PaymentCheckoutOutcome::class, $outcome);
            $this->assertSame([PaymentOutcome::Succeeded, 2500], [$outcome->charge?->outcome, $outcome->charge?->amount->amount]);
            $this->assertSame([PaymentMethodType::Card, 'Visa', '4242'], [$outcome->savedMethod?->type, $outcome->savedMethod?->brand, $outcome->savedMethod?->lastFour]);
        }
        $this->assertInstanceOf(PaymentCheckoutOutcome::class, $first);
        $this->assertInstanceOf(PaymentCheckoutOutcome::class, $again);
        $this->assertSame($first->savedMethod?->token, $again->savedMethod?->token);
        $this->assertSame(1, $this->harness->paypal->timesTaken($request->reference));
        $this->assertCount(1, $this->harness->paypal->requestsTo('POST', self::ORDERS.'/'.$card.'/capture'));
        $this->assertSame([], $this->harness->paypal->requestsTo('POST', self::ORDERS.'/'.$paypal.'/capture'), 'The button\'s order is left to run out.');
        $calls = array_map(static fn (Request $made): string => $made->method().' '.$made->url(), $this->harness->paypal->requests());
        $this->assertLessThan(array_search('POST '.self::ORDERS.'/'.$card.'/capture', $calls, true), array_search('GET '.self::ORDERS.'/'.$paypal, $calls, true), 'The twin is read before the capture.');
    }

    /**
     * The button's order is captured once from the script's entry or from the payer's return.
     */
    public function test_the_button_s_order_is_captured_once_from_the_script_s_entry_or_from_the_payer_s_return(): void
    {
        $plugin = $this->harness->plugin();
        $request = $this->checkout('fields-button-0001', 2500, false);
        $start = $plugin->beginCheckout($request);
        $this->assertInstanceOf(PaymentCheckoutStart::class, $start);
        [$paypal, $card] = $this->ids($start);
        $this->harness->paypal->approve($paypal);

        $byScript = $plugin->completeCheckout($this->completion($request, $start, ['checkout' => $paypal, 'orderId' => $paypal]));
        $byReturn = $plugin->completeCheckout(new PaymentCheckoutCompletion($request->reference, 'return-'.$request->reference, $request->amount, false, $request->description, ['token' => $paypal, 'PayerID' => 'LPLWNMTBWMFAY', 'state' => self::STATE], $start->companyReference));

        $this->assertInstanceOf(PaymentCheckoutOutcome::class, $byScript);
        $this->assertInstanceOf(PaymentCheckoutOutcome::class, $byReturn);
        $this->assertSame(PaymentOutcome::Succeeded, $byScript->charge?->outcome);
        $this->assertSame($byScript->charge->companyReference, $byReturn->charge?->companyReference);
        $this->assertSame(1, $this->harness->paypal->timesTaken($request->reference));
        $this->assertCount(1, $this->harness->paypal->requestsTo('POST', self::ORDERS.'/'.$paypal.'/capture'));
        $this->assertSame([], $this->harness->paypal->requestsTo('POST', self::ORDERS.'/'.$card.'/capture'));
    }

    /**
     * A completion naming the twin of a captured order answers that capture and captures nothing more.
     */
    public function test_a_completion_naming_the_twin_of_a_captured_order_answers_that_capture_and_captures_nothing_more(): void
    {
        $plugin = $this->harness->plugin();
        $request = $this->checkout('fields-twin-0001', 2500, false);
        $start = $plugin->beginCheckout($request);
        $this->assertInstanceOf(PaymentCheckoutStart::class, $start);
        [$paypal, $card] = $this->ids($start);
        $this->harness->paypal->approve($card);
        $this->harness->paypal->approve($paypal);

        $paid = $plugin->completeCheckout($this->completion($request, $start, ['checkout' => $paypal, 'orderId' => $card]));
        $twin = $plugin->completeCheckout(new PaymentCheckoutCompletion($request->reference, 'twin-'.$request->reference, $request->amount, false, $request->description, ['checkout' => $paypal, 'orderId' => $paypal], $start->companyReference));

        $this->assertInstanceOf(PaymentCheckoutOutcome::class, $paid);
        $this->assertInstanceOf(PaymentCheckoutOutcome::class, $twin);
        $this->assertSame($paid->charge?->companyReference, $twin->charge?->companyReference, 'The second completion answers the capture the first made.');
        $this->assertSame(1, $this->harness->paypal->timesTaken($request->reference));
        $this->assertSame([], $this->harness->paypal->requestsTo('POST', self::ORDERS.'/'.$paypal.'/capture'));
    }

    /**
     * Only an entry of the checkout completes it.
     */
    public function test_only_an_entry_of_the_checkout_completes_it(): void
    {
        $plugin = $this->harness->plugin();
        $request = $this->checkout('fields-entry-0001', 2500, false);
        $other = $this->checkout('fields-entry-other-0001', 2500, false);
        $fields = new PaymentCheckoutRequest('fields-entry-no-way-0001', 'key-fields-entry-no-way-0001', new Money(2500, 'USD'), false, 'Monthly dues');
        $start = $plugin->beginCheckout($request);
        $otherStart = $plugin->beginCheckout($other);
        $fieldsStart = $plugin->beginCheckout($fields);
        $this->assertInstanceOf(PaymentCheckoutStart::class, $start);
        $this->assertInstanceOf(PaymentCheckoutStart::class, $otherStart);
        $this->assertInstanceOf(PaymentCheckoutStart::class, $fieldsStart);
        [$paypal, $card] = $this->ids($start);
        [$otherPaypal, $otherCard] = $this->ids($otherStart);
        [$fieldsPaypal] = $this->ids($fieldsStart);
        foreach ([$paypal, $card, $otherPaypal, $otherCard, $fieldsPaypal] as $id) {
            $this->harness->paypal->approve($id);
        }

        $answers = [
            'another checkout\'s entry' => $plugin->completeCheckout($this->completion($request, $start, ['checkout' => $otherPaypal, 'orderId' => $otherCard])),
            'an order of another checkout' => $plugin->completeCheckout($this->completion($request, $start, ['checkout' => $paypal, 'orderId' => $otherCard])),
            'the card\'s id as the checkout' => $plugin->completeCheckout($this->completion($request, $start, ['checkout' => $card, 'orderId' => $card])),
            'no order named' => $plugin->completeCheckout($this->completion($request, $start, ['checkout' => $paypal])),
            'a setup token named' => $plugin->completeCheckout($this->completion($request, $start, ['checkout' => $paypal, 'setupToken' => $card])),
            'a return naming the card\'s order' => $plugin->completeCheckout($this->completion($request, $start, ['token' => $card, 'state' => self::STATE])),
            'a return of a checkout given no way back' => $plugin->completeCheckout($this->completion($fields, $fieldsStart, ['token' => $fieldsPaypal])),
        ];

        foreach ($answers as $case => $answer) {
            $this->assertInstanceOf(Refusal::class, $answer, $case);
            $this->assertSame(RefusalCode::Malformed, $answer->code, $case);
        }
        $this->assertSame([0, 0, 0], [$this->harness->paypal->timesTaken($request->reference), $this->harness->paypal->timesTaken($other->reference), $this->harness->paypal->timesTaken($fields->reference)]);
        $this->assertSame([], $this->harness->paypal->requestsTo('POST', self::ORDERS.'/'.$card.'/capture'));
    }

    /**
     * A checkout completed before the card was submitted is refused as not done and stays open.
     */
    public function test_a_checkout_completed_before_the_card_was_submitted_is_refused_as_not_done_and_stays_open(): void
    {
        $plugin = $this->harness->plugin();
        $request = $this->checkout('fields-early-0001', 2500, false);
        $start = $plugin->beginCheckout($request);
        $this->assertInstanceOf(PaymentCheckoutStart::class, $start);
        [$paypal, $card] = $this->ids($start);
        $completion = $this->completion($request, $start, ['checkout' => $paypal, 'orderId' => $card]);

        $early = $plugin->completeCheckout($completion);
        $this->harness->paypal->approve($card);
        $later = $plugin->completeCheckout($completion);

        $this->assertInstanceOf(Refusal::class, $early);
        $this->assertSame(RefusalCode::Unavailable, $early->code);
        $this->assertInstanceOf(PaymentCheckoutOutcome::class, $later);
        $this->assertSame(PaymentOutcome::Succeeded, $later->charge?->outcome);
        $this->assertSame(1, $this->harness->paypal->timesTaken($request->reference));
    }

    /**
     * A checkout given no way back draws the button only where it saves nothing.
     */
    public function test_a_checkout_given_no_way_back_draws_the_button_only_where_it_saves_nothing(): void
    {
        $plugin = $this->harness->plugin();
        $charges = $plugin->beginCheckout(new PaymentCheckoutRequest('fields-no-way-0001', 'key-fields-no-way-0001', new Money(2500, 'USD'), false, 'Monthly dues'));
        $saves = $plugin->beginCheckout(new PaymentCheckoutRequest('fields-no-way-0002', 'key-fields-no-way-0002', new Money(2500, 'USD'), true, 'Monthly dues'));
        $savesOnly = $plugin->beginCheckout(new PaymentCheckoutRequest('fields-no-way-0003', 'key-fields-no-way-0003', new Money(0, 'USD'), true, 'Monthly dues'));

        $this->assertInstanceOf(PaymentCheckoutStart::class, $charges);
        $this->assertInstanceOf(PaymentCheckoutStart::class, $saves);
        $this->assertInstanceOf(PaymentCheckoutStart::class, $savesOnly);
        $orders = $this->made(self::ORDERS);
        $this->assertCount(3, $orders);
        $context = $orders[0]->data()['payment_source']['paypal']['experience_context'];
        $this->assertSame(['PAY_NOW', false, false], [$context['user_action'] ?? null, isset($context['return_url']), isset($context['cancel_url'])], 'With no way back, the button\'s order names none.');
        $this->assertIsString($charges->presentation->settings['paypal']);
        foreach (['saves' => $saves, 'only saves' => $savesOnly] as $case => $start) {
            $this->assertNull($start->presentation->settings['paypal'], $case.': PayPal makes nothing that saves for the button without a way back.');
            $this->assertSame($start->companyReference, $start->presentation->settings['card'], $case.': the checkout\'s id is the card fields\'.');
        }
        $this->assertCount(1, $this->made(self::SETUPS));
    }

    /**
     * A save only checkout on the card fields keeps the card with its brand its last four and its expiry.
     */
    public function test_a_save_only_checkout_on_the_card_fields_keeps_the_card_with_its_brand_its_last_four_and_its_expiry(): void
    {
        $plugin = $this->harness->plugin();
        $request = $this->checkout('fields-save-only-0001', 0, true);
        $start = $plugin->beginCheckout($request);
        $this->assertInstanceOf(PaymentCheckoutStart::class, $start);
        [$paypal, $card] = $this->ids($start);
        $this->harness->paypal->approve($card);

        $saved = $plugin->completeCheckout($this->completion($request, $start, ['checkout' => $paypal, 'setupToken' => $card]));

        $this->assertInstanceOf(PaymentCheckoutOutcome::class, $saved);
        $this->assertNull($saved->charge);
        $this->assertSame([PaymentMethodType::Card, 'Visa', '4242', 7, 2030], [$saved->savedMethod?->type, $saved->savedMethod?->brand, $saved->savedMethod?->lastFour, $saved->savedMethod?->expiryMonth, $saved->savedMethod?->expiryYear]);
        $this->assertCount(1, $this->harness->paypal->requestsTo('GET', self::SETUPS.'/'.$paypal), 'The twin is read first.');
        $this->assertSame(1, $this->harness->paypal->methodsHeld());
    }

    /**
     * A save only checkout whose twin was saved already answers that method and saves no other.
     */
    public function test_a_save_only_checkout_whose_twin_was_saved_already_answers_that_method_and_saves_no_other(): void
    {
        $plugin = $this->harness->plugin();
        $request = $this->checkout('fields-save-twin-0001', 0, true);
        $start = $plugin->beginCheckout($request);
        $this->assertInstanceOf(PaymentCheckoutStart::class, $start);
        [$paypal, $card] = $this->ids($start);
        $this->harness->paypal->approve($card);
        $this->harness->paypal->approve($paypal);
        $saved = $plugin->completeCheckout($this->completion($request, $start, ['checkout' => $paypal, 'setupToken' => $card]));
        $this->assertInstanceOf(PaymentCheckoutOutcome::class, $saved);

        $twin = $plugin->completeCheckout(new PaymentCheckoutCompletion($request->reference, 'twin-'.$request->reference, $request->amount, true, $request->description, ['checkout' => $paypal, 'setupToken' => $paypal], $start->companyReference));

        $this->assertInstanceOf(PaymentCheckoutOutcome::class, $twin);
        $this->assertSame([$saved->savedMethod?->token, PaymentMethodType::Card], [$twin->savedMethod?->token, $twin->savedMethod?->type], 'The card saved first is answered.');
        $this->assertSame(1, $this->harness->paypal->methodsHeld(), 'One method is saved for one checkout.');
    }

    /**
     * A checkout begun again goes on with both and is begun anew once one ran out.
     */
    public function test_a_checkout_begun_again_goes_on_with_both_and_is_begun_anew_once_one_ran_out(): void
    {
        $plugin = $this->harness->plugin();
        $request = $this->checkout('fields-again-0001', 2500, false);
        $first = $plugin->beginCheckout($request);
        $again = $plugin->beginCheckout($request);
        $this->assertInstanceOf(PaymentCheckoutStart::class, $first);
        $this->assertInstanceOf(PaymentCheckoutStart::class, $again);
        [$paypal, $card] = $this->ids($first);
        $this->harness->paypal->letRunOut($card);

        $anew = $plugin->beginCheckout($request);

        $this->assertSame($first->presentation->settings, $again->presentation->settings, 'A payer who comes back goes on with the same two.');
        $this->assertInstanceOf(PaymentCheckoutStart::class, $anew);
        $this->assertNotSame($paypal, $anew->companyReference);
        $this->assertNotSame($card, $anew->presentation->settings['card']);
        $made = $this->made(self::ORDERS);
        $this->assertCount(4, $made);
        $this->assertSame([[$request->idempotencyKey.':again:'.$paypal], [$request->idempotencyKey.':again:'.$paypal.':card']], [$made[2]->header('PayPal-Request-Id'), $made[3]->header('PayPal-Request-Id')]);
    }

    /**
     * A checkout kept with one id before it had two still completes.
     */
    public function test_a_checkout_kept_with_one_id_before_it_had_two_still_completes(): void
    {
        $plugin = $this->harness->plugin();
        $request = $this->checkout('fields-kept-before-0001', 2500, false);
        $start = $plugin->beginCheckout($request);
        $this->assertInstanceOf(PaymentCheckoutStart::class, $start);
        [$paypal] = $this->ids($start);
        $kept = (array) $this->harness->store->get('checkout:'.$request->reference);
        $one = (array) $kept['begun'][0];
        unset($one['paypal'], $one['card']);
        $this->harness->store->put('checkout:'.$request->reference, ['begun' => [[...$one, 'address' => 'https://www.sandbox.paypal.com/checkoutnow?token='.$paypal]]]);
        $this->harness->paypal->approve($paypal);

        $done = $this->harness->plugin()->completeCheckout(new PaymentCheckoutCompletion($request->reference, 'capture-'.$request->reference, $request->amount, false, $request->description, ['token' => $paypal, 'state' => self::STATE], $start->companyReference));

        $this->assertInstanceOf(PaymentCheckoutOutcome::class, $done);
        $this->assertSame(PaymentOutcome::Succeeded, $done->charge?->outcome);
    }

    /**
     * A checkout given a way back.
     *
     * @param  string  $reference  Its reference.
     * @param  int  $amount  What it charges, in cents.
     * @param  bool  $saveMethod  Whether it saves the method.
     */
    private function checkout(string $reference, int $amount, bool $saveMethod): PaymentCheckoutRequest
    {
        return new PaymentCheckoutRequest($reference, 'key-'.$reference, new Money($amount, 'USD'), $saveMethod, 'Monthly dues', self::RETURN, self::CANCEL, self::STATE);
    }

    /**
     * PayPal's ids for the button and the card fields, as the page is given them.
     *
     * @param  PaymentCheckoutStart  $start  How the checkout began.
     * @return array{0: string, 1: string}
     */
    private function ids(PaymentCheckoutStart $start): array
    {
        return [(string) $start->presentation->settings['paypal'], (string) $start->presentation->settings['card']];
    }

    /**
     * Its completion, naming the checkout as its beginning answered it, with what was handed back.
     *
     * @param  PaymentCheckoutRequest  $request  The checkout.
     * @param  PaymentCheckoutStart  $start  How it began.
     * @param  array<string, string>  $entry  The script's entry, or the payer's query.
     */
    private function completion(PaymentCheckoutRequest $request, PaymentCheckoutStart $start, array $entry): PaymentCheckoutCompletion
    {
        return new PaymentCheckoutCompletion($request->reference, 'complete-'.$request->reference, $request->amount, $request->saveMethod, $request->description, $entry, $start->companyReference);
    }

    /**
     * The things made at an address, in order: the POSTs to it alone, not to an address under it.
     *
     * @param  string  $address  The address.
     * @return list<Request>
     */
    private function made(string $address): array
    {
        return array_values(array_filter($this->harness->paypal->requestsTo('POST', $address), static fn (Request $made): bool => $made->url() === $address));
    }
}
