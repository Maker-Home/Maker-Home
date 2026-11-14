<?php

declare(strict_types=1);

namespace Plugins\AffiniPay\Tests;

use App\Contracts\Capabilities\PaymentCharge;
use App\Contracts\Capabilities\PaymentChargeRequest;
use App\Contracts\Capabilities\PaymentPageRequest;
use App\Contracts\Capabilities\PaymentRefund;
use App\Contracts\Capabilities\PaymentRefundRequest;
use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\PluginSettings;
use App\Enums\Integrations\PaymentOutcome;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use Illuminate\Contracts\Config\Repository;
use PHPUnit\Framework\Attributes\Group;
use Plugins\AffiniPay\AffiniPayPlugin;
use Plugins\AffiniPay\GatewayApi;
use Plugins\AffiniPay\GatewayEvent;
use Plugins\AffiniPay\GatewayRecords;
use Plugins\AffiniPay\SavedCards;
use Psr\Clock\ClockInterface;
use Tests\Support\Integrations\MemoryPluginStore;
use Tests\Support\MemoryLogger;
use Tests\TestCase;

/**
 * The AffiniPay plugin against a test account of the gateway, in the sandbox group, which the default
 * run leaves out: run on purpose with `mh test sandbox`, with `MH_SANDBOX_AFFINI_PAY` set to a JSON object
 * of the plugin's settings (`settings`) for a test account and its test-mode keys, the only keys the
 * gateway's test mode takes, and the id of a card saved there (`savedCardId`), which a test saves from
 * the reference's succeeding test card in the gateway's dashboard, since no card number is ever typed
 * here. It charges that card a dollar, charges it again under the same id, refunds the charge and lists
 * the cards. Skipped when it is not set.
 *
 * The cases that call the gateway's API directly prove what {@see RecordedGateway} plays and the
 * reference does not confirm, each skipped while what it needs is not given: a second charge under one
 * `source_id`, a `source_id` nothing was made under, a card and the merchant's card accounts read, and,
 * given a one-time token used once already (`usedTokenId`), a card saved from the reference's declining
 * test card (`declinedCardId`) and an event the account was sent (`eventId`), the answers to each. Where
 * one fails, the recorded gateway is corrected to what it shows.
 */
#[Group('sandbox')]
final class AffiniPaySandboxTest extends TestCase
{
    /**
     * Its own test passes with the sandbox's settings, in test mode.
     */
    public function test_its_own_test_passes_with_the_sandbox_s_settings(): void
    {
        $outcome = $this->plugin()->selfTest();

        $this->assertTrue($outcome->passed, $outcome->detail);
    }

    /**
     * The saved card is charged once under one id, read back by it, and refunded.
     */
    public function test_the_saved_card_is_charged_once_under_one_id_read_back_and_refunded(): void
    {
        $plugin = $this->plugin();
        $reference = 'sandbox-'.bin2hex(random_bytes(8));
        $request = new PaymentChargeRequest($reference, 'key-'.$reference, $this->sandbox()['savedCardId'], new Money(100, 'USD'), 'A sandbox charge');

        $charge = $plugin->chargeSavedMethod($request);
        $again = $plugin->chargeSavedMethod($request);
        $read = $plugin->readCharge($reference);

        $this->assertInstanceOf(PaymentCharge::class, $charge);
        $this->assertSame(PaymentOutcome::Succeeded, $charge->outcome);
        $this->assertInstanceOf(PaymentCharge::class, $again);
        $this->assertSame($charge->companyReference, $again->companyReference);
        $this->assertInstanceOf(PaymentCharge::class, $read);
        $this->assertSame($charge->companyReference, $read->companyReference);
        $this->assertNotNull($charge->companyReference);
        $refund = $plugin->refund(new PaymentRefundRequest('refund-'.$reference, 'key-refund-'.$reference, $reference, $charge->companyReference, $charge->amount, $charge->amount));
        $this->assertInstanceOf(PaymentRefund::class, $refund);
        $this->assertNotSame(PaymentOutcome::Failed, $refund->outcome);
    }

