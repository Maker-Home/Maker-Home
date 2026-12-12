<?php

declare(strict_types=1);

namespace Plugins\PayPal\Tests;

use App\Contracts\Capabilities\PaymentCharge;
use App\Contracts\Capabilities\PaymentChargeRequest;
use App\Contracts\Capabilities\PaymentCheckout;
use App\Contracts\Capabilities\PaymentCheckoutCompletion;
use App\Contracts\Capabilities\PaymentCheckoutRequest;
use App\Contracts\Capabilities\PaymentCheckoutResult;
use App\Contracts\Capabilities\PaymentPeriodRequest;
use App\Contracts\Capabilities\PaymentRefund;
use App\Contracts\Capabilities\PaymentRefundRequest;
use App\Contracts\Capabilities\PaymentSettlementPage;
use App\Contracts\Capabilities\PaymentSubscriptionPaymentPage;
use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\PluginSettings;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\PaymentFailureReason;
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
use PaypalServerSdkLib\Models\ConfirmOrderRequest;
use PaypalServerSdkLib\Models\OrderCaptureRequest;
use PaypalServerSdkLib\Models\OrderCaptureRequestPaymentSource;
use PaypalServerSdkLib\Models\OrderRequest;
use PaypalServerSdkLib\Models\PaymentInitiator;
use PaypalServerSdkLib\Models\PaymentSource;
use PaypalServerSdkLib\Models\PaymentTokenRequest;
use PaypalServerSdkLib\Models\PaymentTokenRequestPaymentSource;
use PaypalServerSdkLib\Models\PurchaseUnitRequest;
use PaypalServerSdkLib\Models\SetupTokenRequest;
use PaypalServerSdkLib\Models\SetupTokenRequestCard;
use PaypalServerSdkLib\Models\SetupTokenRequestPaymentSource;
use PaypalServerSdkLib\Models\StoredPaymentSourcePaymentType;
use PaypalServerSdkLib\Models\StoredPaymentSourceUsageType;
use PaypalServerSdkLib\Models\StoreInVaultInstruction;
use PaypalServerSdkLib\Models\VaultInstructionBase;
use PaypalServerSdkLib\Models\VaultTokenRequest;
use PaypalServerSdkLib\Models\VaultTokenRequestType;
use PHPUnit\Framework\Attributes\Group;
use Plugins\PayPal\LegacyConfirmation;
use Plugins\PayPal\PayPalApi;
use Plugins\PayPal\PayPalPayments;
use Plugins\PayPal\PayPalReading;
use Plugins\PayPal\PayPalResponse;
use Plugins\PayPal\PayPalSettings;
use Plugins\PayPal\PayPalSubscriptionPayments;
use Plugins\PayPal\PayPalTranslation;
use Plugins\PayPal\PayPalValues;
use Plugins\PayPal\SignedNoticeProof;
use Psr\Clock\ClockInterface;
use Tests\Support\Integrations\MemoryPluginStore;
use Tests\Support\Integrations\StoppedClock;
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
 * - Proven: a checkout begins two orders PayPal takes before the button is pressed, the button's
 *   `PAYER_ACTION_REQUIRED` and the card fields' `CREATED`, and a checkout that only saves two setup
 *   tokens; a setup token takes the vault's user action, PayPal refusing an order's `PAY_NOW` there as an
 *   invalid value; and PayPal makes a setup token for a PayPal account, or an order that saves one, only
 *   with a return and a cancel address, while an order that saves nothing needs neither. To confirm: what
 *   PayPal adds to the return address when its script sends the whole page away, which needs a browser.
 * - Proven: a card order is completed from the entry the plugin's script hands back, once a card is
 *   attached to it as the card fields attach one (here by the Orders v2 call the fields make, with one of
 *   PayPal's published sandbox cards typed in the test alone): captured once, saved, its twin never
 *   captured. A card PayPal's testing guide declines, by a name on the card, is a capture `DECLINED` with
 *   the bank's code in its processor response, in an order answered `COMPLETED`, and maps to the reason
 *   of its code.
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
 *   errors give it. The same card charged as `RECURRING`, as the core asks of a renewal, is captured
 *   `COMPLETED` with the bank's code `0000`, and sent again takes the money once.
 * - To confirm: that a saved PayPal account is charged with the payer away, since saving one needs the
 *   payer to approve the setup token in a browser.
 * - To confirm: that the button and the card fields load from `www.paypal.com` under the client id in
 *   both environments, that the button takes an order or a setup token made before it is pressed, that
 *   `onApprove` gives `orderID` and `vaultSetupToken` as the guides show, and that the SDK runs under a
 *   page whose policy lets in only the hosts under `paypal.com` and `paypalobjects.com` and its nonce,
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
 * - To confirm by hand, by whoever sets the plugin up, before a dispute's notification is trusted: that
 *   the REST app's access token reads a dispute (`GET /v1/customer/disputes/{id}`) with the permissions
 *   the manifest's least authority names, or which permission it needs beside them, which the manifest
 *   then names (a 403 would fail every true dispute's notification as a fault); and that a dispute the
 *   account does not have is answered 404 with `RESOURCE_NOT_FOUND`, as an order and a payment token
 *   are, which the plugin's recorded answers assume. Both need a dispute, which a payer opens in a browser.
 * - To confirm: whether PayPal shows a capture, a refund or a dispute as soon as it sends its notification;
 *   one it does not show yet is reported as nothing and logged as a changed body.
 * - To confirm by the case that searches the account's transactions, which reads the payments the other
 *   cases made, three hours on: that the search answers the REST app, so Transaction search is on for it;
 *   that a payment's `transaction_id` is the id of its capture; that `fee_amount` is below nothing on a
 *   payment and above nothing on a refund; and which `transaction_status` a record that changes the
 *   balance carries. Still to confirm: what PayPal answers a REST app without Transaction search, which
 *   needs a second app; and that a legacy subscription's payment has in the search the `txn_id` its
 *   notification gave, which needs a subscription a payer approves in a browser.
 */
#[Group('sandbox')]
final class PayPalSandboxTest extends TestCase
{
    /**
     * A Visa card number PayPal publishes for its sandbox, and no real card's, for payments that go
     * through. The sandbox turns a card away as `PAYER_CANNOT_PAY` once its testing guide's declines were
     * made on it, so they are made on another.
     */
    private const string SANDBOX_CARD = '4012888888881881';

    /**
     * Other Visa card numbers PayPal publishes for its sandbox, for the declines of its testing guide. The
     * sandbox turns a card away for good after some declines, so each decline is made on the first of
     * them it still takes.
     */
    private const array DECLINED_CARDS = ['4005519200000004', '4012000077777777', '4217651111111119', '4500600000000061', '4772129056533503', '4915805038587737'];

    private const string RETURN = 'https://frontend.example.org/checkout/return';

    private const string CANCEL = 'https://frontend.example.org/checkout/cancel';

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
     * A checkout begins an order for the button and one for the card fields, each waiting before it is used.
     */
    public function test_a_checkout_begins_an_order_for_the_button_and_one_for_the_card_fields_each_waiting_before_it_is_used(): void
    {
        $reference = self::reference();
        $plugin = $this->plugin();
        $request = $this->checkout($reference, 100, true);

        $start = $plugin->createCheckout($request);
        $this->assertInstanceOf(PaymentCheckout::class, $start, $start instanceof Refusal ? $start->message : '');
        $paypal = $this->api()->getOrder($this->settings(), (string) $start->presentation->settings['paypal']);
        $card = $this->api()->getOrder($this->settings(), (string) $start->presentation->settings['card']);
        $early = $plugin->completeCheckout(new PaymentCheckoutCompletion($reference, 'capture-'.$reference, $request->amount, true, $request->description, ['checkout' => (string) $start->providerReference, 'orderId' => (string) $start->presentation->settings['card']], $start->providerReference));

        $this->assertSame([PaymentPresentationType::Fields, 'data-csp-nonce'], [$start->presentation->type, $start->presentation->nonceAttribute]);
        $this->assertInstanceOf(PayPalResponse::class, $paypal);
        $this->assertInstanceOf(PayPalResponse::class, $card);
        $this->assertSame(['PAYER_ACTION_REQUIRED', PayPalValues::customId($reference)], [$paypal->body['status'] ?? null, $paypal->body['purchase_units'][0]['custom_id'] ?? null], 'The button\'s order: '.json_encode($paypal->body['status'] ?? null));
        $this->assertSame(['CREATED', PayPalValues::customId($reference)], [$card->body['status'] ?? null, $card->body['purchase_units'][0]['custom_id'] ?? null], 'The card fields\' order: '.json_encode($card->body['status'] ?? null));
        $this->assertInstanceOf(Refusal::class, $early, 'A completion before a card is attached takes nothing and leaves the order open.');
        $this->assertSame(RefusalCode::Unavailable, $early->code);
    }

    /**
     * A checkout that only saves begins a setup token for the button and one for the card fields.
     */
    public function test_a_checkout_that_only_saves_begins_a_setup_token_for_the_button_and_one_for_the_card_fields(): void
    {
        $reference = self::reference();

        $start = $this->plugin()->createCheckout($this->checkout($reference, 0, true));

        $this->assertInstanceOf(PaymentCheckout::class, $start, $start instanceof Refusal ? $start->message : '');
        $paypal = $this->api()->getSetupToken($this->settings(), (string) $start->presentation->settings['paypal']);
        $card = $this->api()->getSetupToken($this->settings(), (string) $start->presentation->settings['card']);
        $this->assertInstanceOf(PayPalResponse::class, $paypal);
        $this->assertInstanceOf(PayPalResponse::class, $card);
        $this->assertSame('PAYER_ACTION_REQUIRED', $paypal->body['status'] ?? null, (string) json_encode([$paypal->status, $paypal->body['status'] ?? null]));
        $this->assertTrue($card->succeeded(), (string) json_encode([$card->status, $card->body['status'] ?? null]));
    }

    /**
     * A card attached to its order as the card fields attach one is completed from the script's entry once.
     */
    public function test_a_card_attached_to_its_order_as_the_card_fields_attach_one_is_completed_from_the_script_s_entry_once(): void
    {
        $reference = self::reference();
        $api = $this->api();
        $plugin = $this->plugin($api);
        $request = $this->checkout($reference, 100, true);
        $start = $plugin->createCheckout($request);
        $this->assertInstanceOf(PaymentCheckout::class, $start, $start instanceof Refusal ? $start->message : '');
        $card = (string) $start->presentation->settings['card'];
        $this->assertSame(200, $this->attachCard($api, $card, 'Sample Cardholder', self::SANDBOX_CARD));
        $completion = new PaymentCheckoutCompletion($reference, 'capture-'.$reference, $request->amount, true, $request->description, ['checkout' => (string) $start->providerReference, 'orderId' => $card], $start->providerReference);

        $first = $plugin->completeCheckout($completion);
        $again = $plugin->completeCheckout($completion);
        $twin = $api->getOrder($this->settings(), (string) $start->presentation->settings['paypal']);

        $this->assertInstanceOf(PaymentCheckoutResult::class, $first, $first instanceof Refusal ? $first->message.' '.$first->devMessage : '');
        $this->assertInstanceOf(PaymentCheckoutResult::class, $again);
        $this->assertSame([PaymentOutcome::Succeeded, 100], [$first->charge?->outcome, $first->charge?->amount->amount]);
        $this->assertSame($first->charge?->providerReference, $again->charge?->providerReference, 'A second completion makes no second capture.');
        $this->assertInstanceOf(PayPalResponse::class, $twin);
        $this->assertSame('PAYER_ACTION_REQUIRED', $twin->body['status'] ?? null, 'The button\'s order is left to run out.');
        $this->assertNotNull($first->savedMethod, 'The card is kept in the vault: '.json_encode($first->charge?->detail));
        $this->assertSame(['Visa', substr(self::SANDBOX_CARD, -4)], [$first->savedMethod->brand, $first->savedMethod->lastFour]);
        $this->assertSame($first->savedMethod->token, $again->savedMethod?->token);
        $this->assertTrue($plugin->deletePaymentMethod($first->savedMethod->token));
    }

    /**
     * A card is saved with no charge from its setup token as the plugin makes it, and only with the check's ways back.
     */
    public function test_a_card_is_saved_with_no_charge_from_its_setup_token_as_the_plugin_makes_it_and_only_with_the_check_s_ways_back(): void
    {
        $settings = $this->settings();
        $api = $this->api();
        $store = new MemoryPluginStore;
        $plugin = $this->plugin($api, $store);
        $reference = self::reference();
        $request = $this->checkout($reference, 0, true);
        $start = $plugin->createCheckout($request);
        $this->assertInstanceOf(PaymentCheckout::class, $start, $start instanceof Refusal ? $start->message : '');
        // The card fields attach the card by a call of PayPal's own script that no public API offers, so the
        // card is typed into the setup token the plugin's own request makes, here in the test alone.
        $typed = $this->typedInto(PayPalPayments::cardSetup($request));
        $setup = $api->createSetupToken($settings, new SetupTokenRequest($this->cardSource($typed)), 'setup-'.$reference);
        $this->assertInstanceOf(PayPalResponse::class, $setup);
        $this->assertSame('APPROVED', $setup->body['status'] ?? null, 'A card setup token with the bank\'s check and its ways back: '.json_encode([$setup->status, $setup->body['status'] ?? null]));
        $setupId = (string) $setup->body['id'];
        $kept = (array) $store->get('checkout:'.$reference);
        $kept['begun'][0]['card'] = $setupId;
        $store->put('checkout:'.$reference, $kept);
        $unchecked = new SetupTokenRequestCard;
        $unchecked->setVerificationMethod('SCA_WHEN_REQUIRED');
        $stuck = $api->createSetupToken($settings, new SetupTokenRequest($this->cardSource($this->typedInto($unchecked))), 'stuck-'.$reference);

        $saved = $plugin->completeCheckout(new PaymentCheckoutCompletion($reference, 'save-'.$reference, $request->amount, true, $request->description, ['checkout' => (string) $start->providerReference, 'setupToken' => $setupId], $start->providerReference));

        $this->assertInstanceOf(PaymentCheckoutResult::class, $saved, $saved instanceof Refusal ? $saved->devMessage : '');
        $this->assertNull($saved->charge, 'Nothing is charged.');
        $this->assertNotNull($saved->savedMethod, 'The card is saved: '.json_encode($saved->failureReason));
        $this->assertSame(['Visa', substr(self::SANDBOX_CARD, -4)], [$saved->savedMethod->brand, $saved->savedMethod->lastFour]);
        $this->assertTrue($plugin->deletePaymentMethod($saved->savedMethod->token));
        $this->assertInstanceOf(PayPalResponse::class, $stuck);
        $this->assertSame('CREATED', $stuck->body['status'] ?? null, 'The bank\'s check asked for with no ways back leaves the card unapproved, which a completion read as the payer to act.');
    }

    /**
     * A card PayPal's testing guide declines maps to the reason of the bank's code.
     */
    public function test_a_card_paypal_s_testing_guide_declines_maps_to_the_reason_of_the_bank_s_code(): void
    {
        $cases = [
            'CCREJECT-REFUSED' => ['0500', PaymentFailureReason::NeverWorks],
            'CCREJECT-IF' => ['5120', PaymentFailureReason::TryAgainLater],
            'CCREJECT-EC' => ['5400', PaymentFailureReason::PayerMustAct],
        ];
        $api = $this->api();
        $plugin = $this->plugin($api);
        foreach ($cases as $name => [$code, $reason]) {
            $reference = self::reference();
            $request = $this->checkout($reference, 100, false);
            $start = $plugin->createCheckout($request);
            $this->assertInstanceOf(PaymentCheckout::class, $start, $start instanceof Refusal ? $start->message : '');
            $card = (string) $start->presentation->settings['card'];
            $attached = 0;
            foreach (self::DECLINED_CARDS as $number) {
                $attached = $this->attachCard($api, $card, $name, $number);
                if ($attached === 200) {
                    break;
                }
            }
            $this->assertSame(200, $attached, $name.': the sandbox took none of its published cards.');

            $outcome = $plugin->completeCheckout(new PaymentCheckoutCompletion($reference, 'capture-'.$reference, $request->amount, false, $request->description, ['checkout' => (string) $start->providerReference, 'orderId' => $card], $start->providerReference));

            $this->assertInstanceOf(PaymentCheckoutResult::class, $outcome, $name.($outcome instanceof Refusal ? ': '.$outcome->devMessage : ''));
            $this->assertSame([PaymentOutcome::Failed, $reason, 'DECLINED '.$code], [$outcome->charge?->outcome, $outcome->charge?->failureReason, $outcome->charge?->detail], $name);
        }
    }

    /**
     * A setup token kept in the vault reads as vaulted and made into a method again answers the same method.
     */
    public function test_a_setup_token_kept_in_the_vault_reads_as_vaulted_and_made_into_a_method_again_answers_the_same_method(): void
    {
        $settings = $this->settings();
        $api = $this->api();
        $plugin = $this->plugin($api);
        $reference = self::reference();
        $card = new SetupTokenRequestCard;
        $card->setName('Sample Cardholder');
        $card->setNumber(self::SANDBOX_CARD);
        $card->setExpiry($this->app->make(ClockInterface::class)->now()->modify('+3 years')->format('Y-m'));
        $card->setSecurityCode('123');
        $source = new SetupTokenRequestPaymentSource;
        $source->setCard($card);
        $setup = $api->createSetupToken($settings, new SetupTokenRequest($source), 'setup-'.$reference);
        $this->assertInstanceOf(PayPalResponse::class, $setup);
        $setupId = (string) ($setup->body['id'] ?? '');
        $tokenSource = new PaymentTokenRequestPaymentSource;
        $tokenSource->setToken(new VaultTokenRequest($setupId, VaultTokenRequestType::SETUP_TOKEN));

        $made = $api->createPaymentToken($settings, new PaymentTokenRequest($tokenSource), 'token-'.$reference);
        $read = $api->getSetupToken($settings, $setupId);
        $twice = $api->createPaymentToken($settings, new PaymentTokenRequest($tokenSource), 'token-again-'.$reference);

        $this->assertSame('APPROVED', $setup->body['status'] ?? null, 'A setup token with a card in it: '.json_encode([$setup->status, $setup->body['status'] ?? null]));
        $this->assertInstanceOf(PayPalResponse::class, $made);
        $this->assertTrue($made->succeeded(), (string) json_encode([$made->status, $made->issue()]));
        $this->assertInstanceOf(PayPalResponse::class, $read);
        $this->assertInstanceOf(PayPalResponse::class, $twice);
        $this->assertSame(['VAULTED', 200, $made->body['id'] ?? null], [$read->body['status'] ?? null, $twice->status, $twice->body['id'] ?? null], 'Kept once: '.json_encode([$read->body['status'] ?? null, $twice->status, $twice->issue()]));
        $this->assertTrue($plugin->deletePaymentMethod((string) ($made->body['id'] ?? '')));
    }

    /**
     * A checkout in forint or new taiwan dollars is taken in whole units.
     */
    public function test_a_checkout_in_forint_or_new_taiwan_dollars_is_taken_in_whole_units(): void
    {
        foreach (['HUF' => 500000, 'TWD' => 10000] as $currency => $amount) {
            $reference = self::reference();

            $start = $this->plugin()->createCheckout(new PaymentCheckoutRequest($reference, 'key-'.$reference, new Money($amount, $currency), false, 'A sandbox checkout', self::RETURN, self::CANCEL, 'state-'.substr(self::reference(), 8)));

            $this->assertInstanceOf(PaymentCheckout::class, $start, $currency.($start instanceof Refusal ? ': '.$start->message : ''));
        }
    }

    /**
     * A checkout given no way back begins what PayPal takes for it, and takes nothing.
     */
    public function test_a_checkout_given_no_way_back_begins_what_paypal_takes_for_it(): void
    {
        foreach ([100 => false, 0 => true] as $amount => $save) {
            $reference = self::reference();

            $start = $this->plugin()->createCheckout(new PaymentCheckoutRequest($reference, 'key-'.$reference, new Money($amount, 'USD'), $save, 'A sandbox checkout on the card fields'));

            $this->assertInstanceOf(PaymentCheckout::class, $start, ($save ? 'A setup token: ' : 'An order: ').($start instanceof Refusal ? $start->message : ''));
            $this->assertSame(PaymentPresentationType::Fields, $start->presentation->type);
            $this->assertSame($save, $start->presentation->settings['paypal'] === null, 'Without a way back the button is drawn only where nothing is saved.');
        }
    }

    /**
     * A card payment made by the API is captured, saved, refunded in part and the rest once each, and the
     * saved card is charged with the payer away, once as unscheduled and once as recurring.
     */
    public function test_a_card_payment_is_captured_saved_refunded_in_part_and_the_rest_and_charged_again_with_the_payer_away(): void
    {
        $settings = $this->settings();
        $api = $this->api();
        $store = new MemoryPluginStore;
        $plugin = $this->plugin($api, $store);
        $reference = self::reference();

        $made = $api->createOrder($settings, $this->cardOrder($reference), 'key-'.$reference);
        $this->assertInstanceOf(PayPalResponse::class, $made);
        $this->assertTrue($made->succeeded(), 'PayPal\'s answer to an order paid by card: '.json_encode([$made->status, $made->body]));
        $orderId = (string) ($made->body['id'] ?? '');
        $order = PayPalTranslation::captureOf($made->body) === null ? $api->captureOrder($settings, $orderId, new OrderCaptureRequest, 'capture-'.$reference) : $made;
        $this->assertInstanceOf(PayPalResponse::class, $order);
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

        $this->assertSame($first->providerReference, $firstAgain->providerReference, 'A refund sent twice is made once.');
        $this->assertSame($second->providerReference, $secondAgain->providerReference, 'A refund sent twice is made once.');
        $this->assertNotSame($first->providerReference, $second->providerReference);
        $this->assertInstanceOf(PayPalResponse::class, $after);
        $refunds = $after->body['purchase_units'][0]['payments']['refunds'] ?? [];
        $this->assertCount(2, is_array($refunds) ? $refunds : [], 'PayPal holds one refund for each: '.json_encode($refunds));
        $this->assertSame('REFUNDED', PayPalTranslation::captureOf($after->body)['status'] ?? null, 'The capture is refunded in whole.');

        $this->assertNotNull($vaulted, 'The answer to the capture of an order that saves a card names the vault id: '.json_encode($order->body['payment_source'] ?? null));
        $again = new PaymentChargeRequest('charge-'.$reference, 'key-charge-'.$reference, $vaulted->token, new Money(150, 'USD'), 'A sandbox charge with the payer away');
        $charge = $plugin->chargePaymentMethod($again);
        $repeat = $plugin->chargePaymentMethod($again);
        $this->assertInstanceOf(PaymentCharge::class, $charge, $charge instanceof Refusal ? $charge->message : '');
        $this->assertSame([PaymentOutcome::Succeeded, 'COMPLETED'], [$charge->outcome, $charge->detail], 'A saved card charged with the payer away, UNSCHEDULED: '.json_encode($charge));
        $this->assertInstanceOf(PaymentCharge::class, $repeat);
        $this->assertSame($charge->providerReference, $repeat->providerReference, 'A charge sent again takes the money once.');
        $series = new PaymentChargeRequest('series-'.$reference, 'key-series-'.$reference, $vaulted->token, new Money(150, 'USD'), 'A sandbox renewal with the payer away', true);
        $renewal = $plugin->chargePaymentMethod($series);
        $renewalAgain = $plugin->chargePaymentMethod($series);
        $this->assertInstanceOf(PaymentCharge::class, $renewal, $renewal instanceof Refusal ? $renewal->message : '');
        $this->assertSame([PaymentOutcome::Succeeded, 'COMPLETED'], [$renewal->outcome, $renewal->detail], 'A saved card charged with the payer away, RECURRING: '.json_encode($renewal));
        $this->assertInstanceOf(PaymentCharge::class, $renewalAgain);
        $this->assertSame($renewal->providerReference, $renewalAgain->providerReference, 'A recurring charge sent again takes the money once.');
        $kept = $store->get('charge:'.$series->referenceId);
        $renewalOrders = is_array($kept) && is_array($kept['orders'] ?? null) ? $kept['orders'] : [];
        $this->assertCount(1, $renewalOrders);
        $renewalOrder = $api->getOrder($settings, (string) $renewalOrders[0]);
        $this->assertInstanceOf(PayPalResponse::class, $renewalOrder);
        $renewalCapture = PayPalTranslation::captureOf($renewalOrder->body);
        $this->assertSame(['COMPLETED', '0000'], [$renewalCapture['status'] ?? null, $renewalCapture['processor_response']['response_code'] ?? null], 'PayPal\'s capture of a recurring charge: '.json_encode($renewalCapture));
        $this->assertTrue($plugin->deletePaymentMethod($vaulted->token));
        $this->assertTrue($plugin->deletePaymentMethod($vaulted->token), 'A method deleted before is removed already.');
        $gone = $api->getPaymentToken($settings, $vaulted->token);
        $this->assertInstanceOf(PayPalResponse::class, $gone);
        // The sandbox has answered a read of a deleted method both 404 and 204 with no body; either holds no method.
        $this->assertTrue($gone->notFound() || ($gone->status === 204 && $gone->body === []), 'A deleted method is gone: '.json_encode([$gone->status, $gone->body]));
        $after = $plugin->chargePaymentMethod(new PaymentChargeRequest('after-'.$reference, 'key-after-'.$reference, $vaulted->token, new Money(150, 'USD'), 'A sandbox charge of a deleted method'));
        $this->assertInstanceOf(PaymentCharge::class, $after);
        $this->assertSame([PaymentOutcome::Failed, PaymentFailureReason::NeverWorks], [$after->outcome, $after->failureReason], 'A deleted method is charged nothing and fails for good.');
    }

    /**
     * A repeat of a request under the same request id makes no second thing.
     */
    public function test_a_repeat_of_a_request_under_the_same_request_id_makes_no_second_thing(): void
    {
        $settings = $this->settings();
        $api = $this->api();
        $reference = self::reference();
        $order = new OrderRequest(CheckoutPaymentIntent::CAPTURE, [new PurchaseUnitRequest(new AmountWithBreakdown('USD', '1.00'))]);
        $source = new SetupTokenRequestPaymentSource;
        $source->setCard(new SetupTokenRequestCard);

        $orders = [$api->createOrder($settings, $order, 'key-'.$reference), $api->createOrder($settings, $order, 'key-'.$reference)];
        $setups = [$api->createSetupToken($settings, new SetupTokenRequest($source), 'setup-'.$reference), $api->createSetupToken($settings, new SetupTokenRequest($source), 'setup-'.$reference)];

        foreach ([...$orders, ...$setups] as $response) {
            $this->assertInstanceOf(PayPalResponse::class, $response);
            $this->assertTrue($response->succeeded(), (string) json_encode([$response->status, $response->body]));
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
        $reference = self::reference();
        $unit = new PurchaseUnitRequest(new AmountWithBreakdown('USD', '1.00'));
        $unit->setCustomId($reference);

        $read = $api->getPaymentToken($settings, 'sandboxnosuchtoken');
        $order = $api->createOrder($settings, new OrderRequest(CheckoutPaymentIntent::CAPTURE, [$unit]), 'key-'.$reference);
        $this->assertInstanceOf(PayPalResponse::class, $order);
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

        $this->assertInstanceOf(PayPalResponse::class, $read);
        $this->assertTrue($read->notFound(), (string) json_encode([$read->status, $read->body]));
        $this->assertInstanceOf(PayPalResponse::class, $captured);
        $this->assertSame([403, 'PERMISSION_DENIED'], [$captured->status, $captured->issue()], (string) json_encode($captured->body));
    }

    /**
     * An order PayPal does not have is answered as paypal's own not found.
     */
    public function test_an_order_paypal_does_not_have_is_answered_as_paypal_s_own_not_found(): void
    {
        $response = $this->api()->getOrder($this->settings(), '0AB12345CD678901E');

        $this->assertInstanceOf(PayPalResponse::class, $response);
        $this->assertTrue($response->notFound(), 'Only PayPal\'s own word is believed as the thing being gone.');
    }

    /**
     * The account's transactions are searched and read as withdrawals, and what was to confirm of them holds.
     * It only reads: the payments of the sandbox account's last 31 days, up to three hours ago, which the
     * other cases here made.
     */
    public function test_the_account_s_transactions_are_searched_and_read_as_withdrawals_and_what_was_to_confirm_of_them_holds(): void
    {
        $settings = $this->settings();
        $api = $this->api();
        $clock = $this->app->make(ClockInterface::class);
        $until = $clock->now()->modify('-'.PayPalReading::SHOWN_AFTER_SECONDS.' seconds');
        $from = $until->modify('-'.PayPalReading::WINDOW_DAYS.' days');

        $token = $api->accessToken($settings);
        $this->assertIsString($token, 'PayPal gives the REST app an access token.');
        $search = $api->searchTransactions($settings, $token, $from, $until, 1);

        $this->assertTrue($search->succeeded(), 'PayPal\'s answer to the transaction search, which needs Transaction search on the REST app: status '.$search->status.', '.($search->issue() ?? 'no issue named'));
        $details = $search->body['transaction_details'] ?? null;
        $this->assertIsArray($details);
        $this->assertIsInt($search->body['total_pages'] ?? null);
        $statuses = [];
        foreach ($details as $detail) {
            $info = is_array($detail) && is_array($detail['transaction_info'] ?? null) ? $detail['transaction_info'] : [];
            $code = (string) ($info['transaction_event_code'] ?? '');
            $statuses[] = (string) ($info['transaction_status'] ?? '');
            $fee = is_array($info['fee_amount'] ?? null) ? (string) ($info['fee_amount']['value'] ?? '') : null;
            if (str_starts_with($code, 'T00') && ! str_starts_with((string) ($info['transaction_amount']['value'] ?? ''), '-')) {
                $this->assertTrue($fee === null || str_starts_with($fee, '-') || (float) $fee === 0.0, 'A payment\'s fee is below nothing where PayPal kept one, on '.$code.'.');
                $capture = $api->getCapture($settings, (string) ($info['transaction_id'] ?? ''));
                $this->assertInstanceOf(PayPalResponse::class, $capture);
                $this->assertTrue($capture->succeeded(), 'A payment\'s transaction id is the id of its capture, on '.$code.': status '.$capture->status.'.');
            }
            if ($code === 'T1107' && $fee !== null) {
                $this->assertFalse(str_starts_with($fee, '-') && (float) $fee !== 0.0, 'A refund\'s fee given back is above nothing.');
            }
        }
        $this->assertSame([], array_values(array_diff(array_unique($statuses), ['S', 'P', 'V', 'D'])), 'The statuses a record that changes the balance carries.');
        $page = $this->plugin($api)->listSettlements(new PaymentPeriodRequest($from, $until));
        $this->assertInstanceOf(PaymentSettlementPage::class, $page, $page instanceof Refusal ? $page->message : '');
    }

    /**
     * The payments of the subscriptions the sandbox account runs are read over its last 30 days, a page
     * without fault. It only reads.
     */
    public function test_the_payments_of_the_account_s_subscriptions_are_read_over_the_last_thirty_days(): void
    {
        $now = $this->app->make(ClockInterface::class)->now();

        $page = $this->plugin()->listSubscriptionPayments(new PaymentPeriodRequest($now->modify('-30 days'), $now));

        $this->assertInstanceOf(PaymentSubscriptionPaymentPage::class, $page, $page instanceof Refusal ? $page->message : '');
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
     * A new reference of the run's own, in letters alone after its prefix, so no run of it is ever read as
     * a card's number.
     */
    private static function reference(): string
    {
        return 'sandbox-'.strtr(bin2hex(random_bytes(8)), '0123456789', 'ghijklmnop');
    }

    /**
     * A checkout given a way back, as the reference frontend begins one.
     *
     * @param  string  $reference  Its reference.
     * @param  int  $amount  What it charges, in cents.
     * @param  bool  $saveMethod  Whether it saves the method.
     */
    private function checkout(string $reference, int $amount, bool $saveMethod): PaymentCheckoutRequest
    {
        return new PaymentCheckoutRequest($reference, 'key-'.$reference, new Money($amount, 'USD'), $saveMethod, 'A sandbox checkout', self::RETURN, self::CANCEL, 'state-'.substr(self::reference(), 8));
    }

    /**
     * Attach one of PayPal's sandbox cards to an order, by the Orders v2 call PayPal's card fields make
     * when the payer submits them, and answer its status. The card is typed here, in the test alone: the
     * plugin never takes one. A name of PayPal's testing guide on the card has the bank decline it.
     *
     * @param  PayPalApi  $api  PayPal's API, whose library's client is used.
     * @param  string  $orderId  The order.
     * @param  string  $name  The name on the card.
     * @param  string  $number  One of PayPal's sandbox cards.
     */
    private function attachCard(PayPalApi $api, string $orderId, string $name, string $number): int
    {
        $card = new CardRequest;
        $card->setName($name);
        $card->setNumber($number);
        $card->setExpiry($this->app->make(ClockInterface::class)->now()->modify('+3 years')->format('Y-m'));
        $card->setSecurityCode('123');
        $source = new PaymentSource;
        $source->setCard($card);

        return $api->client($this->settings())->getOrdersController()->confirmOrder(['id' => $orderId, 'body' => new ConfirmOrderRequest($source)])->getStatusCode() ?? 0;
    }

    /**
     * One of PayPal's sandbox cards typed into a setup token's card, in the test alone.
     *
     * @param  SetupTokenRequestCard  $card  The card as the plugin makes it.
     */
    private function typedInto(SetupTokenRequestCard $card): SetupTokenRequestCard
    {
        $card->setName('Sample Cardholder');
        $card->setNumber(self::SANDBOX_CARD);
        $card->setExpiry($this->app->make(ClockInterface::class)->now()->modify('+3 years')->format('Y-m'));
        $card->setSecurityCode('123');

        return $card;
    }

    /**
     * A setup token's payment source of a card.
     *
     * @param  SetupTokenRequestCard  $card  The card.
     */
    private function cardSource(SetupTokenRequestCard $card): SetupTokenRequestPaymentSource
    {
        $source = new SetupTokenRequestPaymentSource;
        $source->setCard($card);

        return $source;
    }

    /**
     * A refund that went through.
     *
     * @param  PaymentRefund|Refusal  $response  The plugin's answer to a refund.
     */
    private function refunded(PaymentRefund|Refusal $response): PaymentRefund
    {
        $this->assertInstanceOf(PaymentRefund::class, $response, $response instanceof Refusal ? $response->message : '');
        $this->assertSame(PaymentOutcome::Succeeded, $response->outcome);

        return $response;
    }

    /**
     * The plugin with the sandbox's settings, made as the registry makes it.
     *
     * @param  ?PayPalApi  $api  The API it calls by, to share its client; a new one when none is given.
     * @param  ?MemoryPluginStore  $store  Its store, to share it; a new one when none is given.
     */
    private function plugin(?PayPalApi $api = null, ?MemoryPluginStore $store = null): PayPalPayments
    {
        $clock = $this->app->make(ClockInterface::class);
        $log = new MemoryLogger;
        $api ??= $this->api();

        return new PayPalPayments(
            new PluginContext('PayPal', new PluginSettings($this->sandbox()), $store ?? new MemoryPluginStore, new MemoryPluginCache($clock)),
            $api,
            new SignedNoticeProof($api, $log),
            new LegacyConfirmation($api),
            new PayPalReading($api, $clock, $log),
            new PayPalSubscriptionPayments($api),
            $clock,
            $log,
        );
    }

    /**
     * PayPal's API as the plugin calls it, through the library.
     */
    private function api(): PayPalApi
    {
        return new PayPalApi(new Factory, new StoppedClock(new \DateTimeImmutable('@1800000000')));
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
