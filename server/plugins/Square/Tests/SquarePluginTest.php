<?php

declare(strict_types=1);

namespace Plugins\Square\Tests;

use App\Contracts\Capabilities\IncomingWebhook;
use App\Contracts\Capabilities\PaymentCharge;
use App\Contracts\Capabilities\PaymentChargeRequest;
use App\Contracts\Capabilities\PaymentCheckout;
use App\Contracts\Capabilities\PaymentCheckoutCompletion;
use App\Contracts\Capabilities\PaymentCheckoutHosts;
use App\Contracts\Capabilities\PaymentCheckoutRequest;
use App\Contracts\Capabilities\PaymentCheckoutResult;
use App\Contracts\Capabilities\PaymentInterface;
use App\Contracts\Capabilities\PaymentPeriodRequest;
use App\Contracts\Capabilities\PaymentRefund;
use App\Contracts\Capabilities\PaymentRefundRequest;
use App\Contracts\Capabilities\PaymentReports;
use App\Contracts\Capabilities\PluginFailure;
use App\Contracts\Capabilities\PluginNonsense;
use App\Contracts\Capabilities\PluginTimedOut;
use App\Contracts\Capabilities\WebhookResult;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\PaymentAbility;
use App\Enums\Integrations\PaymentFailureReason;
use App\Enums\Integrations\PaymentOutcome;
use App\Enums\Integrations\PaymentPresentationType;
use App\Services\Integrations\PluginFolders;
use App\Support\Integrations\ManifestSetting;
use App\Support\Integrations\PluginManifest;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use Illuminate\Http\Client\Request;
use Plugins\Square\SquarePlugin;
use Plugins\Square\SquareSdk;
use Plugins\Square\SquareTerms;
use Tests\Support\Integrations\Conformance\PaymentInterfaceConformance;

/**
 * The Square plugin (docs/design.md section 8.2, PAY-64) passes the `paymentInterface` conformance suite
 * against Square's API as its reference documents it: Square's card fields at a checkout completed only as
 * it was begun, a card saved on file under a customer and charged later, refunds in full and in part and
 * never past what is left, a charge found again by the system's own reference when its answer was lost,
 * and its notifications of a charge. Every call that acts carries a key Square takes, made from the
 * system's; an answer that cannot say whether Square acted is thrown, never refused; and no card reaches
 * the system.
 */
final class SquarePluginTest extends PaymentInterfaceConformance
{
    /** The plugin's world, fresh for each test. */
    private SquareHarness $harness;

    /**
     * A fresh world.
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->harness = new SquareHarness;
    }

    /**
     * Its manifest says what the suite is told and fits this server.
     */
    public function test_its_manifest_says_what_the_suite_is_told_and_fits_this_server(): void
    {
        $folder = dirname(__DIR__);
        $manifest = PluginManifest::read((string) file_get_contents($folder.'/manifest.json'), 'Square');

        $this->assertSame(SquarePlugin::class, $manifest->class);
        $this->assertSame($this->abilities(), $manifest->abilities);
        $this->assertSame([PaymentPresentationType::Fields, 'checkout.js'], [$manifest->presents, $manifest->checkoutScript]);
        $this->assertFileExists($folder.'/checkout.js');
        $this->assertNull(PluginFolders::unfit($manifest), 'Its class, its versions and its services fit what the registry hands a plugin.');
        $this->assertTrue(PluginFolders::hasExternalServices($manifest), 'It reaches Square, so it is never switched on on a developer\'s machine.');
        $this->assertSame(['accessToken', 'signatureKey'], array_values(array_map(static fn (ManifestSetting $setting): string => $setting->key, array_filter($manifest->settings, static fn (ManifestSetting $setting): bool => $setting->secret))));
        $this->assertSame(['accessToken', 'applicationId', 'locationId'], array_values(array_map(static fn (ManifestSetting $setting): string => $setting->key, array_filter($manifest->settings, static fn (ManifestSetting $setting): bool => $setting->needed))), 'Its credentials are needed before it is put in use; the API version is the SDK\'s.');
        $this->assertFileExists($folder.'/README.md', 'Its install notes are in its folder.');
        $this->assertNotContains(PaymentReports::class, $manifest->services, 'A plugin answers its reports and is handed no report contract.');
    }

    /**
     * A checkout loads square's form from hosts its manifest names and shows no secret.
     */
    public function test_a_checkout_loads_square_s_form_from_hosts_its_manifest_names_and_shows_no_secret(): void
    {
        $manifest = PluginManifest::read((string) file_get_contents(dirname(__DIR__).'/manifest.json'), 'Square');

        $live = $this->harness->plugin()->createCheckout($this->checkout($this->reference('show'), 2500, true));
        $sandbox = $this->harness->plugin(['sandbox' => true, 'applicationId' => 'sandbox-sq0idb-RecordedApplication01'])->createCheckout($this->checkout($this->reference('show'), 0, true));

        $this->assertInstanceOf(PaymentCheckout::class, $live);
        $this->assertInstanceOf(PaymentCheckout::class, $sandbox);
        $this->assertSame([SquarePlugin::FORM_SCRIPT], $live->presentation->scripts);
        $this->assertSame([SquarePlugin::SANDBOX_FORM_SCRIPT], $sandbox->presentation->scripts);
        $this->assertTrue($live->presentation->hosts->within($manifest->checkoutHosts));
        $this->assertTrue($sandbox->presentation->hosts->within($manifest->checkoutHosts));
        $this->assertNotContains('pci-connect.squareupsandbox.com', $live->presentation->hosts->connectHosts, 'A live checkout allows no host of the sandbox.');
        $this->assertNotNull($live->providerReference);
        $this->assertStringStartsWith('sqco_', $live->providerReference);
        $this->assertSame(['applicationId' => RecordedSquare::APPLICATION_ID, 'locationId' => RecordedSquare::LOCATION, 'amount' => '25.00', 'currency' => 'USD', 'intent' => 'CHARGE_AND_STORE', 'saveMethod' => true, 'checkout' => $live->providerReference], $live->presentation->settings);
        $this->assertSame('STORE', $sandbox->presentation->settings['intent']);
        $this->assertStringNotContainsString(RecordedSquare::TOKEN, (string) json_encode([$live, $sandbox]));
        $this->assertSame([], $this->harness->square->requests(), 'Beginning a checkout asks Square nothing.');
    }

    /**
     * A checkout's id names it as it was begun, so another amount or another saving is not it.
     */
    public function test_a_checkout_s_id_names_it_as_it_was_begun_so_another_amount_or_another_saving_is_not_it(): void
    {
        $plugin = $this->harness->plugin();
        $reference = $this->reference('begun');

        $ids = array_map(static function (array $begun) use ($plugin, $reference): ?string {
            $start = $plugin->createCheckout(new PaymentCheckoutRequest($reference, 'key-'.$reference, new Money($begun[0], 'USD'), $begun[1], 'Dues', 'https://frontend.example.org/back', 'https://frontend.example.org/cancel', 'state-of-the-checkout-0001'));

            return $start instanceof PaymentCheckout ? $start->providerReference : null;
        }, [[2500, false], [2500, false], [2600, false], [2500, true]]);
        $another = $this->harness->plugin(['accessToken' => 'EAAAnotherAccountsAccessToken000000000'])->createCheckout($this->checkout($reference, 2500));

        $this->assertSame($ids[0], $ids[1], 'The same checkout begun again has the same id.');
        $this->assertCount(3, array_unique($ids), 'Another amount or another saving is another checkout.');
        $this->assertInstanceOf(PaymentCheckout::class, $another);
        $this->assertNotSame($ids[0], $another->providerReference, 'Only the account that began it makes its id.');
    }

    /**
     * A checkout completed otherwise than it was begun, or without its id, is refused and takes nothing.
     */
    public function test_a_checkout_completed_otherwise_than_it_was_begun_or_without_its_id_is_refused_and_takes_nothing(): void
    {
        $plugin = $this->harness->plugin();
        $request = $this->checkout($this->reference('otherwise'), 2500);
        $begun = $this->completion($plugin, $request, PaymentOutcome::Succeeded);

        $cheaper = $plugin->completeCheckout(new PaymentCheckoutCompletion($request->referenceId, $request->idempotencyKey, new Money(100, 'USD'), false, 'Dues', $begun->entry, $begun->providerReference));
        $unnamed = $plugin->completeCheckout(new PaymentCheckoutCompletion($request->referenceId, $request->idempotencyKey, $request->amount, false, 'Dues', ['sourceId' => $begun->entry['sourceId']], $begun->providerReference));

        $noId = $plugin->completeCheckout(new PaymentCheckoutCompletion($request->referenceId, $request->idempotencyKey, $request->amount, false, 'Dues', $begun->entry));

        foreach ([$cheaper, $unnamed, $noId] as $refused) {
            $this->assertInstanceOf(Refusal::class, $refused);
            $this->assertSame(RefusalCode::InvalidArgument, $refused->code);
        }
        $this->assertSame([], $this->harness->square->requests(), 'Square is asked nothing for a checkout that is not one begun.');
    }

