<?php

declare(strict_types=1);

namespace Plugins\Square\Tests;

use App\Contracts\Capabilities\PaymentCharge;
use App\Contracts\Capabilities\PaymentChargeRequest;
use App\Contracts\Capabilities\PaymentCheckoutCompletion;
use App\Contracts\Capabilities\PaymentCheckoutOutcome;
use App\Contracts\Capabilities\PaymentCheckoutRequest;
use App\Contracts\Capabilities\PaymentCheckoutStart;
use App\Contracts\Capabilities\PaymentOutsidePage;
use App\Contracts\Capabilities\PaymentPeriodRequest;
use App\Contracts\Capabilities\PaymentRefund;
use App\Contracts\Capabilities\PaymentRefundRequest;
use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\PluginSettings;
use App\Enums\Integrations\PaymentFailureReason;
use App\Enums\Integrations\PaymentOutcome;
use App\Support\Integrations\MemoryPluginCache;
use App\Support\Memberships\Money;
use Illuminate\Contracts\Config\Repository;
use PHPUnit\Framework\Attributes\Group;
use Plugins\Square\NotificationProof;
use Plugins\Square\NotificationReport;
use Plugins\Square\SquareApi;
use Plugins\Square\SquarePlugin;
use Plugins\Square\SquareReading;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Tests\Support\Integrations\MemoryPluginStore;
use Tests\TestCase;

/**
 * The Square plugin against Square's sandbox, in the sandbox group, which the default run leaves out:
 * run on purpose with `mh test sandbox`, with `MH_SANDBOX_SQUARE` set to a JSON object holding the
 * plugin's settings (`settings`) for a sandbox application and its sandbox seller, the sandbox setting
 * on and the API version the plugin was written to set. It saves a card from the sandbox's test token
 * `cnon:card-nonce-ok`, charges it, reads the charge by the system's reference, gives part of it back and
 * reads the location's payments of the last hour; it charges a declining test token, a card taken off
 * file, and saves a card from a payment made with no customer. Skipped when it is not set.
 *
 * No account has been tried yet. What only Square can show is built to its published documentation, the
 * recorded Square answers as that documentation does, and this is the plugin's list of what is still
 * to confirm, each proven here where a case can prove it:
 * - an answer names, in its `Square-Version` header, the API version it was made under (its own test);
 * - a declined payment is answered with its errors alone or beside the failed payment, and is listed;
 * - a card taken off file is charged no more, answered 404 `NOT_FOUND`, and a deleted customer's cards go with it;
 * - a card is saved from a payment made with no customer, and keeps the `reference_id` it is given,
 *   which its `card.*` notifications carry;
 * - a key Square no longer keeps makes a repeat of a payment answer `CARD_TOKEN_USED`;
 * - the list of payments reads by the time a payment changed (`updated_at_begin_time`, `sort_field`
 *   `UPDATED_AT`), a year back by the time made, and answers a cursor it no longer keeps with 400;
 * - a payment's `refunded_money`, and its order's `net_amounts.tax_money` lowered by the tax given back;
 * - the customers of a page are read in one call (`customers/bulk-retrieve`), as `responses` by id;
 * - the types of a payout's entries that are a fee, and that their gross is below nothing;
 * - a refund of a payment too old or under dispute is refused with `PAYMENT_NOT_REFUNDABLE` and
 *   `PAYMENT_NOT_REFUNDABLE_DUE_TO_DISPUTE`;
 * - Square's card fields draw and take a card under the checkout page's policy, with the style and font
 *   hosts the manifest names;
 * - the API version the plugin is proven against, set as the application's Credentials page shows it;
 * - the list of payments cuts by the time a payment was made, `begin_time` and `end_time` taking in the
 *   payments made between them, oldest first with `sort_order` `ASC`, so a charge is found within the
 *   stretch it was sent in;
 * - a payment lists every refund made of it in `refund_ids`, and a refund keeps the `reason` it was asked
 *   with, so a refund asked again under another key is found and made once;
 * - a customer made moments before is found by `customers/search` with its `reference_id` exactly, which
 *   Square says can lag, and its cards by `cards` with `customer_id` and `reference_id`, so a save-only
 *   checkout whose token Square says was used is answered with the card it saved (no case here: the
 *   sandbox's test tokens are not used up);
 * - a payment of a card on file Square does not have, or of its customer, is refused `NOT_FOUND` naming
 *   the field `source_id` or `customer_id`, and one of a location it does not have names `location_id`.
 */
#[Group('sandbox')]
final class SquareSandboxTest extends TestCase
{
    /** The sandbox's single-use token of a card that is taken. */
    private const string GOOD_TOKEN = 'cnon:card-nonce-ok';

    /** The sandbox's single-use token of a card that is declined. */
    private const string DECLINED_TOKEN = 'cnon:card-nonce-declined';

