<?php

declare(strict_types=1);

namespace Tests\Feature\Links;

use App\Http\Controllers\Public\Sessions\WaitlistWords;
use App\Services\Checkout\CheckoutWords;
use App\Services\Links\LinkTokens;
use Carbon\CarbonImmutable;
use Dom\HTMLDocument;
use Tests\Feature\Checkout\CheckoutTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;
use Tests\Support\CreditAnswers;
use Tests\Support\PricingLevelAnswers;

/**
 * The ways to pay of "Take the seat" on the page a waiting list's link opens (docs/design.md PAY-4,
 * EVT-31), with the client faked: drawn from the use the session names for its seats' checkout, both
 * plugins in order with the first chosen; the press sends the one chosen to the checkout of the seat; a
 * choice no longer offered takes nothing, and the place's page says so in the server's words; one
 * plugin, a seat free to the visitor, or a session that names no use, draws nothing.
 */
final class WaitlistPlacePayWithTest extends CheckoutTestCase
{
    private const string LINK_TOKEN = 'theWaitlistLinksOwnToken';

    private const string PURCHASE_SECRET = 'aWaitlistPurchaseSecretOfAtLeastOneHundredTwentyEight';

    private string $entryId;

    private string $sessionId;

    private string $purchaseId;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->entryId = A::id('entry');
        $this->sessionId = A::id('event');
        $this->purchaseId = A::id('purchase');
        $this->withSession([LinkTokens::SESSION => ['waitlistEntry '.$this->entryId => ['token' => self::LINK_TOKEN, 'type' => 'waitlistEntry', 'recordId' => $this->entryId, 'expiresAt' => time() + 900]]]);
    }

    public function test_take_the_seat_draws_pay_with_above_its_button_with_both_plugins_in_order(): void
    {
        $this->scriptPlace();
        $this->api->respond('GET', '/api/v1/paymentPlugins', 200, $this->twoPlugins());

        $take = $this->take();

        $this->assertInOrder($take, ['name="name"', '<legend class="form-label">Pay with</legend>', 'name="pluginId[pay]" value="'.$this->pluginId.'" checked', 'Sample payments',
            'name="pluginId[pay]" value="'.A::id('secondPlugin').'"', 'Second payments', '>'.WaitlistWords::TAKE.'</button>']);
        $this->assertSame([['use' => 'singlePayments']], array_column($this->api->callsTo('GET', '/api/v1/paymentPlugins'), 'query'));
    }

    public function test_the_press_sends_the_plugin_chosen_to_the_checkout_of_the_seat(): void
    {
        $this->api->respond('POST', '/api/v1/sessionWaitlistEntries/'.$this->entryId.'/purchases', 201, ['purchase' => $this->purchase(), 'secret' => self::PURCHASE_SECRET]);
        $this->scriptCheckout($this->twoPlugins());

        $this->post('/waitlist/'.$this->entryId.'/purchases', ['idempotencyKey' => str_repeat('e', 32), 'name' => 'Sample Visitor', ...self::chose()])
            ->assertRedirect('/checkout/'.$this->checkoutId);

        $this->assertSame([['use' => 'singlePayments']], array_column($this->api->callsTo('GET', '/api/v1/paymentPlugins'), 'query'));
        $this->assertSame(A::id('secondPlugin'), $this->api->callsTo('POST', '/api/v1/purchases/'.$this->purchaseId.'/checkouts')[0]['body']['pluginId'] ?? null);
    }

    public function test_a_choice_no_longer_offered_takes_nothing_and_the_place_says_so_with_the_choice_offered_now(): void
    {
        $this->api->respond('POST', '/api/v1/sessionWaitlistEntries/'.$this->entryId.'/purchases', 201, ['purchase' => $this->purchase(), 'secret' => self::PURCHASE_SECRET]);
        $this->scriptCheckout($this->plugins());
        // Nothing is taken, so the place is read again as the server answers it then: the seat still offered.
        $this->scriptPlace();
        $this->api->respond('GET', '/api/v1/paymentPlugins', 200, $this->plugins());

        $this->post('/waitlist/'.$this->entryId.'/purchases', ['idempotencyKey' => str_repeat('e', 32), 'name' => 'Sample Visitor', ...self::chose()])
            ->assertRedirect('/waitlist/'.$this->entryId);

        $this->assertSame([], array_values(array_filter($this->api->callsBesideTheOrganization(), static fn (array $call): bool => $call['method'] !== 'GET')), 'The offer is not taken.');
        $page = (string) $this->get('/waitlist/'.$this->entryId)->assertOk()->getContent();
        $this->assertInOrder($page, [CheckoutWords::NOT_OFFERED, 'data-testid="waitlistTake"', '>'.WaitlistWords::TAKE.'</button>']);
        $this->assertStringNotContainsString(A::id('secondPlugin'), $page, 'Take the seat offers what the server offers now.');
    }

    public function test_a_seat_free_to_a_visitor_draws_no_choice_and_reads_no_plugins(): void
    {
        $this->scriptPlace(true, ['member' => C::money(0), 'nonmember' => C::money(0), 'materialsFee' => null]);

        $take = $this->take();

        $this->assertStringNotContainsString('pluginId[', $take);
        $this->assertStringNotContainsString('pluginUse[', $take, 'The press sends no choice.');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/paymentPlugins'));
    }

    public function test_one_plugin_offered_draws_no_choice(): void
    {
        $this->scriptPlace();
        $this->api->respond('GET', '/api/v1/paymentPlugins', 200, $this->plugins());

        $this->assertStringNotContainsString('pluginId[', $this->take());
    }

    public function test_an_event_that_names_no_use_draws_no_choice_and_reads_no_plugins(): void
    {
        $this->scriptPlace(false);

        $this->assertStringNotContainsString('pluginId[', $this->take());
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/paymentPlugins'));
    }

    /**
     * Script the place, with a seat offered to it alone, and its session.
     *
     * @param  bool  $names  Whether the session names the use of its seats' checkout.
     * @param  ?array<string, mixed>  $prices  The session's prices; null for the class's own.
     */
    private function scriptPlace(bool $names = true, ?array $prices = null): void
    {
        $this->api->respond('GET', '/api/v1/sessionWaitlistEntries/'.$this->entryId, 200, [
            'id' => $this->entryId,
            'etag' => '"r72ea550f27ad7180f468be481fe36acb"', 'session' => ['id' => $this->sessionId, 'etag' => '"rd0e1bf7d0f605637a8f41a45468e17fb"', 'name' => 'Sample class'], 'quantity' => 1, 'state' => 'offered', 'position' => 1,
            'offerExpiresAt' => CarbonImmutable::now('UTC')->addMinutes(30)->format(C::MOMENT), 'offerShared' => false, 'createdAt' => A::MOMENT,
        ]);
        $this->scriptEvent($names, $prices);
    }

    /**
     * Script readSession's answer for the place's session, a priced class a week away.
     *
     * @param  bool  $names  Whether it names the use of its seats' checkout.
     * @param  ?array<string, mixed>  $prices  Its prices; null for the class's own.
     */
    private function scriptEvent(bool $names, ?array $prices = null): void
    {
        $this->api->respond('GET', '/api/v1/sessions/'.$this->sessionId, 200, C::session('event', 'Sample class', CarbonImmutable::now('UTC')->startOfDay()->addDays(7)->setTime(14, 0),
            ['dateOfBirthAsked' => false, ...($names ? ['checkoutUse' => 'singlePayments', 'savesMethod' => false] : []), ...($prices === null ? [] : ['pricingLevels' => PricingLevelAnswers::one($prices['member'] ?? null, $prices['nonmember'] ?? null, $prices['materialsFee'] ?? null)])]));
    }

    /**
     * What Take the seat sends for the second plugin chosen: the use its set was drawn from, and the plugin.
     *
     * @return array<string, array<string, string>>
     */
    private static function chose(): array
    {
        return ['pluginUse' => ['pay' => 'singlePayments'], 'pluginId' => ['pay' => A::id('secondPlugin')]];
    }

    /**
     * Script what the press reads and starts once the seat is held: the purchase, the plugins offered and
     * the checkout.
     *
     * @param  array<string, mixed>  $plugins  What listPaymentPlugins answers.
     */
    private function scriptCheckout(array $plugins): void
    {
        $this->api->fallback('GET', '/api/v1/purchases/'.$this->purchaseId, 200, $this->purchase());
        $this->api->respond('GET', '/api/v1/paymentPlugins', 200, $plugins);
        $this->api->respond('POST', '/api/v1/purchases/'.$this->purchaseId.'/checkouts', 201, ['checkout' => [
            'etag' => '"rc47ebe36fdc9d1952bb347085a68c5e8"', ...$this->checkout('open', null, self::fields(), false, 3500), 'purpose' => 'purchase', 'purchaseId' => $this->purchaseId,
        ], 'secret' => self::SECRET]);
    }

    /**
     * A purchase of one seat, open and held for ten minutes, as the server answers it.
     *
     * @return array<string, mixed>
     */
    private function purchase(): array
    {
        $money = C::money(3500);

        return CreditAnswers::purchase([
            'id' => $this->purchaseId,
            'etag' => '"r2e337b9ad4c5ede8da054936f90ca8f4"', 'type' => 'registration', 'state' => 'open', 'expiresAt' => CarbonImmutable::now('UTC')->addMinutes(10)->format(C::MOMENT),
            'subject' => ['type' => 'event', 'id' => $this->sessionId, 'etag' => '"r16ab289c414dba66078714070e3319e7"', 'name' => 'Sample class'], 'quantity' => 1,
            'price' => ['lines' => [['type' => 'classSeat', 'forId' => $this->sessionId, 'words' => 'A seat', 'listPrice' => $money, 'adjustments' => [], 'beforeTax' => $money, 'taxes' => [], 'total' => $money]], 'beforeTax' => $money, 'tax' => C::money(0), 'total' => $money],
            'discountCodeApplied' => false, 'paymentUnderWay' => false, 'savesMethod' => false, 'checkoutUse' => 'singlePayments', 'agreements' => [], 'checkoutId' => null, 'made' => [], 'unfulfilledReason' => null, 'refund' => null,
            'createdAt' => A::MOMENT, 'completedAt' => null, 'canceledAt' => null,
        ]);
    }

    /**
     * The place's Take the seat, as its page draws it.
     */
    private function take(): string
    {
        return self::element((string) $this->get('/waitlist/'.$this->entryId)->assertOk()->getContent(), 'waitlistTake');
    }

    /**
     * The element of a page with this test id, as the page draws it.
     *
     * @param  string  $html  The page.
     * @param  string  $testid  The element's test id.
     */
    private static function element(string $html, string $testid): string
    {
        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $element = $document->querySelector('[data-testid="'.$testid.'"]');
        self::assertNotNull($element, 'The page draws '.$testid.'.');

        return $document->saveHtml($element);
    }

    /**
     * Assert that the parts are in the page in this order.
     *
     * @param  string  $html  The page or a part of it.
     * @param  list<string>  $parts  The parts, in order.
     */
    private function assertInOrder(string $html, array $parts): void
    {
        $at = 0;
        foreach ($parts as $part) {
            $found = strpos($html, $part, $at);
            $this->assertNotFalse($found, 'In order: '.$part);
            $at = $found + strlen($part);
        }
    }
}