    /**
     * A charge is found by its reference after the plugin's memory was lost.
     */
    public function test_a_charge_is_found_by_its_reference_after_the_plugin_s_memory_was_lost(): void
    {
        $plugin = $this->harness->plugin();
        $request = $this->checkout($this->reference('forgot'), 1800);
        $made = $plugin->completeCheckout($this->completion($plugin, $request, PaymentOutcome::Succeeded));
        $this->harness->square->registerSale(900, 63);
        $this->harness->loseMemory();

        $found = $this->harness->plugin()->getCharge($request->referenceId);

        $this->assertInstanceOf(PaymentCheckoutResult::class, $made);
        $this->assertInstanceOf(PaymentCharge::class, $found);
        $this->assertSame([$made->charge?->providerReference, PaymentOutcome::Succeeded], [$found->providerReference, $found->outcome]);
        $this->assertCount(1, $this->harness->square->requestsTo('GET', 'payments'), 'It looked through the location\'s payments once.');
    }

    /**
     * A reference longer than square keeps is sent as its digest and the charge is found by it.
     */
    public function test_a_reference_longer_than_square_keeps_is_sent_as_its_digest_and_the_charge_is_found_by_it(): void
    {
        $plugin = $this->harness->plugin();
        $long = $this->checkout('charge-'.str_repeat('x', 50).'-'.PaymentInterfaceConformance::randomPart(random_bytes(8)), 1800);
        $made = $plugin->completeCheckout($this->completion($plugin, $long, PaymentOutcome::Succeeded));
        $this->harness->loseMemory();

        $found = $this->harness->plugin()->getCharge($long->referenceId);
        $sent = $this->harness->square->requestsTo('POST', 'payments')[0]->data()['reference_id'] ?? null;

        $this->assertInstanceOf(PaymentCheckoutResult::class, $made);
        $this->assertSame(PaymentOutcome::Succeeded, $made->charge?->outcome);
        $this->assertSame(SquareTerms::squareReference($long->referenceId), $sent);
        $this->assertSame(SquareTerms::REFERENCE_MAX_LENGTH, strlen((string) $sent));
        $this->assertInstanceOf(PaymentCharge::class, $found);
        $this->assertSame([$long->referenceId, $made->charge->providerReference], [$found->referenceId, $found->providerReference]);
    }

    /**
     * An amount on the payment form is written with as many decimals as its currency has.
     */
    public function test_an_amount_on_the_payment_form_is_written_with_as_many_decimals_as_its_currency_has(): void
    {
        $written = array_map(static fn (array $amount): string => SquareTerms::amountText(new Money(...$amount)), [[2500, 'USD'], [7, 'EUR'], [2500, 'JPY'], [12345, 'KWD'], [5, 'BHD'], [10000, 'CLF']]);

        $this->assertSame(['25.00', '0.07', '2500', '12.345', '0.005', '1.0000'], $written);
    }

    /**
     * A token square says was used is refused as the entry and is no failed charge.
     */
    public function test_a_token_square_says_was_used_is_refused_as_the_entry_and_is_no_failed_charge(): void
    {
        $plugin = $this->harness->plugin();
        $token = 'cnon:ok-'.bin2hex(random_bytes(4));
        $first = $this->checkout($this->reference('first'), 1200);
        $second = $this->checkout($this->reference('second'), 1200);
        $plugin->completeCheckout($this->completion($plugin, $first, PaymentOutcome::Succeeded, null, ['sourceId' => $token]));

        $again = $plugin->completeCheckout($this->completion($plugin, $second, PaymentOutcome::Succeeded, null, ['sourceId' => $token]));

        $this->assertInstanceOf(Refusal::class, $again);
        $this->assertSame(RefusalCode::InvalidArgument, $again->code);
        $this->assertSame(0, $this->timesTaken($second->referenceId));
    }

    /**
     * An entry without a token is refused before square is asked.
     */
    public function test_an_entry_without_a_token_is_refused_before_square_is_asked(): void
    {
        $plugin = $this->harness->plugin();
        $request = $this->checkout($this->reference('bare'), 1200);
        $begun = $this->completion($plugin, $request, PaymentOutcome::Succeeded);

        $bare = $plugin->completeCheckout(new PaymentCheckoutCompletion($request->referenceId, $request->idempotencyKey, $request->amount, false, 'Dues', ['checkout' => $begun->entry['checkout'], 'note' => 'nothing'], $begun->providerReference));

        $this->assertInstanceOf(Refusal::class, $bare);
        $this->assertSame(RefusalCode::InvalidArgument, $bare->code);
        $this->assertSame([], $this->harness->square->requests());
    }

    /**
     * Every call that acts carries a key square takes made the same for a repeat.
     */
    public function test_every_call_that_acts_carries_a_key_square_takes_made_the_same_for_a_repeat(): void
    {
        $plugin = $this->harness->plugin();
        $request = $this->checkout($this->reference('keys'), 1500, true);
        $completion = $this->completion($plugin, $request, PaymentOutcome::Succeeded);

        $plugin->completeCheckout($completion);
        $plugin->completeCheckout($completion);

        $posts = array_values(array_filter($this->harness->square->requests(), static fn (Request $request): bool => $request->method() === 'POST'));
        $keys = array_map(static fn (Request $request): string => (string) ($request->data()['idempotency_key'] ?? ''), $posts);
        $this->assertCount(6, $posts, 'A payment, a customer and a card, each asked twice.');
        $this->assertSame(['/v2/payments', '/v2/customers', '/v2/cards'], array_map(static fn (Request $request): string => (string) parse_url($request->url(), PHP_URL_PATH), array_slice($posts, 0, 3)), 'The token is charged first, and the card kept after.');
        foreach ($keys as $key) {
            $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{1,45}$/', $key);
        }
        $this->assertSame(array_slice($keys, 0, 3), array_slice($keys, 3), 'The repeat is asked under the same keys.');
        $this->assertCount(3, array_unique($keys), 'Each step has a key of its own.');
        $this->assertSame([$request->referenceId, RecordedSquare::LOCATION, true, null], [$posts[0]->data()['reference_id'] ?? null, $posts[0]->data()['location_id'] ?? null, $posts[0]->data()['autocomplete'] ?? null, $posts[0]->data()['customer_id'] ?? null], 'A token is charged with no customer.');
        foreach ($this->harness->square->requests() as $sent) {
            $this->assertSame([SquareSdk::apiVersion()], $sent->header('Square-Version'), 'Every call names the API version of Square\'s SDK.');
        }
    }

    /**
     * A saved card is charged with its customer and once taken off file fails for good.
     */
    public function test_a_saved_card_is_charged_with_its_customer_and_once_taken_off_file_fails_for_good(): void
    {
        $plugin = $this->harness->plugin();
        $request = $this->checkout($this->reference('card'), 0, true);
        $saved = $plugin->completeCheckout($this->completion($plugin, $request, PaymentOutcome::Succeeded));
        $this->assertInstanceOf(PaymentCheckoutResult::class, $saved);
        $this->assertNotNull($saved->savedMethod);
        [$customer, $card] = explode('|', $saved->savedMethod->token);

        $charge = $plugin->chargePaymentMethod(new PaymentChargeRequest($this->reference('renewal'), $this->reference('key-renewal'), $saved->savedMethod->token, new Money(4500, 'USD'), 'Renewal'));
        $removed = $plugin->deletePaymentMethod($saved->savedMethod->token);
        $afterReference = $this->reference('after');
        $after = $plugin->chargePaymentMethod(new PaymentChargeRequest($afterReference, $this->reference('key-after'), $saved->savedMethod->token, new Money(4500, 'USD'), 'Renewal'));

        $this->assertSame(['Visa', '1111', 11], [$saved->savedMethod->brand, $saved->savedMethod->lastFour, $saved->savedMethod->expiryMonth]);
        $this->assertInstanceOf(PaymentCharge::class, $charge);
        $this->assertSame(PaymentOutcome::Succeeded, $charge->outcome);
        $payment = $this->harness->square->requestsTo('POST', 'payments')[0]->data();
        $this->assertSame([$card, $customer], [$payment['source_id'] ?? null, $payment['customer_id'] ?? null]);
        $this->assertTrue($removed);
        $this->assertFalse($this->harness->square->cards[$card]['enabled']);
        $this->assertInstanceOf(PaymentCharge::class, $after);
        $this->assertSame([PaymentOutcome::Failed, PaymentFailureReason::NeverWorks], [$after->outcome, $after->failureReason], 'A card taken off file is charged no more, and fails for good.');
        $read = $plugin->getCharge($afterReference);
        $this->assertInstanceOf(PaymentCharge::class, $read);
        $this->assertSame([PaymentOutcome::Failed, PaymentFailureReason::NeverWorks], [$read->outcome, $read->failureReason], 'The failure is kept under its reference.');
    }

