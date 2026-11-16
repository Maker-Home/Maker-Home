<?php

declare(strict_types=1);

namespace Plugins\PayPal\Tests;

use App\Contracts\Capabilities\PaymentCheckoutRequest;
use App\Contracts\Capabilities\PaymentCheckoutStart;
use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\PluginSettings;
use App\Enums\Integrations\PaymentPresentationType;
use App\Support\Integrations\MemoryPluginCache;
use App\Support\Memberships\Money;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\Client\Factory;
use PHPUnit\Framework\Attributes\Group;
use Plugins\PayPal\LegacyConfirmation;
use Plugins\PayPal\PayPalAnswer;
use Plugins\PayPal\PayPalApi;
use Plugins\PayPal\PayPalPayments;
use Plugins\PayPal\PayPalSettings;
use Plugins\PayPal\SignedNoticeProof;
use Psr\Clock\ClockInterface;
use Tests\Support\Integrations\MemoryPluginStore;
use Tests\Support\MemoryLogger;
use Tests\TestCase;

/**
 * The PayPal plugin against PayPal's own sandbox, in the sandbox group, which the default run leaves
 * out: run on purpose with `mh test sandbox`, with `MH_SANDBOX_PAY_PAL` set to a JSON object of the
 * plugin's settings (`settings`) for a sandbox REST app; it sets the `sandbox` setting on itself. It proves the
 * credentials and begins checkouts, which nobody approves, so they run out at PayPal and take nothing.
 * Skipped when it is not set.
 *
 * What is still to confirm of this plugin, each built to PayPal's published documentation and its
 * recorded fake answering as the documentation does (docs/design.md section 8.2, R365); a case here proves
 * those a test can reach without a payer:
 * - that a setup token's approval page is on a host the plugin sends a payer to, as the guide to saving
 *   an account shows it on `sandbox.paypal.com`, and what PayPal adds to the return address of a setup
 *   token once the payer approves, which the guide does not name (a case here proves the first);
 * - that the forint and the New Taiwan dollar are taken in whole units (a case here);
 * - that a thing PayPal does not have is answered 404 with `RESOURCE_NOT_FOUND` (a case here);
 * - that a capture or a refund repeated while the first is in progress is answered 409, and what it
 *   answers once the first is done;
 * - whether a signed notification sent again carries its first transmission time or a new one, which a
 *   webhook pointed at a listener of the account's own shows;
 * - that a refund's `custom_id` holds 127 characters at most, so a longer reference is sent as its digest;
 * - that an order and a setup token made for the card fields, with a card as their payment source and no
 *   card in it, are taken as PayPal's guides to card fields show them (a case here);
 * - that the card fields load from `www.paypal.com` under the client id in both environments, that
 *   `onApprove` gives `orderID` and `vaultSetupToken` as the guides show, and that PayPal's SDK runs under
 *   a page whose policy lets in only the hosts under `paypal.com` and `paypalobjects.com`, with no
 *   inline script or style, which PayPal's guide to a page's policy allows only with a nonce (no case
 *   here: it needs a browser and a payer);
 * - that the account is approved for advanced card payments, which the card fields need, and for
 *   charging a saved PayPal account with the payer away (no case here: it is the account's own state,
 *   and PayPal answers a card checkout of an account not approved with an issue the guides do not name);
 * - that the vault id and its status `VAULTED` are in the answer to the capture of an order that saves
 *   a card, and not only in the notification of a payment token made later, which the guide to saving
 *   during a purchase says comes where the status is `APPROVED` (no case here: it needs a payer);
 * - that an order made with no payment source is captured with a vault id as its payment source and a
 *   stored credential the merchant started, with the payer away, and the capture is in that answer (no
 *   case here: it needs a saved method, which needs a payer); and that a vault id PayPal does not hold
 *   is answered 422 with `INVALID_VAULT_ID`, as the Orders v2 errors give it (a case here);
 * - that a saved card charged with `payment_type` `UNSCHEDULED` is taken without the card network's
 *   reference of its first payment, which PayPal derives for a card its vault kept, and is not turned
 *   down with `MISSING_PREVIOUS_REFERENCE`; and whether dues are to be marked `RECURRING`, which the
 *   charge as the core asks it does not say (no case here: it needs a saved card);
 * - that a payment token PayPal's vault does not hold is read as 404 with `RESOURCE_NOT_FOUND` (a case
 *   here);
 * - how long PayPal keeps an order made with no payment source that was never captured, and a request id
 *   (no case here: it takes days);
 * - how long PayPal goes on showing an order, a captured one above all: a refund is asked for only while
 *   an order under its charge shows the capture, and completing an order takes one PayPal no longer
 *   shows as holding nothing (no case here: it takes days);
 * - whether a capture tells how much of it was given back, which no source in hand says, so a refund
 *   never rests on it;
 * - that `test_ipn` is 1 in every legacy notification of the sandbox and absent from the live system's,
 *   as the variables reference gives it for the sandbox (no case here: it needs a payer);
 * - that `recurring_payment_outstanding_payment` and `recurring_payment_outstanding_payment_failed`
 *   are sent with a `txn_id` and a `payment_status`, by which they are judged, since the variables
 *   reference read names neither type (no case here: it needs a payer);
 * - how PayPal writes a legacy notification's `receipt_id`, which the variables reference gives no form
 *   for, and which is set apart from the card check as PayPal's own id;
 * - whether a signed notification PayPal sends again keeps its transmission id, which names one whose
 *   body does not read.
 */
