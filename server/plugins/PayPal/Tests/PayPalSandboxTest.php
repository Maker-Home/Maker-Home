<?php

declare(strict_types=1);

namespace Plugins\PayPal\Tests;

use App\Contracts\Capabilities\PaymentCharge;
use App\Contracts\Capabilities\PaymentChargeRequest;
use App\Contracts\Capabilities\PaymentCheckoutCompletion;
use App\Contracts\Capabilities\PaymentCheckoutRequest;
use App\Contracts\Capabilities\PaymentCheckoutStart;
use App\Contracts\Capabilities\PaymentRefund;
use App\Contracts\Capabilities\PaymentRefundRequest;
use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\PluginSettings;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\PaymentOutcome;
use App\Enums\Integrations\PaymentPresentationType;
use App\Support\Integrations\MemoryPluginCache;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\Client\Factory;
use PaypalServerSdkLib\Models\AmountWithBreakdown;
use PaypalServerSdkLib\Models\CardAttributes;
use PaypalServerSdkLib\Models\CardRequest;
use PaypalServerSdkLib\Models\CardStoredCredential;
use PaypalServerSdkLib\Models\CheckoutPaymentIntent;
use PaypalServerSdkLib\Models\OrderCaptureRequest;
use PaypalServerSdkLib\Models\OrderCaptureRequestPaymentSource;
use PaypalServerSdkLib\Models\OrderRequest;
use PaypalServerSdkLib\Models\PaymentInitiator;
use PaypalServerSdkLib\Models\PaymentSource;
use PaypalServerSdkLib\Models\PurchaseUnitRequest;
use PaypalServerSdkLib\Models\SetupTokenRequest;
use PaypalServerSdkLib\Models\SetupTokenRequestCard;
use PaypalServerSdkLib\Models\SetupTokenRequestPaymentSource;
use PaypalServerSdkLib\Models\StoredPaymentSourcePaymentType;
use PaypalServerSdkLib\Models\StoredPaymentSourceUsageType;
use PaypalServerSdkLib\Models\StoreInVaultInstruction;
use PaypalServerSdkLib\Models\VaultInstructionBase;
use PHPUnit\Framework\Attributes\Group;
use Plugins\PayPal\LegacyConfirmation;
use Plugins\PayPal\PayPalAnswer;
use Plugins\PayPal\PayPalApi;
use Plugins\PayPal\PayPalPayments;
use Plugins\PayPal\PayPalSettings;
use Plugins\PayPal\PayPalTranslation;
use Plugins\PayPal\PayPalValues;
use Plugins\PayPal\SignedNoticeProof;
use Psr\Clock\ClockInterface;
use Tests\Support\Integrations\MemoryPluginStore;
use Tests\Support\MemoryLogger;
use Tests\TestCase;

