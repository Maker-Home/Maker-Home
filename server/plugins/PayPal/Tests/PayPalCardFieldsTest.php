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
use Plugins\PayPal\CardFields;
use Plugins\PayPal\PayPalSettings;

/**
 * PayPal's own card fields on the checkout page (docs/design.md PAY-1, PAY-2, SEC-18, D277): a checkout
 * given no way back shows them, for an order or a setup token made at PayPal with a card as its payment
 * source and no card in it, under the REST app's client id and no secret; the card typed there is
 * captured once, and kept in the vault with its hints where it is to be saved; and only the entry the
 * fields gave for that checkout completes it.
 */
final class PayPalCardFieldsTest extends TestCase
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
     * A checkout given no way back shows PayPal's card fields for an order with a card as its source and takes nothing.
     */
    public function test_a_checkout_given_no_way_back_shows_paypal_s_card_fields_for_an_order_with_a_card_as_its_source_and_takes_nothing(): void
    {
        $request = $this->checkout('fields-begin-0001', 2500, false);

        $start = $this->harness->plugin()->beginCheckout($request);

        $this->assertInstanceOf(PaymentCheckoutStart::class, $start);
        $presentation = $start->presentation;
        $this->assertSame(PaymentPresentationType::Fields, $presentation->type);
        $this->assertSame(['https://www.paypal.com/sdk/js?components=card-fields&client-id='.RecordedPayPal::CLIENT_ID.'&currency=USD&intent=capture'], $presentation->scripts);
        $this->assertSame(['type' => 'order', 'checkout' => $start->companyReference], $presentation->settings);
        $this->assertSame([CardFields::HOSTS, CardFields::HOSTS, CardFields::HOSTS, []], [$presentation->hosts->scriptHosts, $presentation->hosts->frameHosts, $presentation->hosts->connectHosts, $presentation->hosts->fontHosts]);
        $this->assertStringNotContainsString(RecordedPayPal::CLIENT_SECRET, (string) json_encode([$presentation->scripts, $presentation->settings]), 'The page is given no secret.');
        $created = $this->created();
        $this->assertSame(['card' => ['attributes' => ['verification' => ['method' => 'SCA_WHEN_REQUIRED']]]], $created->data()['payment_source'], 'The order carries the card as its source and no card at all, and is not kept in the vault.');
        $this->assertSame(0, $this->harness->paypal->timesTaken($request->reference));
    }

    /**
     * A card typed into the fields is captured once and kept with its hints where it is saved.
     */
    public function test_a_card_typed_into_the_fields_is_captured_once_and_kept_with_its_hints_where_it_is_saved(): void
    {
        $plugin = $this->harness->plugin();
        $request = $this->checkout('fields-charge-save-0001', 2500, true);
        $start = $plugin->beginCheckout($request);
        $this->assertInstanceOf(PaymentCheckoutStart::class, $start);
        $id = (string) $start->companyReference;
        $this->harness->paypal->approve($id);
        $completion = $this->completion($request, $start, ['checkout' => $id, 'orderId' => $id]);

        $first = $plugin->completeCheckout($completion);
        $again = $this->harness->plugin()->completeCheckout($completion);

        $this->assertSame(['store_in_vault' => 'ON_SUCCESS'], $this->created()->data()['payment_source']['card']['attributes']['vault']);
        foreach ([$first, $again] as $outcome) {
            $this->assertInstanceOf(PaymentCheckoutOutcome::class, $outcome);
            $this->assertSame([PaymentOutcome::Succeeded, 2500], [$outcome->charge?->outcome, $outcome->charge?->amount->amount]);
            $this->assertSame([PaymentMethodType::Card, 'VISA', '4242'], [$outcome->savedMethod?->type, $outcome->savedMethod?->brand, $outcome->savedMethod?->lastFour]);
        }
        $this->assertInstanceOf(PaymentCheckoutOutcome::class, $first);
        $this->assertInstanceOf(PaymentCheckoutOutcome::class, $again);
        $this->assertSame($first->savedMethod?->token, $again->savedMethod?->token);
        $this->assertSame('card', $this->harness->paypal->methodTypeOf((string) $first->savedMethod?->token));
        $this->assertSame(1, $this->harness->paypal->timesTaken($request->reference));
        $this->assertCount(1, $this->harness->paypal->requestsTo('POST', self::ORDERS.'/'.$id.'/capture'));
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
        $id = (string) $start->companyReference;
        $this->harness->paypal->approve($id);

        $saved = $plugin->completeCheckout($this->completion($request, $start, ['checkout' => $id, 'setupToken' => $id]));

        $this->assertSame(['https://www.paypal.com/sdk/js?components=card-fields&client-id='.RecordedPayPal::CLIENT_ID], $start->presentation->scripts);
        $this->assertSame(['type' => 'setup', 'checkout' => $id], $start->presentation->settings);
        $setup = $this->harness->paypal->requestsTo('POST', PayPalSettings::API['sandbox'].'/v3/vault/setup-tokens')[0];
        $this->assertSame(['card' => ['verification_method' => 'SCA_WHEN_REQUIRED']], $setup->data()['payment_source']);
        $this->assertInstanceOf(PaymentCheckoutOutcome::class, $saved);
        $this->assertNull($saved->charge);
        $this->assertSame([PaymentMethodType::Card, 'VISA', '4242', 7, 2030], [$saved->savedMethod?->type, $saved->savedMethod?->brand, $saved->savedMethod?->lastFour, $saved->savedMethod?->expiryMonth, $saved->savedMethod?->expiryYear]);
    }

    /**
     * Only the entry the fields gave for the checkout completes it.
     */
    public function test_only_the_entry_the_fields_gave_for_the_checkout_completes_it(): void
    {
        $plugin = $this->harness->plugin();
        $request = $this->checkout('fields-entry-0001', 2500, false);
        $other = $this->checkout('fields-entry-other-0001', 2500, false);
        $start = $plugin->beginCheckout($request);
        $otherStart = $plugin->beginCheckout($other);
        $this->assertInstanceOf(PaymentCheckoutStart::class, $start);
        $this->assertInstanceOf(PaymentCheckoutStart::class, $otherStart);
        $id = (string) $start->companyReference;
        $otherId = (string) $otherStart->companyReference;
        $this->harness->paypal->approve($id);
        $this->harness->paypal->approve($otherId);

        $answers = [
            'another checkout\'s entry' => $plugin->completeCheckout($this->completion($request, $start, ['checkout' => $otherId, 'orderId' => $otherId])),
            'an order other than the checkout' => $plugin->completeCheckout($this->completion($request, $start, ['checkout' => $id, 'orderId' => $otherId])),
            'no order named' => $plugin->completeCheckout($this->completion($request, $start, ['checkout' => $id])),
            'a return of PayPal\'s pages' => $plugin->completeCheckout($this->completion($request, $start, ['token' => $id])),
        ];

        foreach ($answers as $case => $answer) {
            $this->assertInstanceOf(Refusal::class, $answer, $case);
            $this->assertSame(RefusalCode::Malformed, $answer->code, $case);
        }
        $this->assertSame(0, $this->harness->paypal->timesTaken($request->reference));
        $this->assertSame([], $this->harness->paypal->requestsTo('POST', self::ORDERS.'/'.$id.'/capture'));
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
        $id = (string) $start->companyReference;
        $completion = $this->completion($request, $start, ['checkout' => $id, 'orderId' => $id]);

        $early = $plugin->completeCheckout($completion);
        $this->harness->paypal->approve($id);
        $later = $plugin->completeCheckout($completion);

        $this->assertInstanceOf(Refusal::class, $early);
        $this->assertSame(RefusalCode::Unavailable, $early->code);
        $this->assertInstanceOf(PaymentCheckoutOutcome::class, $later);
        $this->assertSame(PaymentOutcome::Succeeded, $later->charge?->outcome);
        $this->assertSame(1, $this->harness->paypal->timesTaken($request->reference));
    }

    /**
     * A checkout begun again on the fields goes on with its order and one sent away is given a new one.
     */
    public function test_a_checkout_begun_again_on_the_fields_goes_on_with_its_order_and_one_sent_away_is_given_a_new_one(): void
    {
        $plugin = $this->harness->plugin();
        $request = $this->checkout('fields-again-0001', 2500, false);
        $first = $plugin->beginCheckout($request);
        $again = $plugin->beginCheckout($request);
        $away = $plugin->beginCheckout(new PaymentCheckoutRequest($request->reference, $request->idempotencyKey, $request->amount, false, $request->description, 'https://frontend.example.org/checkout/return', 'https://frontend.example.org/checkout/cancel', 'Zq3x9KfT2mWbN8vRpL4s'));

        $this->assertInstanceOf(PaymentCheckoutStart::class, $first);
        $this->assertInstanceOf(PaymentCheckoutStart::class, $again);
        $this->assertInstanceOf(PaymentCheckoutStart::class, $away);
        $this->assertSame($first->companyReference, $again->companyReference);
        $this->assertSame($first->presentation->settings, $again->presentation->settings);
        $this->assertNotSame($first->companyReference, $away->companyReference, 'An order for the fields carries no way back for PayPal\'s pages.');
        $this->assertSame(PaymentPresentationType::Redirect, $away->presentation->type);
        $this->assertCount(2, array_values(array_filter($this->harness->paypal->requestsTo('POST', self::ORDERS), static fn (Request $made): bool => $made->url() === self::ORDERS)));
    }

    /**
     * A checkout on the card fields: given no way back.
     *
     * @param  string  $reference  Its reference.
     * @param  int  $amount  What it charges, in cents.
     * @param  bool  $saveMethod  Whether it saves the card.
     */
    private function checkout(string $reference, int $amount, bool $saveMethod): PaymentCheckoutRequest
    {
        return new PaymentCheckoutRequest($reference, 'key-'.$reference, new Money($amount, 'USD'), $saveMethod, 'Monthly dues');
    }

    /**
     * Its completion, naming the checkout as its beginning answered it, with what the fields gave.
     *
     * @param  PaymentCheckoutRequest  $request  The checkout.
     * @param  PaymentCheckoutStart  $start  How it began.
     * @param  array<string, string>  $entry  What the plugin's script handed back.
     */
    private function completion(PaymentCheckoutRequest $request, PaymentCheckoutStart $start, array $entry): PaymentCheckoutCompletion
    {
        return new PaymentCheckoutCompletion($request->reference, 'complete-'.$request->reference, $request->amount, $request->saveMethod, $request->description, $entry, $start->companyReference);
    }

    /**
     * The first order made.
     */
    private function created(): Request
    {
        return array_values(array_filter($this->harness->paypal->requestsTo('POST', self::ORDERS), static fn (Request $made): bool => $made->url() === self::ORDERS))[0];
    }
}