    /**
     * A token this plugin did not give fails for good without asking square.
     */
    public function test_a_token_this_plugin_did_not_give_fails_for_good_without_asking_square(): void
    {
        $plugin = $this->harness->plugin();
        $request = new PaymentChargeRequest($this->reference('foreign'), $this->reference('key-foreign'), 'pm_another_company_s_token', new Money(4500, 'USD'), 'Renewal');

        $charge = $plugin->chargePaymentMethod($request);
        $again = $plugin->chargePaymentMethod($request);
        $read = $plugin->getCharge($request->referenceId);

        foreach ([$charge, $again, $read] as $result) {
            $this->assertInstanceOf(PaymentCharge::class, $result);
            $this->assertSame([$request->referenceId, PaymentOutcome::Failed, PaymentFailureReason::NeverWorks, null], [$result->referenceId, $result->outcome, $result->failureReason, $result->providerReference]);
        }
        $this->assertSame(['GET'], array_values(array_unique(array_map(static fn (Request $sent): string => $sent->method(), $this->harness->square->requests()))), 'Square is asked to charge nothing, and the read asks Square before it answers the failure it remembers.');
    }

    /**
     * A refund of a payment square does not have is not found.
     */
    public function test_a_refund_of_a_payment_square_does_not_have_is_not_found(): void
    {
        $reference = $this->reference('refund');
        $refund = $this->harness->plugin()->refund(new PaymentRefundRequest($reference, 'key-'.$reference, $this->reference('charge'), 'PAYNOSUCHPAYMENT', new Money(500, 'USD'), new Money(500, 'USD')));

        $this->assertInstanceOf(Refusal::class, $refund);
        $this->assertSame(RefusalCode::NotFound, $refund->code);
    }

    /**
     * A pending refund asked again is answered as square now has it.
     */
    public function test_a_pending_refund_asked_again_is_answered_as_square_now_has_it(): void
    {
        $plugin = $this->harness->plugin();
        $made = $plugin->completeCheckout($this->completion($plugin, $this->checkout($this->reference('settles'), 1800), PaymentOutcome::Succeeded, null, $this->refundsEnd(PaymentOutcome::Pending, null)));
        $this->assertInstanceOf(PaymentCheckoutResult::class, $made);
        $this->assertNotNull($made->charge?->providerReference);
        $reference = $this->reference('refund-settles');
        $request = new PaymentRefundRequest($reference, 'key-'.$reference, $made->charge->referenceId, $made->charge->providerReference, new Money(1800, 'USD'), new Money(1800, 'USD'));

        $first = $plugin->refund($request);
        $this->assertInstanceOf(PaymentRefund::class, $first);
        $this->assertNotNull($first->providerReference);
        $this->harness->clock->advance(600);
        $this->harness->square->settleRefund($first->providerReference, 'COMPLETED');
        $again = $plugin->refund($request);

        $this->assertSame(PaymentOutcome::Pending, $first->outcome);
        $this->assertInstanceOf(PaymentRefund::class, $again);
        $this->assertSame([PaymentOutcome::Succeeded, $first->providerReference, $reference], [$again->outcome, $again->providerReference, $again->referenceId]);
        $this->assertSame(1, $this->timesGivenBack($reference));
    }

    /**
     * An answer that cannot say whether square acted is thrown for a call that acts and refused for a read.
     */
    public function test_an_answer_that_cannot_say_whether_square_acted_is_thrown_for_a_call_that_acts_and_refused_for_a_read(): void
    {
        $plugin = $this->harness->plugin();
        $made = $plugin->completeCheckout($this->completion($plugin, $this->checkout($this->reference('refunded-unknown'), 1800), PaymentOutcome::Succeeded));
        $this->assertInstanceOf(PaymentCheckoutResult::class, $made);
        $this->assertNotNull($made->charge?->providerReference);
        $request = new PaymentChargeRequest($this->reference('unknown'), $this->reference('key-unknown'), 'CUSTKNOWN|ccof:KNOWN', new Money(100, 'USD'), 'Dues');
        $refundReference = $this->reference('refund-unknown');
        $this->harness->square->failingOn = ['POST refunds'];
        $thrown = [];
        try {
            $plugin->refund(new PaymentRefundRequest($refundReference, 'key-'.$refundReference, $made->charge->referenceId, $made->charge->providerReference, new Money(100, 'USD'), new Money(1800, 'USD')));
        } catch (PluginFailure $failure) {
            $thrown['refund'] = $failure->getMessage();
        }
        $this->harness->square->failing = true;

        $read = $plugin->getCharge($request->referenceId);
        foreach ([
            'charge' => static fn (): mixed => $plugin->chargePaymentMethod($request),
            'remove' => static fn (): mixed => $plugin->deletePaymentMethod('CUSTKNOWN|ccof:KNOWN'),
        ] as $call => $act) {
            try {
                $act();
            } catch (PluginFailure $failure) {
                $thrown[$call] = $failure->getMessage();
            }
        }

        $this->assertInstanceOf(Refusal::class, $read);
        $this->assertSame(RefusalCode::Unavailable, $read->code, 'A read that cannot be answered did nothing.');
        $this->assertSame(['refund', 'charge', 'remove'], array_keys($thrown), 'A call that acts is never answered as not done when Square may have acted.');
        $this->assertStringNotContainsString(RecordedSquare::TOKEN, implode(' ', $thrown));
        $this->assertStringNotContainsString('INTERNAL_SERVER_ERROR', implode(' ', $thrown), 'Nothing of Square\'s body is carried.');
    }

    /**
     * Settings that are not complete and square over its limit are unavailable.
     */
    public function test_settings_that_are_not_complete_and_square_over_its_limit_are_unavailable(): void
    {
        $request = new PaymentChargeRequest($this->reference('unset'), $this->reference('key-unset'), 'CUST1|ccof:1', new Money(100, 'USD'), 'Dues');

        $unset = $this->harness->plugin(['accessToken' => null])->chargePaymentMethod($request);
        $mixed = $this->harness->plugin(['sandbox' => true])->chargePaymentMethod($request);
        $this->assertSame([], $this->harness->square->requests(), 'Nothing is asked with settings that are not complete.');
        $this->harness->square->overLimit = true;
        $limited = $this->harness->plugin()->chargePaymentMethod($request);
        $test = $this->harness->plugin(['locationId' => null])->selfTest();

        $this->assertInstanceOf(Refusal::class, $unset);
        $this->assertInstanceOf(Refusal::class, $mixed);
        $this->assertInstanceOf(Refusal::class, $limited);
        $this->assertSame([RefusalCode::Unavailable, RefusalCode::Unavailable, RefusalCode::Unavailable], [$unset->code, $mixed->code, $limited->code]);
        $this->assertSame(['accessToken', 'sandbox'], [array_key_first($unset->fields), array_key_first($mixed->fields)]);
        $this->assertStringNotContainsString(RecordedSquare::TOKEN, $unset->message.$unset->devMessage.$limited->message);
        $this->assertFalse($test->passed);
    }

    /**
     * Its own test names the location it reaches.
     */
    public function test_its_own_test_names_the_location_it_reaches(): void
    {
        $outcome = $this->harness->plugin()->selfTest();
        $refused = $this->harness->plugin(['accessToken' => 'EAAAnotTheAccountsTokenAtAll0000000'])->selfTest();

        $this->assertTrue($outcome->passed, $outcome->detail);
        $this->assertStringContainsString('Online', $outcome->detail);
        $this->assertFalse($refused->passed);
        $this->assertStringContainsString('UNAUTHORIZED', $refused->detail);
        $this->assertSame(['https://connect.squareup.com/v2/locations/'.RecordedSquare::LOCATION], array_map(static fn (Request $request): string => $request->url(), array_slice($this->harness->square->requests(), 0, 1)));
    }

