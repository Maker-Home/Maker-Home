<?php

declare(strict_types=1);

namespace Plugins\AffiniPay\Tests;

use App\Contracts\Capabilities\IncomingWebhook;
use App\Contracts\Capabilities\PaymentCharge;
use App\Contracts\Capabilities\PaymentChargeMadeElsewhere;
use App\Contracts\Capabilities\PaymentChargeRequest;
use App\Contracts\Capabilities\PaymentPageRequest;
use App\Contracts\Capabilities\PaymentRefund;
use App\Contracts\Capabilities\PaymentRefundRequest;
use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\PluginSettings;
use App\Contracts\Capabilities\WebhookResult;
use App\Contracts\Capabilities\WebhookVerification;
use App\Enums\Integrations\PaymentOutcome;
use App\Enums\Integrations\WebhookVerificationStatus;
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
 * `source_id`, a second part refund under one, a `source_id` nothing was made under, a card and the
 * merchant's card accounts read, the list of cards filtered by `reference`, and, given a one-time token
 * used once already (`usedTokenId`), a card saved from the reference's declining test card
 * (`declinedCardId`) and an event the account was sent with its type (`eventId`, `eventType`), the
 * answers to each, among them which refusal a used token under a `source_id` already taken is given
 * first. Where one fails, the recorded gateway is corrected to what it shows.
 *
 * Still to prove on the real account before a refund of a payment the old system took is trusted, which a
 * test account can show only in part: the key is the live key of the organization's own merchant, and reads
 * a charge that the old membership software made by the id the dashboard shows (`chargeMadeElsewhereId`),
 * with its amount, its state, its day and the card's last four digits; such a charge carries none of the
 * system's ids, and a charge this system makes carries one; it is refunded with the key, in part and
 * whole, and a second refund under one source id is refused; for how long after a charge a refund is
 * allowed; whether it can still be refunded once the old software's authorization is revoked; and one real
 * refund of part of a past payment of someone who agrees, on which the ledger, the gateway and the
 * statement agree.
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
     * A charge made before this system is read by the id the dashboard shows: its amount, state, day and
     * card digits, and no id of the system's; and a charge this system makes carries one.
     */
    public function test_a_charge_made_elsewhere_is_read_by_its_dashboard_id_and_one_made_here_says_so(): void
    {
        $sandbox = $this->sandbox();
        $plugin = $this->plugin();
        $elsewhere = $sandbox['more']['chargeMadeElsewhereId'] ?? null;
        if ($elsewhere === null) {
            $this->markTestSkipped('No chargeMadeElsewhereId is given: a charge another application made at the account.');
        }
        $reference = 'sandbox-'.AffiniPayHarness::randomPart();
        $own = $plugin->chargeSavedMethod(new PaymentChargeRequest($reference, 'key-'.$reference, $sandbox['savedCardId'], new Money(100, 'USD'), 'A sandbox charge'));
        $this->assertInstanceOf(PaymentCharge::class, $own);

        $read = $plugin->readChargeMadeElsewhere($elsewhere);
        $ownRead = $plugin->readChargeMadeElsewhere((string) $own->companyReference);

        $this->assertInstanceOf(PaymentChargeMadeElsewhere::class, $read);
        $this->assertFalse($read->madeHere, 'A charge another application made carries none of the system\'s ids.');
        $this->assertNotNull($read->cardLastFour, 'The gateway gives the card\'s last four digits.');
        $this->assertInstanceOf(PaymentChargeMadeElsewhere::class, $ownRead);
        $this->assertTrue($ownRead->madeHere, 'A charge this system makes carries one of its ids.');
    }

    /**
     * The saved card is charged once under one id, read back by it, and refunded.
     */
    public function test_the_saved_card_is_charged_once_under_one_id_read_back_and_refunded(): void
    {
        $plugin = $this->plugin();
        $reference = 'sandbox-'.AffiniPayHarness::randomPart();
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
        $reference = 'sandbox-twice-'.AffiniPayHarness::randomPart();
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
     * A second part refund under one source id is refused as made already and gives back nothing more.
     */
    public function test_a_second_part_refund_under_one_source_id_is_refused_as_made_already_and_gives_back_nothing_more(): void
    {
        $reference = 'sandbox-refund-twice-'.AffiniPayHarness::randomPart();
        $charged = $this->api()->post('/v1/charges', ['amount' => 200, 'currency' => 'USD', 'method' => $this->sandbox()['savedCardId'], 'auto_capture' => true, 'source_id' => $reference, 'data' => ['systemReference' => $reference]], $this->secretKey());
        $chargeId = (string) ($charged->record()['id'] ?? '');
        $this->assertTrue($charged->succeeded(), $charged->describe());
        $refund = ['amount' => 100, 'currency' => 'USD', 'source_id' => 'refund-'.$reference, 'data' => ['systemReference' => 'refund-'.$reference]];

        $first = $this->api()->post('/v1/charges/'.$chargeId.'/refund', $refund, $this->secretKey());
        $second = $this->api()->post('/v1/charges/'.$chargeId.'/refund', $refund, $this->secretKey());
        $read = $this->api()->get('/v1/transactions/source-id', ['id' => 'refund-'.$reference], $this->secretKey());
        $charge = $this->api()->get('/v1/transactions/'.$chargeId, [], $this->secretKey());

        $this->assertTrue($first->succeeded(), $first->describe());
        $this->assertSame([409, true], [$second->status, $second->hasCode('resource_exists')], 'A refund keeps its source_id, so a second under one is refused: '.$second->describe());
        $this->assertSame([$first->record()['id'] ?? null, $chargeId], [$read->record()['id'] ?? null, $read->record()['charge_id'] ?? null], $read->describe());
        $this->assertSame(100, $charge->record()['amount_refunded'] ?? null, 'The charge was given back once: '.$charge->describe());
    }

    /**
     * The list of cards is filtered by reference.
     */
    public function test_the_list_of_cards_is_filtered_by_reference(): void
    {
        $card = $this->api()->get('/v1/cards/'.$this->sandbox()['savedCardId'], [], $this->secretKey())->record();
        $reference = is_string($card['reference'] ?? null) ? $card['reference'] : null;
        if ($reference === null) {
            $this->markTestSkipped('The card saved in the sandbox carries no reference to filter by.');
        }

        $found = $this->api()->get('/v1/cards', ['reference' => $reference, 'page' => 1, 'page_size' => 1], $this->secretKey());
        $none = $this->api()->get('/v1/cards', ['reference' => 'sandbox-no-card-'.AffiniPayHarness::randomPart(), 'page' => 1, 'page_size' => 1], $this->secretKey());

        $this->assertSame($reference, $found->body['results'][0]['reference'] ?? null, $found->describe());
        $this->assertSame([], $none->body['results'] ?? null, 'A reference no card carries lists no card, so the filter is applied: '.$none->describe());
    }

    /**
     * A used token under a source id already taken is refused and takes nothing.
     */
    public function test_a_used_token_under_a_source_id_already_taken_is_refused_and_takes_nothing(): void
    {
        $reference = 'sandbox-used-taken-'.AffiniPayHarness::randomPart();
        $taken = $this->api()->post('/v1/charges', ['amount' => 100, 'currency' => 'USD', 'method' => $this->sandbox()['savedCardId'], 'auto_capture' => true, 'source_id' => $reference, 'data' => ['systemReference' => $reference]], $this->secretKey());
        $this->assertTrue($taken->succeeded(), $taken->describe());

        $answer = $this->api()->post('/v1/charges', ['amount' => 100, 'currency' => 'USD', 'method' => $this->given('usedTokenId'), 'auto_capture' => true, 'source_id' => $reference], $this->secretKey());
        $read = $this->plugin()->readCharge($reference);

        $this->assertTrue($answer->hasCode('resource_exists') || $answer->hasCode('no_payment_method'), 'Which refusal is given first is what this case shows: '.$answer->describe());
        $this->assertInstanceOf(PaymentCharge::class, $read);
        $this->assertSame($taken->record()['id'] ?? null, $read->companyReference, 'Either way the first charge stands under the id, which the plugin reads again.');
    }

    /**
     * A source id nothing was made under is not found.
     */
    public function test_a_source_id_nothing_was_made_under_is_not_found(): void
    {
        $read = $this->api()->get('/v1/transactions/source-id', ['id' => 'sandbox-never-'.AffiniPayHarness::randomPart()], $this->secretKey());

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
        $reference = 'sandbox-used-'.AffiniPayHarness::randomPart();

        $answer = $this->api()->post('/v1/charges', ['amount' => 100, 'currency' => 'USD', 'method' => $this->given('usedTokenId'), 'auto_capture' => true, 'source_id' => $reference], $this->secretKey());

        $this->assertSame([422, true], [$answer->status, $answer->hasCode('no_payment_method')], $answer->describe());
        $this->assertSame(404, $this->api()->get('/v1/transactions/source-id', ['id' => $reference], $this->secretKey())->status, 'A token refused takes nothing and keeps nothing.');
    }

    /**
     * A declined test card is refused with its code and its transaction is kept under its source id.
     */
    public function test_a_declined_test_card_is_refused_with_its_code_and_its_transaction_is_kept_under_its_source_id(): void
    {
        $reference = 'sandbox-declined-'.AffiniPayHarness::randomPart();

        $answer = $this->api()->post('/v1/charges', ['amount' => 100, 'currency' => 'USD', 'method' => $this->given('declinedCardId'), 'auto_capture' => true, 'source_id' => $reference], $this->secretKey());
        $kept = $this->api()->get('/v1/transactions/source-id', ['id' => $reference], $this->secretKey());

        $this->assertSame(422, $answer->status, $answer->describe());
        $this->assertTrue(GatewayRecords::isDecline((string) $answer->firstCode()), $answer->describe());
        $this->assertSame('FAILED', $kept->record()['status'] ?? null, $kept->describe());
    }

    /**
     * An event the account was sent is read back by its id with its type, and processing reports from it.
     */
    public function test_an_event_the_account_was_sent_is_read_back_by_its_id_with_its_type_and_processing_reports_from_it(): void
    {
        $id = $this->given('eventId');
        $answer = $this->api()->get('/v1/events/'.$id, [], $this->secretKey());
        $event = GatewayEvent::fromArray($answer->body ?? []);
        $now = $this->app->make(ClockInterface::class)->now();
        $stored = new IncomingWebhook((string) json_encode(['id' => $id, 'type' => $this->given('eventType')]), 'application/json', [], $now);

        $proof = $this->plugin()->verifyWithSender($stored);
        $processed = $this->plugin()->handle($stored);

        $this->assertNotNull($event, $answer->describe());
        $this->assertSame([$id, $this->given('eventType')], [$event->id, $event->type]);
        $this->assertInstanceOf(WebhookVerification::class, $proof);
        $this->assertSame(WebhookVerificationStatus::Verified, $proof->status, 'Asking back proves the event by its id and its type alone.');
        $this->assertInstanceOf(WebhookResult::class, $processed);
        $own = $event->report($now);
        if ($own !== null && $event->refundOf() === null) {
            $this->assertEquals([$own], $processed->reports, 'Processing reports the gateway\'s copy of the event.');
        }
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
        foreach (['usedTokenId', 'declinedCardId', 'eventId', 'eventType', 'chargeMadeElsewhereId'] as $key) {
            if (is_string($sandbox[$key] ?? null)) {
                $more[$key] = $sandbox[$key];
            }
        }

        return ['settings' => $settings, 'savedCardId' => $sandbox['savedCardId'], 'more' => $more];
    }
}