    /**
     * The cards saved in the account are listed.
     */
    public function test_the_cards_saved_in_the_account_are_listed(): void
    {
        $page = (new SavedCards($this->context(), $this->app->make(GatewayApi::class)))->page(new PaymentPageRequest);

        $this->assertNotInstanceOf(Refusal::class, $page);
    }

    /**
     * A second charge under one source id is refused as made already and the first is read by it.
     */
    public function test_a_second_charge_under_one_source_id_is_refused_as_made_already_and_the_first_is_read_by_it(): void
    {
        $reference = 'sandbox-twice-'.bin2hex(random_bytes(8));
        $body = ['amount' => 100, 'currency' => 'USD', 'method' => $this->sandbox()['savedCardId'], 'auto_capture' => true, 'source_id' => $reference, 'data' => ['systemReference' => $reference]];

        $first = $this->api()->post('/v1/charges', $body, $this->secretKey());
        $second = $this->api()->post('/v1/charges', $body, $this->secretKey());
        $read = $this->api()->get('/v1/transactions/source-id', ['id' => $reference], $this->secretKey());

        $this->assertTrue($first->succeeded(), $first->describe());
        $this->assertSame([409, true], [$second->status, $second->hasCode('resource_exists')], $second->describe());
        $this->assertSame($first->record()['id'] ?? null, $read->record()['id'] ?? null);
        $this->assertSame([$reference, 'USD'], [$read->record()['data']['systemReference'] ?? null, $read->record()['currency'] ?? null]);
        $this->assertInstanceOf(PaymentRefund::class, $this->plugin()->refund(new PaymentRefundRequest('refund-'.$reference, 'key-refund-'.$reference, $reference, (string) ($first->record()['id'] ?? ''), new Money(100, 'USD'), new Money(100, 'USD'))));
    }

    /**
     * A source id nothing was made under is not found.
     */
    public function test_a_source_id_nothing_was_made_under_is_not_found(): void
    {
        $read = $this->api()->get('/v1/transactions/source-id', ['id' => 'sandbox-never-'.bin2hex(random_bytes(8))], $this->secretKey());

        $this->assertSame([404, true], [$read->status, $read->hasCode('resource_not_found')], $read->describe());
    }

    /**
     * A card is read by its id and the merchant lists its card accounts.
     */
    public function test_a_card_is_read_by_its_id_and_the_merchant_lists_its_card_accounts(): void
    {
        $card = $this->api()->get('/v1/cards/'.$this->sandbox()['savedCardId'], [], $this->secretKey());
        $merchant = $this->api()->get('/v1/merchant', [], $this->secretKey());
        $gone = $this->api()->get('/v1/cards/card_sandboxNeverSavedOne', [], $this->secretKey());

        $this->assertSame($this->sandbox()['savedCardId'], $card->record()['id'] ?? null, $card->describe());
        $this->assertIsList($merchant->record()['merchant_accounts'] ?? null, 'The merchant lists its card accounts, which its own test checks the one set against.');
        $this->assertSame(404, $gone->status, $gone->describe());
    }

    /**
     * A one time token used once already is answered as no payment method.
     */
    public function test_a_one_time_token_used_once_already_is_answered_as_no_payment_method(): void
    {
        $reference = 'sandbox-used-'.bin2hex(random_bytes(8));

        $answer = $this->api()->post('/v1/charges', ['amount' => 100, 'currency' => 'USD', 'method' => $this->given('usedTokenId'), 'auto_capture' => true, 'source_id' => $reference], $this->secretKey());

        $this->assertSame([422, true], [$answer->status, $answer->hasCode('no_payment_method')], $answer->describe());
        $this->assertSame(404, $this->api()->get('/v1/transactions/source-id', ['id' => $reference], $this->secretKey())->status, 'A token refused takes nothing and keeps nothing.');
    }