    /**
     * A decline answered with its errors alone is a failed charge with its reason.
     */
    public function test_a_decline_answered_with_its_errors_alone_is_a_failed_charge_with_its_reason(): void
    {
        $plugin = $this->harness->plugin();
        $request = $this->checkout($this->reference('bare-decline'), 1800);
        $this->harness->square->declinesBare = true;

        $outcome = $plugin->completeCheckout($this->completion($plugin, $request, PaymentOutcome::Failed, PaymentFailureReason::PayerMustAct));

        $this->assertInstanceOf(PaymentCheckoutResult::class, $outcome);
        $this->assertSame([PaymentOutcome::Failed, PaymentFailureReason::PayerMustAct, null, 'CVV_FAILURE'], [$outcome->charge?->outcome, $outcome->charge?->failureReason, $outcome->charge?->providerReference, $outcome->charge?->detail]);
    }

    /**
     * A key used again another way answers the charge the key made after a success and after a decline.
     */
    public function test_a_key_used_again_another_way_answers_the_charge_the_key_made_after_a_success_and_after_a_decline(): void
    {
        $plugin = $this->harness->plugin();
        $answers = [];
        foreach (['succeeded' => PaymentOutcome::Succeeded, 'declined' => PaymentOutcome::Failed] as $case => $outcome) {
            $request = $this->checkout($this->reference('reused-'.$case), 1800);
            $first = $plugin->completeCheckout($this->completion($plugin, $request, $outcome, $outcome === PaymentOutcome::Failed ? PaymentFailureReason::TryAgainLater : null));
            $this->harness->loseMemory();
            $again = $this->harness->plugin()->completeCheckout($this->completion($plugin, $request, PaymentOutcome::Succeeded));
            $this->assertInstanceOf(PaymentCheckoutResult::class, $first);
            $this->assertInstanceOf(PaymentCheckoutResult::class, $again, 'The key was used for this charge, so the answer is what it made.');
            $answers[$case] = [$first->charge?->outcome, $again->charge?->outcome, $again->charge?->providerReference === $first->charge?->providerReference || $first->charge?->providerReference === null];
            $this->assertSame($outcome === PaymentOutcome::Succeeded ? 1 : 0, $this->timesTaken($request->referenceId), 'Nothing more is taken under the key.');
        }

        $this->assertSame(['succeeded' => [PaymentOutcome::Succeeded, PaymentOutcome::Succeeded, true], 'declined' => [PaymentOutcome::Failed, PaymentOutcome::Failed, true]], $answers);
    }

    /**
     * A payment or a refund Square took and answered with a 2xx carrying none is thrown as not known.
     */
    public function test_a_payment_or_a_refund_square_took_and_answered_with_a_2xx_carrying_none_is_thrown_as_not_known(): void
    {
        $plugin = $this->harness->plugin();
        $made = $plugin->completeCheckout($this->completion($plugin, $this->checkout($this->reference('given-back'), 1800), PaymentOutcome::Succeeded));
        $this->assertInstanceOf(PaymentCheckoutResult::class, $made);
        $this->assertNotNull($made->charge?->providerReference);
        $charge = $this->checkout($this->reference('bare-payment'), 1800);
        $completion = $this->completion($plugin, $charge, PaymentOutcome::Succeeded);
        $refundReference = $this->reference('bare-refund');
        $thrown = [];

        $this->harness->square->answersBare = ['POST payments'];
        try {
            $plugin->completeCheckout($completion);
        } catch (PluginNonsense) {
            $thrown[] = 'payment';
        }
        $this->harness->square->answersBare = ['POST refunds'];
        try {
            $plugin->refund(new PaymentRefundRequest($refundReference, 'key-'.$refundReference, $made->charge->referenceId, $made->charge->providerReference, new Money(500, 'USD'), new Money(1800, 'USD')));
        } catch (PluginNonsense) {
            $thrown[] = 'refund';
        }

        $this->assertSame(['payment', 'refund'], $thrown, 'Square took the call, so money may have moved: never answered as nothing done.');
        $this->assertSame([1, 1], [$this->timesTaken($charge->referenceId), $this->timesGivenBack($refundReference)]);
    }

    /**
     * A token square says was used after it forgot its key answers the charge the lost answer made.
     */
    public function test_a_token_square_says_was_used_after_it_forgot_its_key_answers_the_charge_the_lost_answer_made(): void
    {
        $plugin = $this->harness->plugin();
        $request = $this->checkout($this->reference('forgotten-key'), 1800);
        $completion = $this->completion($plugin, $request, PaymentOutcome::Succeeded);
        $this->harness->square->losesNext = ['POST payments'];
        try {
            $plugin->completeCheckout($completion);
            $this->fail('A payment whose answer was lost is never answered.');
        } catch (PluginTimedOut) {
        }
        $this->harness->square->forgetKeys();
        $this->harness->loseMemory();

        $again = $this->harness->plugin()->completeCheckout($completion);

        $this->assertInstanceOf(PaymentCheckoutResult::class, $again, 'The payer is not told to enter the card again while a payment stands under the reference.');
        $this->assertSame([PaymentOutcome::Succeeded, $request->referenceId], [$again->charge?->outcome, $again->charge?->referenceId]);
        $this->assertSame(1, $this->timesTaken($request->referenceId));
    }

    /**
     * A refund is made only of a payment of its own that carries the charge's reference.
     */
    public function test_a_refund_is_made_only_of_a_payment_of_its_own_that_carries_the_charge_s_reference(): void
    {
        $plugin = $this->harness->plugin();
        $sale = $this->harness->square->registerSale(2000, 140);
        $made = $plugin->completeCheckout($this->completion($plugin, $this->checkout($this->reference('own'), 1800), PaymentOutcome::Succeeded));
        $this->assertInstanceOf(PaymentCheckoutResult::class, $made);
        $this->assertNotNull($made->charge?->providerReference);
        $refunds = [];
        foreach (['the register sale' => [$this->reference('charge-of-nobody'), $sale], 'another charge' => [$this->reference('another-charge'), $made->charge->providerReference]] as $case => [$chargeReference, $paymentId]) {
            $reference = $this->reference('refund');
            $refunds[$case] = $plugin->refund(new PaymentRefundRequest($reference, 'key-'.$reference, $chargeReference, $paymentId, new Money(500, 'USD'), new Money(1800, 'USD')));
        }

        foreach ($refunds as $case => $refund) {
            $this->assertInstanceOf(Refusal::class, $refund, "A refund named for {$case} is refused.");
            $this->assertSame(RefusalCode::NotFound, $refund->code);
        }
        $this->assertSame([], $this->harness->square->requestsTo('POST', 'refunds'), 'Square is asked to give back nothing.');
    }

    /**
     * A refund square will never make fails for good.
     */
    public function test_a_refund_square_will_never_make_fails_for_good(): void
    {
        $plugin = $this->harness->plugin();
        $made = $plugin->completeCheckout($this->completion($plugin, $this->checkout($this->reference('too-old'), 1800), PaymentOutcome::Succeeded, null, ['sourceId' => 'cnon:refunds_notRefundable-'.bin2hex(random_bytes(6))]));
        $this->assertInstanceOf(PaymentCheckoutResult::class, $made);
        $this->assertNotNull($made->charge?->providerReference);
        $reference = $this->reference('refund-too-old');

        $refund = $plugin->refund(new PaymentRefundRequest($reference, 'key-'.$reference, $made->charge->referenceId, $made->charge->providerReference, new Money(500, 'USD'), new Money(1800, 'USD')));

        $this->assertInstanceOf(PaymentRefund::class, $refund);
        $this->assertSame([PaymentOutcome::Failed, PaymentFailureReason::NeverWorks], [$refund->outcome, $refund->failureReason]);
    }

    /**
     * A declined save and pay makes no customer and a card taken off file takes its customer with it.
     */
    public function test_a_declined_save_and_pay_makes_no_customer_and_a_card_taken_off_file_takes_its_customer_with_it(): void
    {
        $plugin = $this->harness->plugin();
        $declined = $plugin->completeCheckout($this->completion($plugin, $this->checkout($this->reference('declined-save'), 1800, true), PaymentOutcome::Failed, PaymentFailureReason::TryAgainLater));
        $this->assertSame([], $this->harness->square->requestsTo('POST', 'customers'), 'A charge that failed keeps no card, so no customer is made.');
        $saveOnly = $plugin->completeCheckout($this->completion($plugin, $this->checkout($this->reference('declined-keep'), 0, true), PaymentOutcome::Failed, PaymentFailureReason::NeverWorks));
        $saved = $plugin->completeCheckout($this->completion($plugin, $this->checkout($this->reference('kept'), 1800, true), PaymentOutcome::Succeeded));
        $this->assertInstanceOf(PaymentCheckoutResult::class, $saved);
        $this->assertNotNull($saved->savedMethod);

        $removed = $plugin->deletePaymentMethod($saved->savedMethod->token);

        $this->assertInstanceOf(PaymentCheckoutResult::class, $declined);
        $this->assertSame(PaymentOutcome::Failed, $declined->charge?->outcome);
        $this->assertInstanceOf(PaymentCheckoutResult::class, $saveOnly);
        $this->assertNull($saveOnly->savedMethod);
        $this->assertTrue($removed);
        $this->assertSame([], $this->harness->square->customers, 'The customer of a card Square would not save, and of one taken off file, is deleted.');
        $this->assertCount(2, $this->harness->square->requestsTo('POST', 'customers'));
    }