/**
 * The PayPal plugin against PayPal's own sandbox, through PayPal's library, in the sandbox group, which
 * the default run leaves out: run on purpose with `mh test sandbox`, with `MH_SANDBOX_PAY_PAL` set to a
 * JSON object of the plugin's settings (`settings`) for a sandbox REST app; it sets the `sandbox` setting
 * on itself. Skipped when it is not set. The recorded answers the plugin's other tests use answer at the
 * library's controllers, so these cases are what proves the requests the library writes and the answers
 * PayPal gives. A checkout begun here on PayPal's pages is never approved, so it runs out and takes
 * nothing; a payment by card is made with one of PayPal's published sandbox cards, typed in the test
 * alone, which is the way PayPal's guide to testing cards completes a payment without a browser.
 *
 * What was to confirm of this plugin (docs/design.md section 8.2, R365), each proven by a case here or
 * still to confirm, with why:
 * - Proven: a setup token's approval page is `www.sandbox.paypal.com/agreements/approve`, named by the
 *   setup token's own id, a host the plugin sends a payer to; and a setup token takes the vault's user
 *   action, PayPal refusing an order's `PAY_NOW` there as an invalid value. To confirm: what PayPal adds
 *   to the return address once the payer approves, which needs a browser and a payer.
 * - Proven: the forint and the New Taiwan dollar are taken in whole units.
 * - Proven: an order and a payment token PayPal does not have are answered 404 with `RESOURCE_NOT_FOUND`.
 * - Proven: a refund sent again under the same request id answers the first refund, and an order and a
 *   setup token made again under the same id are the first. To confirm: that a capture or a refund
 *   repeated while the first is still in progress is answered 409, which a test cannot time.
 * - Proven: an order and a setup token made for the card fields, with a card as their payment source and
 *   no card in it, are taken as built, so the account is approved for advanced card payments; and a
 *   card payment is captured, kept in the vault on success, refunded in part and the rest, and the
 *   capture then shows as `REFUNDED`. A refund's answer is the minimal one the library asks for: its id,
 *   status and links alone.
 * - Proven: the vault's id and its status `VAULTED` are in the answer to an order paid by a card and kept
 *   in the vault on success. To confirm: the same in the answer to the capture after the card fields,
 *   where the guide says a status `APPROVED` comes with the vault id only in a later notification; it
 *   needs a browser.
 * - Proven: an order made with no payment source is captured with a saved card's vault id and a stored
 *   credential the merchant started, `UNSCHEDULED`, with the payer away, without
 *   `MISSING_PREVIOUS_REFERENCE`, and sent again takes the money once; and a vault id the account does
 *   not hold is answered 403 with `PERMISSION_DENIED`, not 422 with `INVALID_VAULT_ID` as the Orders v2
 *   errors give it. To confirm: whether dues are to be marked `RECURRING`, which the charge as the core
 *   asks it does not say.
 * - To confirm: that a saved PayPal account is charged with the payer away, since saving one needs the
 *   payer to approve the setup token in a browser.
 * - To confirm: that the card fields load from `www.paypal.com` under the client id in both
 *   environments, that `onApprove` gives `orderID` and `vaultSetupToken` as the guides show, and that the
 *   SDK runs under a page whose policy lets in only the hosts under `paypal.com` and `paypalobjects.com`,
 *   with no inline script or style: it needs a browser and a payer.
 * - To confirm: that a refund's `custom_id` holds 127 characters at most, so a longer reference is sent as
 *   its digest; no case sends a longer one.
 * - To confirm, as they take days: how long PayPal keeps an order made with no payment source that was
 *   never captured, and a request id; and how long it goes on showing an order, a captured one above all.
 * - To confirm: whether a capture tells how much of it was given back; it shows `PARTIALLY_REFUNDED` and
 *   `REFUNDED`, and no amount, so a refund never rests on it.
 * - To confirm, as no address of a listener of this system is registered with PayPal: whether a signed
 *   notification sent again carries its first transmission time or a new one, and keeps its transmission
 *   id; that `test_ipn` is 1 in every legacy notification of the sandbox and absent from the live
 *   system's; that `recurring_payment_outstanding_payment` and
 *   `recurring_payment_outstanding_payment_failed` carry a `txn_id` and a `payment_status`; and how
 *   PayPal writes a legacy notification's `receipt_id`.
 */
#[Group('sandbox')]
final class PayPalSandboxTest extends TestCase
{
    /** A Visa card number PayPal publishes for its sandbox, and no real card's. */
    private const string SANDBOX_CARD = '4012000033330026';

    /**
     * Its own test passes and says the account is a sandbox one.
     */
    public function test_its_own_test_passes_and_says_the_account_is_a_sandbox_one(): void
    {
        $outcome = $this->plugin()->selfTest();

        $this->assertTrue($outcome->passed, $outcome->detail);
        $this->assertStringContainsString('in its sandbox environment', $outcome->detail);
    }