    /**
     * A declined test card is refused with its code and its transaction is kept under its source id.
     */
    public function test_a_declined_test_card_is_refused_with_its_code_and_its_transaction_is_kept_under_its_source_id(): void
    {
        $reference = 'sandbox-declined-'.bin2hex(random_bytes(8));

        $answer = $this->api()->post('/v1/charges', ['amount' => 100, 'currency' => 'USD', 'method' => $this->given('declinedCardId'), 'auto_capture' => true, 'source_id' => $reference], $this->secretKey());
        $kept = $this->api()->get('/v1/transactions/source-id', ['id' => $reference], $this->secretKey());

        $this->assertSame(422, $answer->status, $answer->describe());
        $this->assertTrue(GatewayRecords::isDecline((string) $answer->firstCode()), $answer->describe());
        $this->assertSame('FAILED', $kept->record()['status'] ?? null, $kept->describe());
    }

    /**
     * An event the account was sent is read back by its id.
     */
    public function test_an_event_the_account_was_sent_is_read_back_by_its_id(): void
    {
        $answer = $this->api()->get('/v1/events/'.$this->given('eventId'), [], $this->secretKey());

        $this->assertNotNull(GatewayEvent::fromArray($answer->body ?? []), $answer->describe());
    }

    /**
     * The gateway's API, made as the registry makes it.
     */
    private function api(): GatewayApi
    {
        return $this->app->make(GatewayApi::class);
    }

    /**
     * The sandbox's secret key.
     */
    private function secretKey(): string
    {
        $key = $this->sandbox()['settings']['secretKey'] ?? null;
        if (! is_string($key)) {
            $this->markTestSkipped('MH_SANDBOX_AFFINI_PAY gives no secret key.');
        }

        return $key;
    }

    /**
     * One more value the sandbox gives; the test is skipped when it gives none.
     *
     * @param  string  $key  Its key in `MH_SANDBOX_AFFINI_PAY`.
     */
    private function given(string $key): string
    {
        $value = $this->sandbox()['more'][$key] ?? null;
        if (! is_string($value)) {
            $this->markTestSkipped("MH_SANDBOX_AFFINI_PAY gives no {$key}.");
        }

        return $value;
    }

    /**
     * The plugin with the sandbox's settings, made as the registry makes it.
     */
    private function plugin(): AffiniPayPlugin
    {
        return new AffiniPayPlugin($this->context(), $this->app->make(GatewayApi::class), $this->app->make(ClockInterface::class), new MemoryLogger);
    }

    /**
     * Its context, with the sandbox's settings.
     */
    private function context(): PluginContext
    {
        return new PluginContext('AffiniPay', new PluginSettings($this->sandbox()['settings']), new MemoryPluginStore);
    }

    /**
     * The sandbox's settings and a saved card; the test is skipped when none is given.
     *
     * @return array{settings: array<string, string>, savedCardId: string, more: array<string, string>}
     */
    private function sandbox(): array
    {
        $given = $this->app->make(Repository::class)->get('sandbox.AffiniPay');
        $sandbox = is_string($given) ? json_decode($given, true) : null;
        if (! is_array($sandbox) || ! is_array($sandbox['settings'] ?? null) || ! is_string($sandbox['savedCardId'] ?? null)) {
            $this->markTestSkipped('MH_SANDBOX_AFFINI_PAY is not set to a test account\'s settings and a card saved there.');
        }
        $settings = [];
        foreach ($sandbox['settings'] as $key => $value) {
            if (is_string($key) && is_string($value)) {
                $settings[$key] = $value;
            }
        }

        $more = [];
        foreach (['usedTokenId', 'declinedCardId', 'eventId'] as $key) {
            if (is_string($sandbox[$key] ?? null)) {
                $more[$key] = $sandbox[$key];
            }
        }

        return ['settings' => $settings, 'savedCardId' => $sandbox['savedCardId'], 'more' => $more];
    }
}