    /**
     * A charge taken whose card cannot then be kept is answered taken with no method and a warning.
     */
    public function test_a_charge_taken_whose_card_cannot_then_be_kept_is_answered_taken_with_no_method_and_a_warning(): void
    {
        $answers = [];
        foreach (['POST cards', 'POST customers'] as $endpoint) {
            $harness = $this->harness = new SquareHarness;
            $plugin = $harness->plugin();
            $request = $this->checkout($this->reference('kept-not'), 1800, true);
            $harness->square->failingOn = [$endpoint];

            $outcome = $plugin->completeCheckout($this->completion($plugin, $request, PaymentOutcome::Succeeded));

            $this->assertInstanceOf(PaymentCheckoutResult::class, $outcome, "Square failing on {$endpoint} alone leaves the charge as taken.");
            $answers[$endpoint] = [$outcome->charge?->outcome, $outcome->savedMethod, $harness->square->timesTaken($request->referenceId), $harness->square->customers];
            $this->assertSame(['Square took the charge and its card could not be kept on file, so no method is saved.'], $harness->log->messages('warning'));
            $this->assertStringNotContainsString(RecordedSquare::TOKEN, (string) json_encode($harness->log->entries()));
        }

        $this->assertSame(['POST cards' => [PaymentOutcome::Succeeded, null, 1, []], 'POST customers' => [PaymentOutcome::Succeeded, null, 1, []]], $answers);
    }

    /**
     * A failure remembered under a reference gives way to the charge square holds under it.
     */
    public function test_a_failure_remembered_under_a_reference_gives_way_to_the_charge_square_holds_under_it(): void
    {
        $plugin = $this->harness->plugin();
        $first = $plugin->completeCheckout($this->completion($plugin, $this->checkout($this->reference('first-card'), 0, true), PaymentOutcome::Succeeded));
        $second = $plugin->completeCheckout($this->completion($plugin, $this->checkout($this->reference('second-card'), 0, true), PaymentOutcome::Succeeded));
        $this->assertInstanceOf(PaymentCheckoutResult::class, $first);
        $this->assertInstanceOf(PaymentCheckoutResult::class, $second);
        $this->assertNotNull($first->savedMethod);
        $this->assertNotNull($second->savedMethod);
        $plugin->deletePaymentMethod($first->savedMethod->token);
        $reference = $this->reference('renewal');
        $failed = $plugin->chargePaymentMethod(new PaymentChargeRequest($reference, $this->reference('key-first'), $first->savedMethod->token, new Money(4500, 'USD'), 'Renewal'));
        $this->harness->square->losesNext = ['POST payments'];
        try {
            $plugin->chargePaymentMethod(new PaymentChargeRequest($reference, $this->reference('key-second'), $second->savedMethod->token, new Money(4500, 'USD'), 'Renewal'));
            $this->fail('A payment whose answer was lost is never answered.');
        } catch (PluginTimedOut) {
        }

        $read = $plugin->getCharge($reference);

        $this->assertInstanceOf(PaymentCharge::class, $failed);
        $this->assertSame(PaymentOutcome::Failed, $failed->outcome);
        $this->assertInstanceOf(PaymentCharge::class, $read);
        $this->assertSame(PaymentOutcome::Succeeded, $read->outcome, 'Square is asked first, and holds the charge made after the failure.');
    }

    /**
     * A charge made months ago is found by its reference after its id was forgotten.
     */
    public function test_a_charge_made_months_ago_is_found_by_its_reference_after_its_id_was_forgotten(): void
    {
        $plugin = $this->harness->plugin();
        $request = $this->checkout($this->reference('months-ago'), 1800);
        $made = $plugin->completeCheckout($this->completion($plugin, $request, PaymentOutcome::Succeeded));
        $this->harness->clock->advance(200 * 86_400);
        $this->harness->loseMemory();

        $found = $this->harness->plugin()->getCharge($request->referenceId);

        $this->assertInstanceOf(PaymentCheckoutResult::class, $made);
        $this->assertInstanceOf(PaymentCharge::class, $found);
        $this->assertSame($made->charge?->providerReference, $found->providerReference);
    }

    /**
     * A stored api version is never read and every call names the version of square s sdk.
     */
    public function test_a_stored_api_version_is_never_read_and_every_call_names_the_version_of_square_s_sdk(): void
    {
        $manifest = PluginManifest::read((string) file_get_contents(dirname(__DIR__).'/manifest.json'), 'Square');
        $plugin = $this->harness->plugin(['squareVersion' => '1111-11-11']);

        $test = $plugin->selfTest();
        $made = $plugin->completeCheckout($this->completion($plugin, $this->checkout($this->reference('stored-version'), 1200), PaymentOutcome::Succeeded));
        $read = $plugin->listExternalPayments(new PaymentPeriodRequest(new \DateTimeImmutable('@'.(SquareHarness::START - 3600)), new \DateTimeImmutable('@'.SquareHarness::START)));

        $this->assertNull($manifest->setting('squareVersion'), 'The manifest declares no API version, and the core hands a plugin only the settings its manifest declares, so a value stored under it from before is left in place and never handed over.');
        $this->assertTrue($test->passed, $test->detail);
        $this->assertInstanceOf(PaymentCheckoutResult::class, $made);
        $this->assertNotInstanceOf(Refusal::class, $read);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', SquareSdk::apiVersion(), 'The SDK names a version of the form Square gives one.');
        $sent = $this->harness->square->requests();
        $this->assertNotSame([], $sent);
        foreach ($sent as $request) {
            $this->assertSame([SquareSdk::apiVersion()], $request->header('Square-Version'), 'Every call, the reads among them, names the version of the SDK, and none the value stored.');
        }
    }

    /**
     * Its manifest states the full authority of its token and the style and font hosts its form loads.
     */
    public function test_its_manifest_states_the_full_authority_of_its_token_and_the_style_and_font_hosts_its_form_loads(): void
    {
        $manifest = PluginManifest::read((string) file_get_contents(dirname(__DIR__).'/manifest.json'), 'Square');
        $start = $this->harness->plugin()->createCheckout($this->checkout($this->reference('styled'), 2500));
        $this->assertInstanceOf(PaymentCheckout::class, $start);

        $this->assertStringStartsWith('Full authority over the seller\'s whole Square account.', (string) $manifest->leastAuthority);
        $this->assertSame(['web.squarecdn.com', 'sandbox.web.squarecdn.com'], $manifest->checkoutHosts->styleHosts);
        $this->assertSame(['square-fonts-production-f.squarecdn.com', 'd1g145x70srn7h.cloudfront.net', 'cash-f.squarecdn.com'], $manifest->checkoutHosts->fontHosts);
        $this->assertSame(['web.squarecdn.com'], $start->presentation->hosts->styleHosts);
        $this->assertTrue($start->presentation->hosts->within($manifest->checkoutHosts));
        $sandbox = $this->harness->plugin(['sandbox' => true, 'applicationId' => 'sandbox-sq0idb-RecordedApplication01'])->createCheckout($this->checkout($this->reference('styled-sandbox'), 2500));
        $this->assertInstanceOf(PaymentCheckout::class, $sandbox);
        $fonts = ['square-fonts-production-f.squarecdn.com', 'd1g145x70srn7h.cloudfront.net', 'cash-f.squarecdn.com'];
        foreach (['web.squarecdn.com' => [$start, 'pci-connect.squareup.com'], 'sandbox.web.squarecdn.com' => [$sandbox, 'pci-connect.squareupsandbox.com']] as $form => [$begun, $pci]) {
            $hosts = $begun->presentation->hosts;
            $this->assertSame(
                [[$form], [$form], [$form, $pci, 'o160250.ingest.sentry.io'], [$form], [$form], $fonts],
                [$hosts->scriptHosts, $hosts->frameHosts, $hosts->connectHosts, $hosts->imageHosts, $hosts->styleHosts, $hosts->fontHosts],
                'Each host Square\'s guide to a page\'s policy lists, under its own directive, with the pictures and the typeface its fields were seen to load.',
            );
            $this->assertTrue($hosts->within($manifest->checkoutHosts));
        }
        $this->assertFalse((new PaymentCheckoutHosts(fontHosts: ['fonts.elsewhere.example']))->within($manifest->checkoutHosts), 'A font host the manifest does not name is never allowed.');
    }