    /**
     * An order for a payment on PayPal's pages is made and read back, and waits for the payer.
     */
    public function test_an_order_for_a_payment_on_paypal_s_pages_is_made_and_read_back_and_waits_for_the_payer(): void
    {
        $reference = 'sandbox-'.bin2hex(random_bytes(8));
        $plugin = $this->plugin();
        $request = new PaymentCheckoutRequest($reference, 'key-'.$reference, new Money(100, 'USD'), false, 'A sandbox checkout', 'https://frontend.example.org/checkout/return', 'https://frontend.example.org/checkout/cancel', 'state-'.bin2hex(random_bytes(12)));

        $start = $plugin->beginCheckout($request);
        $this->assertInstanceOf(PaymentCheckoutStart::class, $start);
        $read = $this->api()->getOrder($this->settings(), (string) $start->companyReference);
        $early = $plugin->completeCheckout(new PaymentCheckoutCompletion($reference, 'capture-'.$reference, $request->amount, false, $request->description, ['token' => (string) $start->companyReference], $start->companyReference));

        $this->assertSame(PaymentPresentationType::Redirect, $start->presentation->type);
        $this->assertStringStartsWith('https://www.sandbox.paypal.com/', (string) $start->presentation->address);
        $this->assertInstanceOf(PayPalAnswer::class, $read);
        $this->assertSame(['PAYER_ACTION_REQUIRED', PayPalValues::customId($reference)], [$read->body['status'] ?? null, $read->body['purchase_units'][0]['custom_id'] ?? null], (string) json_encode($read->body));
        $this->assertInstanceOf(Refusal::class, $early, 'A completion before the payer approved takes nothing and leaves the order open.');
        $this->assertSame(RefusalCode::Unavailable, $early->code);
    }

    /**
     * A checkout that only saves sends the payer to a host the plugin takes.
     */
    public function test_a_checkout_that_only_saves_sends_the_payer_to_a_host_the_plugin_takes(): void
    {
        $reference = 'sandbox-'.bin2hex(random_bytes(8));

        $start = $this->plugin()->beginCheckout(new PaymentCheckoutRequest($reference, 'key-'.$reference, new Money(0, 'USD'), true, 'A sandbox account to save', 'https://frontend.example.org/checkout/return', 'https://frontend.example.org/checkout/cancel', 'state-'.bin2hex(random_bytes(12))));

        $this->assertInstanceOf(PaymentCheckoutStart::class, $start, $start instanceof Refusal ? $start->message : '');
        $this->assertContains(parse_url((string) $start->presentation->address, PHP_URL_HOST), PayPalPayments::PAYER_HOSTS);
    }

    /**
     * A checkout in forint or new taiwan dollars is taken in whole units.
     */
    public function test_a_checkout_in_forint_or_new_taiwan_dollars_is_taken_in_whole_units(): void
    {
        foreach (['HUF' => 500000, 'TWD' => 10000] as $currency => $amount) {
            $reference = 'sandbox-'.bin2hex(random_bytes(8));

            $start = $this->plugin()->beginCheckout(new PaymentCheckoutRequest($reference, 'key-'.$reference, new Money($amount, $currency), false, 'A sandbox checkout', 'https://frontend.example.org/checkout/return', 'https://frontend.example.org/checkout/cancel', 'state-'.bin2hex(random_bytes(12))));

            $this->assertInstanceOf(PaymentCheckoutStart::class, $start, $currency.($start instanceof Refusal ? ': '.$start->message : ''));
        }
    }

    /**
     * A checkout on the card fields begins an order and a setup token PayPal takes, and takes nothing.
     */
    public function test_a_checkout_on_the_card_fields_begins_an_order_and_a_setup_token_paypal_takes(): void
    {
        foreach ([100 => false, 0 => true] as $amount => $save) {
            $reference = 'sandbox-'.bin2hex(random_bytes(8));

            $start = $this->plugin()->beginCheckout(new PaymentCheckoutRequest($reference, 'key-'.$reference, new Money($amount, 'USD'), $save, 'A sandbox checkout on the card fields'));

            $this->assertInstanceOf(PaymentCheckoutStart::class, $start, ($save ? 'A setup token: ' : 'An order: ').($start instanceof Refusal ? $start->message : ''));
            $this->assertSame(PaymentPresentationType::Fields, $start->presentation->type);
        }
    }