#[Group('sandbox')]
final class PayPalSandboxTest extends TestCase
{
    /**
     * Its own test passes with the sandbox's settings.
     */
    public function test_its_own_test_passes_with_the_sandbox_s_settings(): void
    {
        $outcome = $this->plugin()->selfTest();

        $this->assertTrue($outcome->passed, $outcome->detail);
    }

    /**
     * A checkout begins on PayPal's pages and takes nothing.
     */
    public function test_a_checkout_begins_on_paypal_s_pages(): void
    {
        $reference = 'sandbox-'.bin2hex(random_bytes(8));

        $start = $this->plugin()->beginCheckout(new PaymentCheckoutRequest($reference, 'key-'.$reference, new Money(100, 'USD'), false, 'A sandbox checkout', 'https://frontend.example.org/checkout/return', 'https://frontend.example.org/checkout/cancel', 'state-'.bin2hex(random_bytes(12))));

        $this->assertInstanceOf(PaymentCheckoutStart::class, $start);
        $this->assertSame(PaymentPresentationType::Redirect, $start->presentation->type);
        $this->assertStringStartsWith('https://www.sandbox.paypal.com/', (string) $start->presentation->address);
    }

    /**
     * A checkout that only saves sends the payer to a host the plugin takes.
     */
    public function test_a_checkout_that_only_saves_sends_the_payer_to_a_host_the_plugin_takes(): void
    {
        $reference = 'sandbox-'.bin2hex(random_bytes(8));

        $start = $this->plugin()->beginCheckout(new PaymentCheckoutRequest($reference, 'key-'.$reference, new Money(0, 'USD'), true, 'A sandbox account to save', 'https://frontend.example.org/checkout/return', 'https://frontend.example.org/checkout/cancel', 'state-'.bin2hex(random_bytes(12))));

        $this->assertInstanceOf(PaymentCheckoutStart::class, $start, 'PayPal\'s answer names an approval page on one of the plugin\'s hosts.');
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

            $this->assertInstanceOf(PaymentCheckoutStart::class, $start, $currency);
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

            $this->assertInstanceOf(PaymentCheckoutStart::class, $start, $save ? 'A setup token.' : 'An order.');
            $this->assertSame(PaymentPresentationType::Fields, $start->presentation->type);
        }
    }

    /**
     * A saved method PayPal does not hold is read as not found, and captured as an invalid vault id.
     */
    public function test_a_saved_method_paypal_does_not_hold_is_read_as_not_found_and_captured_as_an_invalid_vault_id(): void
    {
        $settings = PayPalSettings::read(new PluginSettings($this->sandbox()));
        $api = new PayPalApi(new Factory, $this->app->make(ClockInterface::class));
        $reference = 'sandbox-'.bin2hex(random_bytes(8));

        $read = $api->json($settings, 'GET', '/v3/vault/payment-tokens/sandboxnosuchtoken');
        $order = $api->json($settings, 'POST', '/v2/checkout/orders', ['intent' => 'CAPTURE', 'purchase_units' => [['custom_id' => $reference, 'amount' => ['currency_code' => 'USD', 'value' => '1.00']]]], 'key-'.$reference);
        $this->assertInstanceOf(PayPalAnswer::class, $order);
        $this->assertSame('CREATED', $order->body['status'] ?? null, 'An order with no payment source waits.');
        $captured = $api->json($settings, 'POST', '/v2/checkout/orders/'.rawurlencode((string) ($order->body['id'] ?? '')).'/capture', ['payment_source' => ['card' => ['vault_id' => 'sandboxnosuchtoken', 'stored_credential' => ['payment_initiator' => 'MERCHANT', 'payment_type' => 'UNSCHEDULED', 'usage' => 'SUBSEQUENT']]]], 'capture-'.$reference);

        $this->assertInstanceOf(PayPalAnswer::class, $read);
        $this->assertTrue($read->notFound());
        $this->assertInstanceOf(PayPalAnswer::class, $captured);
        $this->assertSame([422, 'INVALID_VAULT_ID'], [$captured->status, $captured->issue()]);
    }

    /**
     * An order PayPal does not have is answered as paypal's own not found.
     */
    public function test_an_order_paypal_does_not_have_is_answered_as_paypal_s_own_not_found(): void
    {
        $settings = PayPalSettings::read(new PluginSettings($this->sandbox()));
        $api = new PayPalApi(new Factory, $this->app->make(ClockInterface::class));

        $answer = $api->json($settings, 'GET', '/v2/checkout/orders/0AB12345CD678901E');

        $this->assertInstanceOf(PayPalAnswer::class, $answer);
        $this->assertTrue($answer->notFound(), 'Only PayPal\'s own word is believed as the thing being gone.');
    }

    /**
     * The plugin with the sandbox's settings, made as the registry makes it.
     */
    private function plugin(): PayPalPayments
    {
        $clock = $this->app->make(ClockInterface::class);
        $log = new MemoryLogger;
        $api = new PayPalApi(new Factory, $clock);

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