    /**
     * A part refund whose answer was lost, repeated once square forgot its key, gives back once.
     */
    public function test_a_part_refund_whose_answer_was_lost_repeated_once_square_forgot_its_key_gives_back_once(): void
    {
        $plugin = $this->harness->plugin();
        $made = $plugin->completeCheckout($this->completion($plugin, $this->checkout($this->reference('part-refunded'), 1800), PaymentOutcome::Succeeded));
        $this->assertInstanceOf(PaymentCheckoutResult::class, $made);
        $this->assertNotNull($made->charge?->providerReference);
        $reference = $this->reference('part-refund');
        $request = new PaymentRefundRequest($reference, 'key-'.$reference, $made->charge->referenceId, $made->charge->providerReference, new Money(500, 'USD'), new Money(1800, 'USD'));
        $this->harness->square->losesNext = ['POST refunds'];
        try {
            $plugin->refund($request);
            $this->fail('A refund whose answer was lost is never answered.');
        } catch (PluginTimedOut) {
        }
        $this->harness->square->forgetKeys();
        $this->harness->loseMemory();

        $again = $this->harness->plugin()->refund($request);

        $this->assertInstanceOf(PaymentRefund::class, $again);
        $this->assertSame([PaymentOutcome::Succeeded, $reference, 500], [$again->outcome, $again->referenceId, $again->amount->amount]);
        $this->assertSame(1, $this->timesGivenBack($reference), 'Square gave back once, though it no longer kept the key.');
        $this->assertCount(1 + SquareSdk::RETRIES, $this->harness->square->requestsTo('POST', 'refunds'), 'The lost refund was tried and retried under one key, as the SDK retries; on the repeat the refund the payment lists is the answer, and Square is not asked again.');
    }

    /**
     * A refund of a payment square shows with no payment in it is unavailable and asks for nothing.
     */
    public function test_a_refund_of_a_payment_square_shows_with_no_payment_in_it_is_unavailable_and_asks_for_nothing(): void
    {
        $plugin = $this->harness->plugin();
        $made = $plugin->completeCheckout($this->completion($plugin, $this->checkout($this->reference('shown-empty'), 1800), PaymentOutcome::Succeeded));
        $this->assertInstanceOf(PaymentCheckoutResult::class, $made);
        $this->assertNotNull($made->charge?->providerReference);
        $reference = $this->reference('refund-shown-empty');
        $this->harness->square->answersBare = ['GET payments/'.$made->charge->providerReference];

        $refund = $plugin->refund(new PaymentRefundRequest($reference, 'key-'.$reference, $made->charge->referenceId, $made->charge->providerReference, new Money(500, 'USD'), new Money(1800, 'USD')));

        $this->assertInstanceOf(Refusal::class, $refund, 'An empty read says nothing of whether the payment is there, so it is never answered as not found.');
        $this->assertSame(RefusalCode::Unavailable, $refund->code);
        $this->assertSame([], $this->harness->square->requestsTo('POST', 'refunds'));
    }

    /**
     * A lost charge is found on a later page of the payments made while it was sent.
     */
    public function test_a_lost_charge_is_found_on_a_later_page_of_the_payments_made_while_it_was_sent(): void
    {
        $plugin = $this->harness->plugin();
        $this->harness->square->busy(150);
        $request = $this->checkout($this->reference('busy-found'), 1800);
        $completion = $this->completion($plugin, $request, PaymentOutcome::Succeeded);
        $this->harness->square->losesNext = ['POST payments'];
        try {
            $plugin->completeCheckout($completion);
            $this->fail('A payment whose answer was lost is never answered.');
        } catch (PluginTimedOut) {
        }
        $this->harness->square->busy(30);
        $this->harness->loseMemory();

        $found = $this->harness->plugin()->getCharge($request->referenceId);
        $lists = $this->harness->square->requestsTo('GET', 'payments');

        $this->assertInstanceOf(PaymentCharge::class, $found);
        $this->assertSame(PaymentOutcome::Succeeded, $found->outcome);
        $this->assertCount(2, $lists, 'It read on past the first page.');
        $this->assertSame('ASC', self::queryOf($lists[0])['sort_order'] ?? null, 'It reads forward from the moment it first sent the charge.');
    }

    /**
     * A charge that never reached a busy location is answered as none once the stretch it was sent in is read whole.
     */
    public function test_a_charge_that_never_reached_a_busy_location_is_answered_as_none_once_the_stretch_it_was_sent_in_is_read_whole(): void
    {
        $plugin = $this->harness->plugin();
        $this->harness->square->busy(2100);
        $this->harness->clock->advance(7200);
        $request = new PaymentChargeRequest($this->reference('never-reached'), $this->reference('key-never-reached'), 'CUSTNONE|ccof:NONE', new Money(4500, 'USD'), 'Renewal');
        $this->harness->square->failingOn = ['POST payments'];
        try {
            $plugin->chargePaymentMethod($request);
            $this->fail('An answer that cannot say whether Square acted is never answered.');
        } catch (PluginFailure) {
        }
        $this->harness->square->failingOn = [];
        $this->harness->square->busy(150);

        $none = $this->harness->plugin()->getCharge($request->referenceId);
        $readForNone = count($this->harness->square->requestsTo('GET', 'payments'));
        $unsent = $this->harness->plugin()->getCharge($this->reference('never-sent-here'));

        $this->assertNull($none, 'More payments than one look reads were made in the year, and none in the stretch it was sent in carries it.');
        $this->assertSame(2, $readForNone, 'The stretch it was sent in is two pages, read whole.');
        $this->assertInstanceOf(Refusal::class, $unsent, 'A reference with no sending kept is looked for over the year, as more than one look reads.');
        $this->assertSame(RefusalCode::Unavailable, $unsent->code);
    }

    /**
     * A charge made more than a year ago is found by its reference after its id was forgotten.
     */
    public function test_a_charge_made_more_than_a_year_ago_is_found_by_its_reference_after_its_id_was_forgotten(): void
    {
        $plugin = $this->harness->plugin();
        $request = $this->checkout($this->reference('year-ago'), 1800);
        $made = $plugin->completeCheckout($this->completion($plugin, $request, PaymentOutcome::Succeeded));
        $this->harness->clock->advance(400 * 86_400);
        $this->harness->loseMemory();

        $found = $this->harness->plugin()->getCharge($request->referenceId);

        $this->assertInstanceOf(PaymentCheckoutResult::class, $made);
        $this->assertInstanceOf(PaymentCharge::class, $found, 'A charge of any age is looked for in the stretch it was sent in, never read as none.');
        $this->assertSame($made->charge?->providerReference, $found->providerReference);
    }

    /**
     * A used token at a save only checkout whose first answer was lost answers the card that save kept.
     */
    public function test_a_used_token_at_a_save_only_checkout_whose_first_answer_was_lost_answers_the_card_that_save_kept(): void
    {
        $plugin = $this->harness->plugin();
        $request = $this->checkout($this->reference('save-lost'), 0, true);
        $completion = $this->completion($plugin, $request, PaymentOutcome::Succeeded);
        $this->harness->square->losesNext = ['POST cards'];
        try {
            $plugin->completeCheckout($completion);
            $this->fail('A card saved whose answer was lost is never answered.');
        } catch (PluginTimedOut) {
        }
        $this->harness->square->forgetKeys();
        $this->harness->loseMemory();

        $again = $this->harness->plugin()->completeCheckout($completion);
        $enabled = array_values(array_filter($this->harness->square->cards, static fn (array $card): bool => $card['enabled'] === true));

        $this->assertInstanceOf(PaymentCheckoutResult::class, $again, 'The payer is not told to enter the card again while it is on file under the checkout.');
        $this->assertNotNull($again->savedMethod);
        $this->assertCount(1, $enabled, 'One card is on file, and it is the one answered.');
        $this->assertSame(SquareTerms::token((string) $enabled[0]['customer_id'], (string) $enabled[0]['id']), $again->savedMethod->token);
        $this->assertSame([(string) $enabled[0]['customer_id']], array_keys($this->harness->square->customers), 'The customer the repeat made, which holds no card, is deleted, and the card\'s is kept.');
    }