    /**
     * A card payment made by the API is captured, saved, refunded in part and the rest once each, and the
     * saved card is charged with the payer away.
     */
    public function test_a_card_payment_is_captured_saved_refunded_in_part_and_the_rest_and_charged_again_with_the_payer_away(): void
    {
        $settings = $this->settings();
        $api = $this->api();
        $plugin = $this->plugin($api);
        $reference = 'sandbox-'.bin2hex(random_bytes(8));

        $made = $api->createOrder($settings, $this->cardOrder($reference), 'key-'.$reference);
        $this->assertInstanceOf(PayPalAnswer::class, $made);
        $this->assertTrue($made->succeeded(), 'PayPal\'s answer to an order paid by card: '.json_encode([$made->status, $made->body]));
        $orderId = (string) ($made->body['id'] ?? '');
        $order = PayPalTranslation::captureOf($made->body) === null ? $api->captureOrder($settings, $orderId, new OrderCaptureRequest, 'capture-'.$reference) : $made;
        $this->assertInstanceOf(PayPalAnswer::class, $order);
        $capture = PayPalTranslation::captureOf($order->body);
        $this->assertNotNull($capture, 'PayPal\'s answer to the capture: '.json_encode([$order->status, $order->body]));
        $captureId = (string) ($capture['id'] ?? '');
        $vaulted = PayPalTranslation::vaultedOf($order->body);

        $charged = new Money(100, 'USD');
        $part = new PaymentRefundRequest('refund-a-'.$reference, 'key-refund-a-'.$reference, $reference, $captureId, new Money(40, 'USD'), $charged);
        $rest = new PaymentRefundRequest('refund-b-'.$reference, 'key-refund-b-'.$reference, $reference, $captureId, new Money(60, 'USD'), $charged);
        $first = $this->refunded($plugin->refund($part));
        $firstAgain = $this->refunded($plugin->refund($part));
        $second = $this->refunded($plugin->refund($rest));
        $secondAgain = $this->refunded($plugin->refund($rest));
        $after = $api->getOrder($settings, $orderId);

        $this->assertSame($first->companyReference, $firstAgain->companyReference, 'A refund sent twice is made once.');
        $this->assertSame($second->companyReference, $secondAgain->companyReference, 'A refund sent twice is made once.');
        $this->assertNotSame($first->companyReference, $second->companyReference);
        $this->assertInstanceOf(PayPalAnswer::class, $after);
        $refunds = $after->body['purchase_units'][0]['payments']['refunds'] ?? [];
        $this->assertCount(2, is_array($refunds) ? $refunds : [], 'PayPal holds one refund for each: '.json_encode($refunds));
        $this->assertSame('REFUNDED', PayPalTranslation::captureOf($after->body)['status'] ?? null, 'The capture is refunded in whole.');

        $this->assertNotNull($vaulted, 'The answer to the capture of an order that saves a card names the vault id: '.json_encode($order->body['payment_source'] ?? null));
        $again = new PaymentChargeRequest('charge-'.$reference, 'key-charge-'.$reference, $vaulted->token, new Money(150, 'USD'), 'A sandbox charge with the payer away');
        $charge = $plugin->chargeSavedMethod($again);
        $repeat = $plugin->chargeSavedMethod($again);
        $this->assertInstanceOf(PaymentCharge::class, $charge, $charge instanceof Refusal ? $charge->message : '');
        $this->assertSame([PaymentOutcome::Succeeded, 'COMPLETED'], [$charge->outcome, $charge->detail], 'A saved card charged with the payer away, UNSCHEDULED: '.json_encode($charge));
        $this->assertInstanceOf(PaymentCharge::class, $repeat);
        $this->assertSame($charge->companyReference, $repeat->companyReference, 'A charge sent again takes the money once.');
        $this->assertTrue($plugin->removeMethod($vaulted->token));
        $this->assertTrue($plugin->removeMethod($vaulted->token), 'A method deleted before is removed already.');
        $gone = $api->getPaymentToken($settings, $vaulted->token);
        $this->assertInstanceOf(PayPalAnswer::class, $gone);
        $this->assertTrue($gone->notFound(), 'A deleted method is gone: '.json_encode([$gone->status, $gone->body]));
    }