    /**
     * Its own test passes with the sandbox's settings.
     */
    public function test_its_own_test_passes_with_the_sandbox_s_settings(): void
    {
        $outcome = $this->plugin()->selfTest();

        $this->assertTrue($outcome->passed, $outcome->detail);
    }

    /**
     * A card saved from a token is charged read back and refunded in part.
     */
    public function test_a_card_saved_from_a_token_is_charged_read_back_and_refunded_in_part(): void
    {
        $plugin = $this->plugin();
        $run = bin2hex(random_bytes(6));

        $begun = $plugin->beginCheckout(new PaymentCheckoutRequest('sbx-save-'.$run, 'sbx-save-'.$run, new Money(0, 'USD'), true, 'Sandbox card'));
        $this->assertInstanceOf(PaymentCheckoutStart::class, $begun);
        $saved = $plugin->completeCheckout(new PaymentCheckoutCompletion('sbx-save-'.$run, 'sbx-save-'.$run, new Money(0, 'USD'), true, 'Sandbox card', ['sourceId' => self::GOOD_TOKEN, 'checkout' => $begun->companyReference], $begun->companyReference));
        $this->assertInstanceOf(PaymentCheckoutOutcome::class, $saved);
        $this->assertNotNull($saved->savedMethod);
        $charge = $plugin->chargeSavedMethod(new PaymentChargeRequest('sbx-charge-'.$run, 'sbx-charge-'.$run, $saved->savedMethod->token, new Money(100, 'USD'), 'Sandbox charge'));
        $this->assertInstanceOf(PaymentCharge::class, $charge);
        $read = $plugin->readCharge('sbx-charge-'.$run);
        $refund = $plugin->refund(new PaymentRefundRequest('sbx-refund-'.$run, 'sbx-refund-'.$run, 'sbx-charge-'.$run, (string) $charge->companyReference, new Money(50, 'USD'), new Money(100, 'USD')));
        $now = $this->app->make(ClockInterface::class)->now();
        $outside = $plugin->readOutsidePayments(new PaymentPeriodRequest($now->modify('-1 hour'), $now->modify('+1 minute')));

        $this->assertSame(PaymentOutcome::Succeeded, $charge->outcome);
        $this->assertInstanceOf(PaymentCharge::class, $read);
        $this->assertSame($charge->companyReference, $read->companyReference);
        $this->assertInstanceOf(PaymentRefund::class, $refund);
        $this->assertInstanceOf(PaymentOutsidePage::class, $outside);
        $this->assertTrue($plugin->removeMethod($saved->savedMethod->token));
    }

    /**
     * A declining token fails with its reason and a card taken off file is charged no more.
     */
    public function test_a_declining_token_fails_with_its_reason_and_a_card_taken_off_file_is_charged_no_more(): void
    {
        $plugin = $this->plugin();
        $run = bin2hex(random_bytes(6));

        $begun = $plugin->beginCheckout(new PaymentCheckoutRequest('sbx-decline-'.$run, 'sbx-decline-'.$run, new Money(100, 'USD'), false, 'Sandbox decline'));
        $this->assertInstanceOf(PaymentCheckoutStart::class, $begun);
        $declined = $plugin->completeCheckout(new PaymentCheckoutCompletion('sbx-decline-'.$run, 'sbx-decline-'.$run, new Money(100, 'USD'), false, 'Sandbox decline', ['sourceId' => self::DECLINED_TOKEN, 'checkout' => $begun->companyReference], $begun->companyReference));
        $kept = $plugin->beginCheckout(new PaymentCheckoutRequest('sbx-keep-'.$run, 'sbx-keep-'.$run, new Money(100, 'USD'), true, 'Sandbox save and pay'));
        $this->assertInstanceOf(PaymentCheckoutStart::class, $kept);
        $saved = $plugin->completeCheckout(new PaymentCheckoutCompletion('sbx-keep-'.$run, 'sbx-keep-'.$run, new Money(100, 'USD'), true, 'Sandbox save and pay', ['sourceId' => self::GOOD_TOKEN, 'checkout' => $kept->companyReference], $kept->companyReference));
        $this->assertInstanceOf(PaymentCheckoutOutcome::class, $saved);
        $this->assertNotNull($saved->savedMethod, 'A card is saved from a payment made with no customer.');
        $this->assertTrue($plugin->removeMethod($saved->savedMethod->token));
        $after = $plugin->chargeSavedMethod(new PaymentChargeRequest('sbx-after-'.$run, 'sbx-after-'.$run, $saved->savedMethod->token, new Money(100, 'USD'), 'Sandbox after'));

        $this->assertInstanceOf(PaymentCheckoutOutcome::class, $declined);
        $this->assertNotNull($declined->charge);
        $this->assertSame(PaymentOutcome::Failed, $declined->charge->outcome);
        $this->assertNotNull($declined->charge->failureReason);
        $this->assertInstanceOf(PaymentCharge::class, $after);
        $this->assertSame([PaymentOutcome::Failed, PaymentFailureReason::NeverWorks], [$after->outcome, $after->failureReason]);
    }