    /**
     * A not found about anything but the saved card at its charge is unavailable and never the card gone.
     */
    public function test_a_not_found_about_anything_but_the_saved_card_at_its_charge_is_unavailable_and_never_the_card_gone(): void
    {
        $plugin = $this->harness->plugin();
        $saved = $plugin->completeCheckout($this->completion($plugin, $this->checkout($this->reference('set-up'), 0, true), PaymentOutcome::Succeeded));
        $this->assertInstanceOf(PaymentCheckoutResult::class, $saved);
        $this->assertNotNull($saved->savedMethod);
        $request = new PaymentChargeRequest($this->reference('renewal-set-up'), $this->reference('key-set-up'), $saved->savedMethod->token, new Money(4500, 'USD'), 'Renewal');

        $elsewhere = $this->harness->plugin(['locationId' => 'LNOSUCHLOCATION1'])->chargePaymentMethod($request);
        $plugin->deletePaymentMethod($saved->savedMethod->token);
        $gone = $plugin->chargePaymentMethod(new PaymentChargeRequest($this->reference('renewal-gone'), $this->reference('key-gone'), $saved->savedMethod->token, new Money(4500, 'USD'), 'Renewal'));

        $this->assertInstanceOf(Refusal::class, $elsewhere, 'A location Square does not have is the account\'s set-up, not the member\'s card.');
        $this->assertSame(RefusalCode::Unavailable, $elsewhere->code);
        $this->assertInstanceOf(PaymentCharge::class, $gone);
        $this->assertSame([PaymentOutcome::Failed, PaymentFailureReason::NeverWorks], [$gone->outcome, $gone->failureReason], 'A card or customer Square says it does not have is gone for good.');
    }

    /**
     * A card square will not save at a save only checkout is a decline of the card and no refusal.
     */
    public function test_a_card_square_will_not_save_at_a_save_only_checkout_is_a_decline_of_the_card_and_no_refusal(): void
    {
        $plugin = $this->harness->plugin();

        $declined = $plugin->completeCheckout($this->completion($plugin, $this->checkout($this->reference('save-declined'), 0, true), PaymentOutcome::Failed, PaymentFailureReason::NeverWorks));

        $this->assertInstanceOf(PaymentCheckoutResult::class, $declined, 'Square refuses the card as invalid card data, which is the payer\'s card and not the account.');
        $this->assertSame([null, null, PaymentFailureReason::NeverWorks], [$declined->charge, $declined->savedMethod, $declined->failureReason]);
        $this->assertSame([], $this->harness->square->customers, 'The customer made for the card is deleted.');
    }

    /**
     * A saved card whose customer square deleted fails for good though square keeps the card enabled.
     */
    public function test_a_saved_card_whose_customer_square_deleted_fails_for_good_though_square_keeps_the_card_enabled(): void
    {
        $plugin = $this->harness->plugin();
        $saved = $plugin->completeCheckout($this->completion($plugin, $this->checkout($this->reference('customer-gone'), 0, true), PaymentOutcome::Succeeded));
        $this->assertInstanceOf(PaymentCheckoutResult::class, $saved);
        $this->assertNotNull($saved->savedMethod);
        [$customer, $card] = explode('|', $saved->savedMethod->token);
        $this->harness->square->customers = [];

        $charge = $plugin->chargePaymentMethod(new PaymentChargeRequest($this->reference('renewal-customer-gone'), $this->reference('key-customer-gone'), $saved->savedMethod->token, new Money(4500, 'USD'), 'Renewal'));

        $this->assertTrue($this->harness->square->cards[$card]['enabled'], 'Square leaves the card enabled when its customer is deleted.');
        $this->assertInstanceOf(PaymentCharge::class, $charge);
        $this->assertSame([PaymentOutcome::Failed, PaymentFailureReason::NeverWorks], [$charge->outcome, $charge->failureReason], 'A not-found that names no field, of a customer Square no longer has, is the card gone for good.');
        $this->assertCount(1, $this->harness->square->requestsTo('GET', 'customers/'.$customer), 'The customer is read to tell it.');
    }

    /**
     * A charge sent moments ago that square s list does not show is unavailable and none once the list has settled.
     */
    public function test_a_charge_sent_moments_ago_that_square_s_list_does_not_show_is_unavailable_and_none_once_the_list_has_settled(): void
    {
        $plugin = $this->harness->plugin();
        $request = new PaymentChargeRequest($this->reference('moments-ago'), $this->reference('key-moments-ago'), 'CUSTNONE|ccof:NONE', new Money(4500, 'USD'), 'Renewal');
        $this->harness->square->failingOn = ['POST payments'];
        try {
            $plugin->chargePaymentMethod($request);
            $this->fail('An answer that cannot say whether Square acted is never answered.');
        } catch (PluginFailure) {
        }
        $this->harness->square->failingOn = [];

        $soon = $plugin->getCharge($request->referenceId);
        $this->harness->clock->advance(SquarePlugin::LIST_SETTLES_SECONDS);
        $settled = $plugin->getCharge($request->referenceId);

        $this->assertInstanceOf(Refusal::class, $soon, 'Square\'s list shows a payment some seconds late, so its absence moments after the charge was sent says nothing.');
        $this->assertSame(RefusalCode::Unavailable, $soon->code);
        $this->assertNull($settled, 'Once the list has settled, a charge it does not show was not made.');
    }

    /**
     * A refund asked under a key square holds for another amount is thrown as not known.
     */
    public function test_a_refund_asked_under_a_key_square_holds_for_another_amount_is_thrown_as_not_known(): void
    {
        $plugin = $this->harness->plugin();
        $request = $this->checkout($this->reference('conflicting'), 3000);
        $made = $plugin->completeCheckout($this->completion($plugin, $request, PaymentOutcome::Succeeded));
        $this->assertInstanceOf(PaymentCheckoutResult::class, $made);
        $payment = (string) $made->charge?->providerReference;
        [$first, $second, $key] = [$this->reference('refund-a'), $this->reference('refund-b'), $this->reference('key-conflicting')];
        $plugin->refund(new PaymentRefundRequest($first, $key, $request->referenceId, $payment, new Money(1000, 'USD'), new Money(3000, 'USD')));

        try {
            $plugin->refund(new PaymentRefundRequest($second, $key, $request->referenceId, $payment, new Money(500, 'USD'), new Money(3000, 'USD')));
            $this->fail('A refund Square holds under the key is never answered as nothing done.');
        } catch (PluginFailure) {
        }

        $this->assertSame([1, 0], [$this->timesGivenBack($first), $this->timesGivenBack($second)]);
    }

    /**
     * A save and pay repeated once square forgot its keys answers the card saved from the payment and keeps one.
     */
    public function test_a_save_and_pay_repeated_once_square_forgot_its_keys_answers_the_card_saved_from_the_payment_and_keeps_one(): void
    {
        $plugin = $this->harness->plugin();
        $completion = $this->completion($plugin, $this->checkout($this->reference('save-pay-again'), 2500, true), PaymentOutcome::Succeeded);
        $first = $plugin->completeCheckout($completion);
        $this->harness->square->forgetKeys();

        $again = $plugin->completeCheckout($completion);
        $enabled = array_values(array_filter($this->harness->square->cards, static fn (array $card): bool => $card['enabled'] === true));

        $this->assertInstanceOf(PaymentCheckoutResult::class, $first);
        $this->assertInstanceOf(PaymentCheckoutResult::class, $again);
        $this->assertNotNull($first->savedMethod);
        $this->assertSame($first->savedMethod->token, $again->savedMethod?->token, 'Square says the payment was used to save a card already: that card is the answer.');
        $this->assertCount(1, $enabled);
        $this->assertSame([(string) $enabled[0]['customer_id']], array_keys($this->harness->square->customers), 'The customer the repeat made is deleted.');
        $this->assertSame(1, $this->timesTaken($completion->referenceId));
    }

    /**
     * Its sample calls keep no detail of a card, and each gives its report.
     */
    public function test_its_sample_calls_keep_no_detail_of_a_card_and_each_gives_its_report(): void
    {
        $plugin = $this->harness->plugin();
        $samples = $this->sampleCalls();

        $this->assertNotSame([], $samples);
        foreach ($samples as [$call, $neverKept, $reports]) {
            $proven = $plugin->verify($call);
            $kept = $plugin->redact($call);
            $processed = $plugin->handle(new IncomingWebhook($kept, $call->contentType, [], $call->receivedAt));

            $this->assertNotInstanceOf(Refusal::class, $proven);
            foreach ($neverKept as $text) {
                $this->assertStringContainsString($text, $call->body, 'The call as it arrives carries it.');
                $this->assertStringNotContainsString($text, $kept);
            }
            $this->assertInstanceOf(WebhookResult::class, $processed);
            $this->assertCount($reports, $processed->reports);
        }
        $this->assertSame(1, $this->methodsHeld(), 'The card the samples saved is held.');
    }

    /**
     * The query of a request.
     *
     * @param  Request  $request  The request.
     * @return array<array-key, mixed>
     */
    private static function queryOf(Request $request): array
    {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        return $query;
    }