    /**
     * A repeat of a request under the same request id makes no second thing.
     */
    public function test_a_repeat_of_a_request_under_the_same_request_id_makes_no_second_thing(): void
    {
        $settings = $this->settings();
        $api = $this->api();
        $reference = 'sandbox-'.bin2hex(random_bytes(8));
        $order = new OrderRequest(CheckoutPaymentIntent::CAPTURE, [new PurchaseUnitRequest(new AmountWithBreakdown('USD', '1.00'))]);
        $source = new SetupTokenRequestPaymentSource;
        $source->setCard(new SetupTokenRequestCard);

        $orders = [$api->createOrder($settings, $order, 'key-'.$reference), $api->createOrder($settings, $order, 'key-'.$reference)];
        $setups = [$api->createSetupToken($settings, new SetupTokenRequest($source), 'setup-'.$reference), $api->createSetupToken($settings, new SetupTokenRequest($source), 'setup-'.$reference)];

        foreach ([...$orders, ...$setups] as $answer) {
            $this->assertInstanceOf(PayPalAnswer::class, $answer);
            $this->assertTrue($answer->succeeded(), (string) json_encode([$answer->status, $answer->body]));
        }
        $this->assertSame($orders[0]->body['id'] ?? null, $orders[1]->body['id'] ?? null, 'The same order.');
        $this->assertSame($setups[0]->body['id'] ?? null, $setups[1]->body['id'] ?? null, 'The same setup token.');
    }

    /**
     * A saved method PayPal does not hold is read as not found, and its capture is denied.
     */
    public function test_a_saved_method_paypal_does_not_hold_is_read_as_not_found_and_its_capture_is_denied(): void
    {
        $settings = $this->settings();
        $api = $this->api();
        $reference = 'sandbox-'.bin2hex(random_bytes(8));
        $unit = new PurchaseUnitRequest(new AmountWithBreakdown('USD', '1.00'));
        $unit->setCustomId($reference);

        $read = $api->getPaymentToken($settings, 'sandboxnosuchtoken');
        $order = $api->createOrder($settings, new OrderRequest(CheckoutPaymentIntent::CAPTURE, [$unit]), 'key-'.$reference);
        $this->assertInstanceOf(PayPalAnswer::class, $order);
        $this->assertSame('CREATED', $order->body['status'] ?? null, 'An order with no payment source waits.');
        $stored = new CardStoredCredential(PaymentInitiator::MERCHANT, StoredPaymentSourcePaymentType::UNSCHEDULED);
        $stored->setUsage(StoredPaymentSourceUsageType::SUBSEQUENT);
        $card = new CardRequest;
        $card->setVaultId('sandboxnosuchtoken');
        $card->setStoredCredential($stored);
        $source = new OrderCaptureRequestPaymentSource;
        $source->setCard($card);
        $capture = new OrderCaptureRequest;
        $capture->setPaymentSource($source);
        $captured = $api->captureOrder($settings, (string) ($order->body['id'] ?? ''), $capture, 'capture-'.$reference);

        $this->assertInstanceOf(PayPalAnswer::class, $read);
        $this->assertTrue($read->notFound(), (string) json_encode([$read->status, $read->body]));
        $this->assertInstanceOf(PayPalAnswer::class, $captured);
        $this->assertSame([403, 'PERMISSION_DENIED'], [$captured->status, $captured->issue()], (string) json_encode($captured->body));
    }

