<?php

declare(strict_types=1);

namespace Tests\Feature\Public;

use App\Http\Controllers\Public\Donations\ShowDonate;
use App\Services\Checkout\CheckoutWords;
use Tests\Feature\Checkout\CheckoutTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CreditAnswers;
use Tests\Support\ItemAnswers as S;

/**
 * The ways to pay on the Donate page (docs/design.md PAY-4, PAY-18), with the client faked: where the
 * payment settings offer more than one payment plugin, the form draws them once at its top, from what
 * the offered prices it shows say their checkout asks, one set for the gifts paid once and one for those
 * that save the card, each read once for the page; the press sends the one chosen to the checkout of the
 * purchase it opens, and a choice no longer offered sends nothing and says so; one plugin, or prices that
 * say nothing of their checkout, draw nothing.
 */
final class DonatePayWithTest extends CheckoutTestCase
{
    private const string PURCHASE_SECRET = 'aDonationPurchaseSecretThatNoBrowserHolds01';

    private string $purchaseId;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->purchaseId = A::id('donationPurchase');
        $this->api->fallback('GET', '/api/v1/organization', 200, ['etag' => '"r9f067e64ff6e2313b3faa0f01f280a15"', 'name' => 'Sample Organization', 'timeZone' => 'UTC', 'currency' => 'USD', 'securityContact' => null, 'headline' => '', 'introduction' => '', 'reasonsToJoin' => null, 'aboutTeaching' => null, 'aboutMembership' => null, 'postalAddress' => [], 'ageBands' => [0, 16, 18], 'notSet' => [], 'waitlistMode' => 'everyone', 'calendarFeedUrl' => 'https://server.example.org/api/v1/calendarFeed', 'readsAccessCards' => false, 'challengeRequired' => false, 'referralsOn' => false, 'doorUnlockMaxSeconds' => 28800, 'gravatarEnabled' => true, 'feedbackButton' => true, 'adminMessageSender' => 'The admins', 'sessionTerms' => ['registrationClosesHoursBefore' => 0, 'pricingLevelChangeAllowed' => false, 'cancelHoursBefore' => 24, 'cancellationFeePercent' => 100, 'keepsMaterialsFee' => false, 'reviewsAsked' => true], 'firstTermStartsWithinDays' => 60, 'adminMessageSentAs' => 'organization']);
    }

    public function test_one_type_of_gift_draws_pay_with_at_the_top_of_the_form_with_both_plugins_in_order_and_the_first_chosen(): void
    {
        $this->listing([self::donation('fund', [self::price('fundOnce', 'once', 500, true)])]);
        $this->api->respond('GET', '/api/v1/paymentPlugins', 200, $this->twoPlugins());

        $html = (string) $this->get('/donate')->assertOk()->getContent();

        $this->assertInOrder($html, ['data-testid="donateForm"', '<legend class="form-label">Pay with</legend>',
            'name="pluginId[pay]" value="'.$this->pluginId.'" checked', 'Sample payments', 'name="pluginId[pay]" value="'.A::id('secondPlugin').'"', 'Second payments', 'Your name', 'Space fund']);
        $this->assertSame([['use' => 'singlePayments']], array_column($this->api->callsTo('GET', '/api/v1/paymentPlugins'), 'query'));
        $this->assertStringNotContainsString('pluginId[save]', $html);
    }

    public function test_both_types_of_gift_draw_a_set_for_each_with_its_legend_each_use_read_once_for_the_page(): void
    {
        $this->listing([
            self::donation('fund', [self::price('fundOnce', 'once', 500, true), self::price('fundMonthly', 'monthly', 500, true)]),
            self::donation('tools', [self::price('toolsOnce', 'once', 2000, true), self::price('toolsMonthly', 'monthly', null, true)]),
        ]);
        $this->api->respond('GET', '/api/v1/paymentPlugins', 200, $this->twoPlugins());

        $html = (string) $this->get('/donate')->assertOk()->getContent();

        $this->assertInOrder($html, [
            '<legend class="form-label">'.ShowDonate::ONE_TIME_LEGEND.'</legend>', 'name="pluginId[pay]" value="'.$this->pluginId.'" checked', 'name="pluginId[pay]" value="'.A::id('secondPlugin').'"',
            '<legend class="form-label">'.ShowDonate::RECURRING_LEGEND.'</legend>', 'name="pluginId[save]" value="'.$this->pluginId.'" checked', 'name="pluginId[save]" value="'.A::id('secondPlugin').'"',
            'Space fund',
        ]);
        $this->assertSame([['use' => 'singlePayments'], ['use' => 'recurringCharges']], array_column($this->api->callsTo('GET', '/api/v1/paymentPlugins'), 'query'));
        $this->assertStringNotContainsString('>Pay with</legend>', $html);
    }

    public function test_the_press_sends_the_plugin_chosen_to_the_checkout_of_the_purchase_it_opens(): void
    {
        $this->api->respond('POST', '/api/v1/items/'.A::id('fund').'/purchases', 201, ['purchase' => $this->purchase(), 'secret' => self::PURCHASE_SECRET]);
        $this->api->respond('GET', '/api/v1/paymentPlugins', 200, $this->twoPlugins());
        $this->api->respond('POST', '/api/v1/purchases/'.$this->purchaseId.'/checkouts', 201, $this->checkoutStarted());

        $this->post('/donate', ['idempotencyKey' => str_repeat('ab', 16), 'price' => A::id('fund').':'.A::id('fundOnce'), 'name' => 'Sample Giver', 'email' => 'giver@example.org',
            ...self::sets(), 'pluginId' => ['pay' => A::id('secondPlugin'), 'save' => $this->pluginId]])->assertRedirect('/checkout/'.$this->checkoutId);

        $this->assertSame([['use' => 'singlePayments']], array_column($this->api->callsTo('GET', '/api/v1/paymentPlugins'), 'query'));
        $this->assertSame(A::id('secondPlugin'), $this->api->callsTo('POST', '/api/v1/purchases/'.$this->purchaseId.'/checkouts')[0]['body']['pluginId'] ?? null, 'The set of the checkout the purchase asks is read.');
    }

    public function test_the_form_sends_back_the_use_of_each_set_and_the_set_of_each_price(): void
    {
        $this->listing([self::donation('fund', [self::price('fundOnce', 'once', 500, true), self::price('fundMonthly', 'monthly', 500, true)])]);
        $this->api->respond('GET', '/api/v1/paymentPlugins', 200, $this->twoPlugins());

        $html = (string) $this->get('/donate')->assertOk()->getContent();

        foreach (['pluginUse[pay]" value="singlePayments"', 'pluginUse[save]" value="recurringCharges"', 'pluginSet['.A::id('fundOnce').']" value="pay"', 'pluginSet['.A::id('fundMonthly').']" value="save"'] as $field) {
            $this->assertStringContainsString('name="'.$field, $html);
        }
    }

    public function test_a_choice_no_longer_offered_opens_nothing_and_says_so_on_the_form_with_the_choice_offered_now(): void
    {
        $this->api->respond('POST', '/api/v1/items/'.A::id('fund').'/purchases', 201, ['purchase' => $this->purchase(), 'secret' => self::PURCHASE_SECRET]);
        $this->api->respond('GET', '/api/v1/paymentPlugins', 200, $this->plugins());
        $this->listing([self::donation('fund', [self::price('fundOnce', 'once', 500, true)])]);
        $this->api->respond('GET', '/api/v1/paymentPlugins', 200, $this->plugins());

        $this->post('/donate', ['idempotencyKey' => str_repeat('ab', 16), 'price' => A::id('fund').':'.A::id('fundOnce'), 'name' => 'Sample Giver', 'email' => 'giver@example.org',
            ...self::sets(), 'pluginId' => ['pay' => A::id('secondPlugin')]])->assertRedirect('/donate');
        $html = (string) $this->get('/donate')->assertOk()->getContent();

        $this->assertSame([], array_values(array_filter($this->api->callsBesideTheOrganization(), static fn (array $call): bool => $call['method'] !== 'GET')), 'No gift is opened.');
        $this->assertInOrder($html, [CheckoutWords::NOT_OFFERED, 'data-testid="donateForm"']);
        $this->assertStringNotContainsString(A::id('secondPlugin'), $html, 'The form offers what the server offers now.');
    }

    public function test_a_choice_of_the_set_of_another_type_of_gift_is_not_checked(): void
    {
        $this->api->respond('POST', '/api/v1/items/'.A::id('fund').'/purchases', 201, ['purchase' => $this->purchase(), 'secret' => self::PURCHASE_SECRET]);
        $this->api->respond('GET', '/api/v1/paymentPlugins', 200, $this->twoPlugins());
        $this->api->respond('POST', '/api/v1/purchases/'.$this->purchaseId.'/checkouts', 201, $this->checkoutStarted());

        $this->post('/donate', ['idempotencyKey' => str_repeat('ab', 16), 'price' => A::id('fund').':'.A::id('fundOnce'), 'name' => 'Sample Giver', 'email' => 'giver@example.org',
            ...self::sets(), 'pluginId' => ['pay' => A::id('secondPlugin'), 'save' => A::id('gonePlugin')]])->assertRedirect('/checkout/'.$this->checkoutId);

        $this->assertSame([['use' => 'singlePayments']], array_column($this->api->callsTo('GET', '/api/v1/paymentPlugins'), 'query'), 'Only the set of the gift given is read.');
    }

    public function test_where_only_one_set_draws_a_choice_it_reads_pay_with(): void
    {
        $this->listing([self::donation('fund', [self::price('fundOnce', 'once', 500, true), self::price('fundMonthly', 'monthly', 500, true)])]);
        $this->api->respond('GET', '/api/v1/paymentPlugins', 200, $this->twoPlugins());
        $this->api->respond('GET', '/api/v1/paymentPlugins', 200, $this->plugins());

        $html = (string) $this->get('/donate')->assertOk()->getContent();

        $this->assertInOrder($html, ['<legend class="form-label">Pay with</legend>', 'name="pluginId[pay]" value="'.A::id('secondPlugin').'"']);
        $this->assertStringNotContainsString(ShowDonate::ONE_TIME_LEGEND, $html);
        $this->assertStringNotContainsString('pluginId[save]', $html);
    }

    public function test_one_plugin_offered_draws_no_choice(): void
    {
        $this->listing([self::donation('fund', [self::price('fundOnce', 'once', 500, true), self::price('fundMonthly', 'monthly', 500, true)])]);
        $this->api->respond('GET', '/api/v1/paymentPlugins', 200, $this->plugins());

        $html = (string) $this->get('/donate')->assertOk()->getContent();

        $this->assertStringNotContainsString('pluginId[', $html);
        $this->assertStringNotContainsString('<legend class="form-label">Pay', $html);
    }

    public function test_prices_that_say_nothing_of_their_checkout_draw_no_choice_and_read_no_plugins(): void
    {
        $this->listing([self::donation('fund', [self::price('fundOnce', 'once', 500, false), self::price('fundMonthly', 'monthly', 500, false)])]);

        $html = (string) $this->get('/donate')->assertOk()->getContent();

        $this->assertStringNotContainsString('pluginId[', $html);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/paymentPlugins'));
    }

    /**
     * What the form sends back beside the plugins chosen: the use of each set, and the set of each price.
     *
     * @return array<string, array<string, string>>
     */
    private static function sets(): array
    {
        return ['pluginUse' => ['pay' => 'singlePayments', 'save' => 'recurringCharges'], 'pluginSet' => [A::id('fundOnce') => 'pay', A::id('fundMonthly') => 'save']];
    }

    /**
     * A donation item anyone may give.
     *
     * @param  string  $word  Its id's word.
     * @param  list<array<string, mixed>>  $prices  Its prices.
     * @return array<string, mixed>
     */
    private static function donation(string $word, array $prices): array
    {
        return S::item($word, $word === 'fund' ? 'Space fund' : 'Tool fund', ['etag' => '"re82adafc929933824b8468990ea3d1c6"', 'donation' => true, 'numbered' => false, 'units' => null, 'freeUnits' => null, 'waitlistLength' => null, 'takenBy' => 'anyone',
            'description' => 'Keeps the lights on.', 'prices' => $prices]);
    }

    /**
     * A price of a donation, offered, with what its checkout asks where the answer says it: a single
     * payment once, and a recurring charge that saves the card monthly.
     *
     * @param  string  $word  Its id's word.
     * @param  string  $term  Its term.
     * @param  ?int  $cents  Its amount; null where the giver chooses.
     * @param  bool  $says  Whether the answer says what its checkout asks.
     * @return array<string, mixed>
     */
    private static function price(string $word, string $term, ?int $cents, bool $says): array
    {
        $recurs = $term !== 'once';

        return ['id' => A::id($word), 'etag' => '"r16e3909f8d35ce045ea1815843ad5cb1"', 'term' => $term, 'price' => $cents === null ? null : S::money($cents), 'offered' => true,
            ...($says ? ['checkoutUse' => $recurs ? 'recurringCharges' : 'singlePayments', 'savesMethod' => $recurs] : [])];
    }

    /**
     * The items listItems answers.
     *
     * @param  list<array<string, mixed>>  $items  The items.
     */
    private function listing(array $items): void
    {
        $this->api->respond('GET', '/api/v1/items', 200, A::list($items));
    }

    /**
     * A one-time gift's purchase, open, as startItemPurchase answers it.
     *
     * @return array<string, mixed>
     */
    private function purchase(): array
    {
        $money = S::money(500);

        return CreditAnswers::purchase([
            'id' => $this->purchaseId,
            'etag' => '"rb195323f8ec90c3978cd4c95456ea961"', 'type' => 'item', 'state' => 'open', 'expiresAt' => A::MOMENT,
            'subject' => ['type' => 'item', 'id' => A::id('fund'), 'etag' => '"rce9746a6f4f697e62f62a22118c1b653"', 'name' => 'Space fund'], 'quantity' => 1,
            'price' => ['lines' => [['type' => 'donation', 'forId' => A::id('fund'), 'words' => 'Space fund', 'listPrice' => $money,
                'adjustments' => [], 'beforeTax' => $money, 'taxes' => [], 'total' => $money]], 'beforeTax' => $money, 'tax' => S::money(0), 'total' => $money],
            'discountCodeApplied' => false, 'paymentUnderWay' => false, 'savesMethod' => false, 'checkoutUse' => 'singlePayments', 'agreements' => [], 'checkoutId' => null,
            'made' => [], 'unfulfilledReason' => null, 'refund' => null, 'createdAt' => A::MOMENT, 'completedAt' => null, 'canceledAt' => null,
        ]);
    }

    /**
     * What startPurchaseCheckout answers.
     *
     * @return array<string, mixed>
     */
    private function checkoutStarted(): array
    {
        return ['checkout' => ['etag' => '"rc47ebe36fdc9d1952bb347085a68c5e8"', ...$this->checkout('open', null, self::fields(), false, 500), 'purpose' => 'purchase', 'purchaseId' => $this->purchaseId], 'secret' => self::SECRET];
    }

    /**
     * Assert that the parts stand in the page in this order.
     *
     * @param  string  $html  The page.
     * @param  list<string>  $parts  What it holds, in order.
     */
    private function assertInOrder(string $html, array $parts): void
    {
        $at = 0;
        foreach ($parts as $part) {
            $found = strpos($html, $part, $at);
            $this->assertNotFalse($found, 'The page holds, in order: '.$part);
            $at = $found + strlen($part);
        }
    }
}