    /**
     * The plugin, as the registry makes it, over the test's one recorded Square.
     */
    #[\Override]
    protected function plugin(): PaymentInterface
    {
        return $this->harness->plugin();
    }

    /**
     * What its manifest declares.
     *
     * @return list<PaymentAbility>
     */
    #[\Override]
    protected function abilities(): array
    {
        return [
            PaymentAbility::ChargesPaymentMethods,
            PaymentAbility::RefundsInPart,
            PaymentAbility::ReportsSettlements,
            PaymentAbility::ReportsDisputes,
            PaymentAbility::UpdatesExpiredCards,
            PaymentAbility::ReportsExternalPayments,
        ];
    }

    /**
     * It shows Square's own fields.
     */
    #[\Override]
    protected function presents(): PaymentPresentationType
    {
        return PaymentPresentationType::Fields;
    }

    /**
     * What the plugin's script hands back: the single-use token Square's fields give, one of the
     * recorded account's that ends as asked, and the checkout's id as its settings carry it.
     *
     * @param  PaymentCheckout  $start  How the checkout began.
     * @param  PaymentOutcome  $outcome  How it is to end.
     * @param  ?PaymentFailureReason  $reason  Why, when it is to fail.
     * @return array<string, mixed>
     */
    #[\Override]
    protected function entryFor(PaymentCheckout $start, PaymentOutcome $outcome, ?PaymentFailureReason $reason = null): array
    {
        $word = $reason->value ?? ($outcome === PaymentOutcome::Pending ? 'pending' : 'ok');

        return ['sourceId' => 'cnon:'.$word.'-'.bin2hex(random_bytes(6)), 'checkout' => $start->presentation->settings['checkout'] ?? null];
    }

    /**
     * A token whose payment completes and whose refunds end as asked.
     *
     * @param  PaymentOutcome  $outcome  How a refund is to end.
     * @param  ?PaymentFailureReason  $reason  Why, when it is to fail.
     * @return array<string, mixed>
     */
    #[\Override]
    protected function refundsEnd(PaymentOutcome $outcome, ?PaymentFailureReason $reason): array
    {
        $word = $reason->value ?? ($outcome === PaymentOutcome::Pending ? 'pending' : 'ok');

        return ['sourceId' => 'cnon:refunds_'.$word.'-'.bin2hex(random_bytes(6))];
    }

    /**
     * A token whose saved card's later payments end as asked.
     *
     * @param  PaymentOutcome  $outcome  How a later charge is to end.
     * @param  ?PaymentFailureReason  $reason  Why, when it is to fail.
     * @return array<string, mixed>
     */
    #[\Override]
    protected function chargesLater(PaymentOutcome $outcome, ?PaymentFailureReason $reason): array
    {
        $word = $reason->value ?? ($outcome === PaymentOutcome::Pending ? 'pending' : 'ok');

        return ['sourceId' => 'cnon:later_'.$word.'-'.bin2hex(random_bytes(6))];
    }

    /**
     * What the recorded Square took under a reference.
     *
     * @param  string  $reference  The reference.
     */
    #[\Override]
    protected function timesTaken(string $reference): int
    {
        return $this->harness->square->timesTaken($reference);
    }

    /**
     * Square's notification that a payment was updated, as it posts it, of the payment as the recorded
     * Square holds it.
     *
     * @param  PaymentCharge  $charge  The charge.
     * @param  string  $callId  Made into the event's id.
     * @param  \DateTimeImmutable  $at  When it arrives.
     */
    #[\Override]
    protected function chargeCall(PaymentCharge $charge, string $callId, \DateTimeImmutable $at): IncomingWebhook
    {
        $payment = $this->harness->square->payments[(string) $charge->providerReference];

        return SquareHarness::call(SquareHarness::notification('payment.updated', 'payment', SquareHarness::withCardAsSent($payment), 'event-'.hash('crc32b', $callId), $at->modify('-5 seconds')), $at);
    }

    /**
     * It holds nothing without taking it, so it takes nothing it held.
     *
     * @param  string  $reference  The reference.
     */
    #[\Override]
    protected function timesCaptured(string $reference): int
    {
        return 0;
    }

    /**
     * What the recorded Square gave back under a refund's reference.
     *
     * @param  string  $reference  The refund's reference.
     */
    #[\Override]
    protected function timesGivenBack(string $reference): int
    {
        return $this->harness->square->timesGivenBack($reference);
    }

    /**
     * It ends no subscription, so it names none.
     */
    #[\Override]
    protected function runningSubscription(): ?string
    {
        return null;
    }

    /**
     * Square signs every notification, so a report is proven at the door.
     */
    #[\Override]
    protected function provesByAskingBack(): bool
    {
        return false;
    }

    /**
     * The details of the card its notification of a payment carries, which are never kept.
     *
     * @return list<string>
     */
    #[\Override]
    protected function neverKept(): array
    {
        return SquareHarness::neverKept();
    }

    /**
     * Its manifest keeps no header.
     *
     * @return list<string>
     */
    #[\Override]
    protected function keptHeaders(): array
    {
        return [];
    }

    /**
     * Make the recorded Square take the next payment, or give back the next refund, and lose its answer
     * on the way back, as a connection cut off after Square acted.
     *
     * @param  string  $call  The call: completeCheckout, chargePaymentMethod or refund.
     */
    #[\Override]
    protected function losesNextResponse(string $call): bool
    {
        $this->harness->square->losesNext[] = $call === 'refund' ? 'POST refunds' : 'POST payments';

        return true;
    }

    /**
     * The other calls it reports beside a charge's, each as Square posts it, with the details of a card
     * it carries that are never kept, and the one report each gives: a part refund of a charge of its
     * own, a dispute of one, and a card it saved that Square updated, which carries its first six
     * digits, its fingerprint, the cardholder's name and a billing address. A hook of the suite's, which the suite
     * declares.
     *
     * @return list<array{0: IncomingWebhook, 1: list<string>, 2: int}>
     */
    #[\Override]
    protected function sampleCalls(): array
    {
        $at = $this->harness->clock->now();
        $plugin = $this->harness->plugin();
        $made = $plugin->completeCheckout($this->completion($plugin, $this->checkout($this->reference('sampled'), 1800), PaymentOutcome::Succeeded));
        $saved = $plugin->completeCheckout($this->completion($plugin, $this->checkout($this->reference('sampled-card'), 0, true), PaymentOutcome::Succeeded));
        $this->assertInstanceOf(PaymentCheckoutResult::class, $made);
        $this->assertInstanceOf(PaymentCheckoutResult::class, $saved);
        $this->assertNotNull($saved->savedMethod);
        $paid = (string) $made->charge?->providerReference;
        $refund = ['id' => $paid.'_RSAMPLE', 'status' => 'COMPLETED', 'amount_money' => ['amount' => 500, 'currency' => 'USD'], 'payment_id' => $paid, 'updated_at' => SquareTerms::timeText($at)];
        $dispute = ['id' => 'DISPUTESAMPLE', 'amount_money' => ['amount' => 1800, 'currency' => 'USD'], 'reason' => 'AMOUNT_DIFFERS', 'state' => 'EVIDENCE_REQUIRED', 'disputed_payment' => ['payment_id' => $paid], 'card_brand' => 'VISA', 'updated_at' => SquareTerms::timeText($at)];
        $cardId = explode(SquareTerms::TOKEN_SEPARATOR, $saved->savedMethod->token)[1];
        $onFile = [...$this->harness->square->cards[$cardId], 'fingerprint' => 'sq-1-NeverKeptFingerprintOfTheCard', 'cardholder_name' => 'Sample Cardholder', 'billing_address' => ['address_line_1' => '1 Sample Street', 'locality' => 'Sampletown', 'postal_code' => '00000']];

        return [
            [SquareHarness::call(SquareHarness::notification('refund.updated', 'refund', $refund, 'event-sample-refund', $at), $at), [], 1],
            [SquareHarness::call(SquareHarness::notification('dispute.created', 'dispute', $dispute, 'event-sample-dispute', $at), $at), [], 1],
            [SquareHarness::call(SquareHarness::notification('card.automatically_updated', 'card', $onFile, 'event-sample-card', $at), $at), ['"411111"', 'sq-1-NeverKeptFingerprintOfTheCard', 'Sample Cardholder', '1 Sample Street'], 1],
        ];
    }

    /**
     * How many cards the recorded Square holds on file now. A hook of the suite's, which the suite
     * declares.
     */
    #[\Override]
    protected function methodsHeld(): int
    {
        return count(array_filter($this->harness->square->cards, static fn (array $card): bool => $card['enabled'] === true));
    }
}