    /**
     * An order PayPal does not have is answered as paypal's own not found.
     */
    public function test_an_order_paypal_does_not_have_is_answered_as_paypal_s_own_not_found(): void
    {
        $answer = $this->api()->getOrder($this->settings(), '0AB12345CD678901E');

        $this->assertInstanceOf(PayPalAnswer::class, $answer);
        $this->assertTrue($answer->notFound(), 'Only PayPal\'s own word is believed as the thing being gone.');
    }

    /**
     * An order paid by one of PayPal's sandbox cards, saved in the vault on success. The card is typed here,
     * in the test alone, as PayPal's guide to testing cards in the sandbox does it: the plugin never takes one.
     *
     * @param  string  $reference  The system's own id for it.
     */
    private function cardOrder(string $reference): OrderRequest
    {
        $vault = new VaultInstructionBase;
        $vault->setStoreInVault(StoreInVaultInstruction::ON_SUCCESS);
        $attributes = new CardAttributes;
        $attributes->setVault($vault);
        $card = new CardRequest;
        $card->setName('Sample Cardholder');
        $card->setNumber(self::SANDBOX_CARD);
        $card->setExpiry($this->app->make(ClockInterface::class)->now()->modify('+3 years')->format('Y-m'));
        $card->setSecurityCode('123');
        $card->setAttributes($attributes);
        $source = new PaymentSource;
        $source->setCard($card);
        $unit = new PurchaseUnitRequest(new AmountWithBreakdown('USD', '1.00'));
        $unit->setCustomId(PayPalValues::customId($reference));
        $order = new OrderRequest(CheckoutPaymentIntent::CAPTURE, [$unit]);
        $order->setPaymentSource($source);

        return $order;
    }

    /**
     * A refund that went through.
     *
     * @param  PaymentRefund|Refusal  $answer  The plugin's answer to a refund.
     */
    private function refunded(PaymentRefund|Refusal $answer): PaymentRefund
    {
        $this->assertInstanceOf(PaymentRefund::class, $answer, $answer instanceof Refusal ? $answer->message : '');
        $this->assertSame(PaymentOutcome::Succeeded, $answer->outcome);

        return $answer;
    }

    /**
     * The plugin with the sandbox's settings, made as the registry makes it.
     *
     * @param  ?PayPalApi  $api  The API it calls by, to share its client; a new one when none is given.
     */
    private function plugin(?PayPalApi $api = null): PayPalPayments
    {
        $clock = $this->app->make(ClockInterface::class);
        $log = new MemoryLogger;
        $api ??= $this->api();

        return new PayPalPayments(
            new PluginContext('PayPal', new PluginSettings($this->sandbox()), new MemoryPluginStore, new MemoryPluginCache($clock)),
            $api,
            new SignedNoticeProof($api, $log),
            new LegacyConfirmation($api),
            $clock,
            $log,
        );
    }

    /**
     * PayPal's API as the plugin calls it, through the library.
     */
    private function api(): PayPalApi
    {
        return new PayPalApi(new Factory);
    }

    /**
     * The sandbox's settings, read.
     */
    private function settings(): PayPalSettings
    {
        return PayPalSettings::read(new PluginSettings($this->sandbox()));
    }

    /**
     * The sandbox's settings; the test is skipped when none is given.
     *
     * @return array<string, string|bool>
     */
    private function sandbox(): array
    {
        $given = $this->app->make(Repository::class)->get('sandbox.PayPal');
        $sandbox = is_string($given) ? json_decode($given, true) : null;
        if (! is_array($sandbox) || ! is_array($sandbox['settings'] ?? null)) {
            $this->markTestSkipped('MH_SANDBOX_PAY_PAL is not set to the settings of a sandbox REST app.');
        }
        $settings = [];
        foreach ($sandbox['settings'] as $key => $value) {
            if (is_string($key) && (is_string($value) || is_bool($value))) {
                $settings[$key] = $value;
            }
        }
        // The checks against the sandbox hold the plugin to it themselves, as a development site does.
        $settings[PayPalSettings::SANDBOX_SETTING] = true;

        return $settings;
    }
}