    /**
     * A part refund asked again under another key is found among the payment's refunds and made once.
     */
    public function test_a_part_refund_asked_again_under_another_key_is_found_among_the_payment_s_refunds_and_made_once(): void
    {
        $plugin = $this->plugin();
        $run = bin2hex(random_bytes(6));
        $begun = $plugin->beginCheckout(new PaymentCheckoutRequest('sbx-refunded-'.$run, 'sbx-refunded-'.$run, new Money(300, 'USD'), false, 'Sandbox refund'));
        $this->assertInstanceOf(PaymentCheckoutStart::class, $begun);
        $paid = $plugin->completeCheckout(new PaymentCheckoutCompletion('sbx-refunded-'.$run, 'sbx-refunded-'.$run, new Money(300, 'USD'), false, 'Sandbox refund', ['sourceId' => self::GOOD_TOKEN, 'checkout' => $begun->companyReference], $begun->companyReference));
        $this->assertInstanceOf(PaymentCheckoutOutcome::class, $paid);
        $this->assertNotNull($paid->charge?->companyReference);

        $first = $plugin->refund(new PaymentRefundRequest('sbx-part-'.$run, 'sbx-part-a-'.$run, 'sbx-refunded-'.$run, $paid->charge->companyReference, new Money(100, 'USD'), new Money(300, 'USD')));
        $again = $plugin->refund(new PaymentRefundRequest('sbx-part-'.$run, 'sbx-part-b-'.$run, 'sbx-refunded-'.$run, $paid->charge->companyReference, new Money(100, 'USD'), new Money(300, 'USD')));

        $this->assertInstanceOf(PaymentRefund::class, $first);
        $this->assertInstanceOf(PaymentRefund::class, $again);
        $this->assertSame($first->companyReference, $again->companyReference, 'The refund the payment lists under the same reference is the answer.');
    }

    /**
     * A lost charge is found within the stretch it was sent in, and a location square lacks is not the card gone.
     */
    public function test_a_lost_charge_is_found_within_the_stretch_it_was_sent_in_and_a_location_square_lacks_is_not_the_card_gone(): void
    {
        $store = new MemoryPluginStore;
        $run = bin2hex(random_bytes(6));
        $plugin = $this->plugin($store);
        $begun = $plugin->beginCheckout(new PaymentCheckoutRequest('sbx-stretch-'.$run, 'sbx-stretch-'.$run, new Money(0, 'USD'), true, 'Sandbox card'));
        $this->assertInstanceOf(PaymentCheckoutStart::class, $begun);
        $saved = $plugin->completeCheckout(new PaymentCheckoutCompletion('sbx-stretch-'.$run, 'sbx-stretch-'.$run, new Money(0, 'USD'), true, 'Sandbox card', ['sourceId' => self::GOOD_TOKEN, 'checkout' => $begun->companyReference], $begun->companyReference));
        $this->assertInstanceOf(PaymentCheckoutOutcome::class, $saved);
        $this->assertNotNull($saved->savedMethod);
        $charge = $plugin->chargeSavedMethod(new PaymentChargeRequest('sbx-stretch-charge-'.$run, 'sbx-stretch-charge-'.$run, $saved->savedMethod->token, new Money(100, 'USD'), 'Sandbox charge'));
        $this->assertInstanceOf(PaymentCharge::class, $charge);

        $found = $this->plugin($store)->readCharge('sbx-stretch-charge-'.$run);
        $elsewhere = $this->plugin($store, ['locationId' => 'LNOSUCHLOCATION1'])->chargeSavedMethod(new PaymentChargeRequest('sbx-elsewhere-'.$run, 'sbx-elsewhere-'.$run, $saved->savedMethod->token, new Money(100, 'USD'), 'Sandbox elsewhere'));

        $this->assertInstanceOf(PaymentCharge::class, $found, 'Its id forgotten, the charge is read from the payments made while it was sent.');
        $this->assertSame($charge->companyReference, $found->companyReference);
        $this->assertNotInstanceOf(PaymentCharge::class, $elsewhere, 'A location Square does not have is never the card gone for good.');
        $this->assertTrue($plugin->removeMethod($saved->savedMethod->token));
    }

    /**
     * The plugin with the sandbox's settings, made as the registry makes it.
     *
     * @param  ?MemoryPluginStore  $store  Its store, kept across plugins where given.
     * @param  array<string, string|bool>  $changes  Settings that differ from the sandbox's.
     */
    private function plugin(?MemoryPluginStore $store = null, array $changes = []): SquarePlugin
    {
        $api = $this->app->make(SquareApi::class);
        $clock = $this->app->make(ClockInterface::class);

        return new SquarePlugin(
            new PluginContext('Square', new PluginSettings([...$this->settings(), ...$changes]), $store ?? new MemoryPluginStore, new MemoryPluginCache($clock)),
            $api,
            new NotificationProof,
            new SquareReading($api),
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

        return $settings;
    }
}
