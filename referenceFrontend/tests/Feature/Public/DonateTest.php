<?php

declare(strict_types=1);

namespace Tests\Feature\Public;

use App\Services\Admin\AdminFeedback;
use App\Services\Purchases\KeptPurchase;
use App\Services\Purchases\PurchaseSessions;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Checkout\CheckoutTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CheckoutWayBack;
use Tests\Support\CreditAnswers;
use Tests\Support\ItemAnswers as S;
use Tests\Support\RefundStates;

/**
 * The public Donate page and the page after the payment (docs/design.md PAY-18), with the client faked:
 * the donation items anyone may give, drawn with a button for each set price and, where the giver chooses,
 * an amount, how often and Give; a visitor's name and address asked once, a person signed in asked
 * nothing; the press that starts the purchase under its key and goes to the checkout page; a refusal
 * drawn in the server's words with what was typed kept; and the page after in each state.
 */
final class DonateTest extends CheckoutTestCase
{
    private const string PURCHASE_SECRET = 'aDonationPurchaseSecretThatNoBrowserHolds01';

    private string $purchaseId;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->purchaseId = A::id('donationPurchase');
        $this->api->fallback('GET', '/api/v1/organization', 200, ['etag' => '"r9f067e64ff6e2313b3faa0f01f280a15"', 'name' => 'Sample Organization', 'timeZone' => 'UTC', 'currency' => 'USD', 'securityContact' => null, 'headline' => '', 'introduction' => '', 'reasonsToJoin' => null, 'aboutTeaching' => null, 'ageBands' => [0, 16, 18], 'notSet' => [], 'waitlistMode' => 'everyone', 'calendarFeedAddress' => 'https://server.example.org/api/v1/calendarFeed', 'readsAccessCards' => false, 'checkoutChallengeRequired' => false, 'referralsOn' => false, 'doorUnlockMaxSeconds' => 28800, 'gravatarEnabled' => true, 'feedbackButton' => true, 'adminMessageSender' => 'The admins', 'adminMessageSentAs' => 'organization']);
    }

    /**
     * A donation item anyone may give.
     *
     * @param  string  $word  Its id's word.
     * @param  string  $name  Its name.
     * @param  list<array<string, mixed>>  $prices  Its prices.
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @return array<string, mixed>
     */
    private static function donation(string $word, string $name, array $prices, array $fields = []): array
    {
        return S::item($word, $name, ['donation' => true, 'numbered' => false, 'units' => null, 'freeUnits' => null, 'waitlistLength' => null, 'takenBy' => 'anyone',
            'description' => 'Keeps the lights on.', 'prices' => $prices, ...$fields]);
    }

    /**
     * A price of a donation.
     *
     * @param  string  $word  Its id's word.
     * @param  string  $term  Its term.
     * @param  ?int  $cents  Its amount; null where the giver chooses.
     * @return array<string, mixed>
     */
    private static function price(string $word, string $term, ?int $cents): array
    {
        return ['id' => A::id($word), 'etag' => '"r16e3909f8d35ce045ea1815843ad5cb1"', 'term' => $term, 'price' => $cents === null ? null : S::money($cents), 'offered' => true];
    }

    /**
     * The items listItems answers.
     *
     * @param  list<array<string, mixed>>  $items  The items.
     */
    private function listing(array $items): void
    {
        $this->api->answer('GET', '/api/v1/items', 200, A::list($items));
    }

    /**
     * A purchase of a donation, as readPurchase and startItemPurchase answer it.
     *
     * @param  string  $state  Where it stands.
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @return array<string, mixed>
     */
    private function purchase(string $state = 'open', array $fields = []): array
    {
        $money = S::money(2500);

        return CreditAnswers::purchase([
            'id' => $this->purchaseId,
            'etag' => '"rb195323f8ec90c3978cd4c95456ea961"', 'type' => 'item', 'state' => $state, 'expiresAt' => A::MOMENT,
            'subject' => ['type' => 'item', 'id' => A::id('fund'), 'etag' => '"rce9746a6f4f697e62f62a22118c1b653"', 'name' => 'Space fund'], 'quantity' => 1,
            'price' => ['lines' => [['type' => 'donation', 'forId' => A::id('fund'), 'words' => 'Space fund, monthly', 'listPrice' => $money,
                'adjustments' => [], 'beforeTax' => $money, 'taxes' => [], 'total' => $money]], 'beforeTax' => $money, 'tax' => S::money(0), 'total' => $money],
            'discountCodeApplied' => false, 'paymentUnderWay' => false, 'savesMethod' => true, 'checkoutUse' => 'recurringCharges', 'agreements' => [], 'checkoutId' => null,
            'made' => $state === 'completed' ? [['type' => 'recurringItem', 'id' => A::id('recurring'), 'etag' => '"r902a420f2400d5a8aa608ee355b766dd"']] : [],
            'unfulfilledReason' => $state === 'unfulfilled' ? 'The donation was withdrawn while the payment went through.' : null,
            'refund' => null,
            'createdAt' => A::MOMENT, 'completedAt' => $state === 'completed' ? A::MOMENT : null, 'canceledAt' => null, ...$fields,
        ]);
    }

    /**
     * What startPurchaseCheckout answers.
     *
     * @return array<string, mixed>
     */
    private function checkoutStarted(): array
    {
        return ['checkout' => ['etag' => '"rc47ebe36fdc9d1952bb347085a68c5e8"', ...$this->checkout('open', null, self::fields(), true, 2500), 'purpose' => 'purchase', 'purchaseId' => $this->purchaseId], 'secret' => self::SECRET];
    }

    /**
     * Keep the purchase in this browser's session, as the press keeps it.
     */
    private function keepPurchase(): void
    {
        $this->withSession([PurchaseSessions::SESSION => [$this->purchaseId => (new KeptPurchase($this->purchaseId, self::PURCHASE_SECRET, false, 'giver@example.org'))->toArray()]]);
    }

    public function test_a_sentence_a_write_flashed_is_said_before_the_pages_head_though_the_page_draws_none_of_its_own(): void
    {
        $this->listing([self::donation('fund', 'Space fund', [self::price('fundOnce', 'once', 500)])]);

        $html = (string) $this->withSession([AdminFeedback::DONE => 'Thank you. Your gift was received.'])->get('/donate')->assertOk()->getContent();

        $this->assertSame(1, substr_count($html, 'data-mh-notice data-testid="done">Thank you. Your gift was received.</div>'));
        $this->assertLessThan(strpos($html, '<h1'), strpos($html, 'Thank you. Your gift was received.'));
    }

    public function test_donate_draws_a_button_for_each_set_price_with_its_words_and_asks_a_visitors_name_and_address_once(): void
    {
        $this->listing([self::donation('fund', 'Space fund', [self::price('fundOnce', 'once', 500), self::price('fundMonthly', 'monthly', 500)])]);

        $page = $this->get('/donate')->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $html = (string) $page->getContent();

        $this->assertSame(['true'], [$this->api->callsTo('GET', '/api/v1/items')[0]['query']['donation'] ?? null]);
        $this->assertInOrder($html, ['Your name', 'name="name"', 'Email address', 'name="email"', 'Space fund', 'Keeps the lights on.',
            '>Give $5.00</button>', '>Give $5.00 monthly</button>', 'Charged on this day each month until you stop it.',
            'Stop it at any time by signing in. With no sign-in yet, a separate email lets you set one up.']);
        $this->assertStringContainsString('value="'.A::id('fund').':'.A::id('fundOnce').'"', $html);
        $this->assertStringContainsString('value="'.A::id('fund').':'.A::id('fundMonthly').'"', $html);
        $this->assertSame(1, substr_count($html, 'name="email"'), 'The address is asked once for the page.');
        $this->assertStringNotContainsString('name="amount', $html);
    }

    public function test_each_donation_shows_its_first_picture_beside_its_name_and_a_visitor_is_given_it_to_keep_for_a_year(): void
    {
        $picture = static fn (string $word): array => ['id' => A::id($word), 'type' => 'jpeg', 'sizeBytes' => 4096, 'width' => 640, 'height' => 480];
        $this->listing([
            self::donation('fund', 'Space fund', [self::price('fundOnce', 'once', 500)], ['pictures' => [$picture('fundPic'), $picture('fundPic2')]]),
            self::donation('jar', 'Tip jar', [self::price('jarOnce', 'once', null)]),
        ]);

        $html = (string) $this->get('/donate')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#<img class="mh-donate-head__picture" src="'.preg_quote(url('/store/pictures/'.A::id('fund').'/'.A::id('fundPic')), '#').'" width="640" height="480" alt=""\s+data-testid="donatePicture">\s*<div>\s*<h3 class="h4 mb-1">Space fund</h3>\s*<p class="mb-2" data-testid="donateDescription">Keeps the lights on.</p>#', $html);
        $this->assertSame(1, substr_count($html, 'data-testid="donatePicture"'), 'A donation with no picture shows none.');
        $this->assertStringNotContainsString(A::id('fundPic2'), $html);

        $path = '/api/v1/items/'.A::id('fund').'/pictures/'.A::id('fundPic');
        $this->api->answerFile('GET', $path, "\xFF\xD8\xFFsample", 'image/jpeg', 'picture.jpg');
        $answer = $this->get('/store/pictures/'.A::id('fund').'/'.A::id('fundPic'))->assertOk();
        $this->assertSame("\xFF\xD8\xFFsample", $answer->getContent());
        $answer->assertHeader('Content-Type', 'image/jpeg')->assertHeader('Cache-Control', 'immutable, max-age=31536000, public');
        $this->assertCount(1, $this->api->callsTo('GET', $path));
    }

    public function test_a_visitor_asking_for_a_picture_of_an_item_they_may_not_see_is_not_found(): void
    {
        $this->api->answer('GET', '/api/v1/items/'.A::id('locker').'/pictures/'.A::id('lockerPic'), 404, A::refusal('notFound', 'There is no such item.'));

        $this->get('/store/pictures/'.A::id('locker').'/'.A::id('lockerPic'))->assertNotFound()->assertDontSee('There is no such item.');
    }

    public function test_a_donation_with_several_amounts_on_one_term_draws_a_button_for_each_in_the_order_answered(): void
    {
        $this->listing([self::donation('snacks', 'Snacks for the space', [self::price('snackA', 'once', 100), self::price('snackB', 'once', 150), self::price('snackC', 'once', 200), self::price('snackD', 'once', 500)])]);

        $html = (string) $this->get('/donate')->assertOk()->getContent();

        $this->assertInOrder($html, ['Snacks for the space', '>Give $1.00</button>', '>Give $1.50</button>', '>Give $2.00</button>', '>Give $5.00</button>']);
        $this->assertSame(4, substr_count($html, 'data-testid="donateGive"'));
    }

    public function test_each_button_of_a_donation_with_three_one_time_amounts_buys_its_own_amount(): void
    {
        $this->listing([self::donation('snacks', 'Snacks for the space', [self::price('snackA', 'once', 100), self::price('snackB', 'once', 150), self::price('snackC', 'once', 200)])]);
        $this->api->answer('POST', '/api/v1/items/'.A::id('snacks').'/purchases', 201, ['purchase' => $this->purchase(), 'secret' => self::PURCHASE_SECRET]);
        $this->api->answer('GET', '/api/v1/paymentPlugins', 200, $this->plugins());
        $this->api->answer('POST', '/api/v1/purchases/'.$this->purchaseId.'/checkouts', 201, $this->checkoutStarted());

        $html = (string) $this->get('/donate')->assertOk()->getContent();
        $words = ['snackA' => '$1.00', 'snackB' => '$1.50', 'snackC' => '$2.00'];
        foreach ($words as $word => $amount) {
            $this->assertStringContainsString('value="'.A::id('snacks').':'.A::id($word).'" data-testid="donateGive">Give '.$amount.'</button>', $html);
        }
        foreach (array_keys($words) as $press => $word) {
            $this->post('/donate', ['idempotencyKey' => str_repeat((string) $press, 32), 'price' => A::id('snacks').':'.A::id($word), 'name' => 'Sample Giver', 'email' => 'giver@example.org'])
                ->assertRedirect('/checkout/'.$this->checkoutId);
        }

        $sent = array_map(static fn (array $call): mixed => $call['body']['itemPriceId'] ?? null, $this->api->callsTo('POST', '/api/v1/items/'.A::id('snacks').'/purchases'));
        $this->assertSame([A::id('snackA'), A::id('snackB'), A::id('snackC')], $sent);
    }

    public function test_where_the_giver_chooses_with_two_terms_the_page_offers_an_amount_one_time_and_monthly_and_give(): void
    {
        $this->listing([self::donation('fund', 'Space fund', [self::price('fundOnce', 'once', null), self::price('fundMonthly', 'monthly', null)])]);

        $html = (string) $this->get('/donate')->assertOk()->getContent();

        $this->assertInOrder($html, ['Amount', 'name="amount['.A::id('fund').']"', 'How often', 'One time', 'Monthly', '>Give</button>', 'Charged on this day each month']);
        $this->assertSame(2, substr_count($html, 'name="chosenPrice['.A::id('fund').']"'));
        $this->assertStringContainsString('value="'.A::id('fundOnce').'"', $html);
        $this->assertStringContainsString('value="'.A::id('fundMonthly').'"', $html);
    }

    public function test_no_link_stops_a_donation_and_its_old_address_is_not_found(): void
    {
        $this->get('/donate/stop?secret=aSecretOfALinkThatNoLongerExists0123456789')->assertNotFound();
        $this->get('/donate/stop/'.A::id('holding'))->assertNotFound();

        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/linkSessions'), 'Nothing is exchanged.');
    }

    public function test_where_the_giver_chooses_with_one_term_the_page_draws_no_choice_and_says_nothing_of_a_month(): void
    {
        $this->listing([self::donation('fund', 'Space fund', [self::price('fundOnce', 'once', null)])]);

        $html = (string) $this->get('/donate')->assertOk()->getContent();

        $this->assertStringContainsString('<input type="hidden" name="chosenPrice['.A::id('fund').']" value="'.A::id('fundOnce').'">', $html);
        $this->assertStringNotContainsString('How often', $html);
        $this->assertStringNotContainsString('Charged on this day each month', $html);
        $this->assertStringContainsString('>Give</button>', $html);
    }

    public function test_an_item_no_visitor_may_give_and_one_that_is_no_donation_are_left_out_and_with_none_the_page_says_so(): void
    {
        $this->listing([
            self::donation('members', 'Members fund', [self::price('membersOnce', 'once', 500)], ['takenBy' => 'membersInGoodStanding']),
            self::donation('hidden', 'Hidden fund', [self::price('hiddenOnce', 'once', 500)], ['offered' => false]),
        ]);

        $html = (string) $this->get('/donate')->assertOk()->getContent();

        $this->assertStringContainsString('No donations are offered right now.', $html);
        $this->assertStringNotContainsString('Members fund', $html);
        $this->assertStringNotContainsString('Hidden fund', $html);
        $this->assertStringNotContainsString('<button', (string) strstr((string) strstr($html, '<main'), '</main>', true), 'The page draws no button; the header\'s theme menu is the shell\'s.');
    }

    public function test_a_person_signed_in_is_asked_no_name_or_address_and_the_press_sends_neither(): void
    {
        $this->signInAsMember();
        $this->listing([self::donation('fund', 'Space fund', [self::price('fundMonthly', 'monthly', 500)])]);
        $this->api->answer('POST', '/api/v1/items/'.A::id('fund').'/purchases', 201, ['purchase' => $this->purchase(), 'secret' => self::PURCHASE_SECRET]);
        $this->api->answer('GET', '/api/v1/paymentPlugins', 200, $this->plugins());
        $this->api->answer('POST', '/api/v1/purchases/'.$this->purchaseId.'/checkouts', 201, $this->checkoutStarted());

        $html = (string) $this->get('/donate')->assertOk()->getContent();
        $this->assertStringNotContainsString('name="email"', $html);
        $this->assertStringNotContainsString('name="name"', $html);
        $this->post('/donate', ['idempotencyKey' => str_repeat('ab', 16), 'price' => A::id('fund').':'.A::id('fundMonthly'), 'name' => 'Never Sent'])->assertRedirect('/checkout/'.$this->checkoutId);

        $this->assertSame(['itemPriceId' => A::id('fundMonthly')], $this->api->callsTo('POST', '/api/v1/items/'.A::id('fund').'/purchases')[0]['body'] ?? null);
    }

    public function test_the_press_of_a_set_price_starts_the_purchase_under_its_key_and_goes_to_the_checkout_page(): void
    {
        $this->api->answer('POST', '/api/v1/items/'.A::id('fund').'/purchases', 201, ['purchase' => $this->purchase(), 'secret' => self::PURCHASE_SECRET]);
        $this->api->answer('GET', '/api/v1/paymentPlugins', 200, $this->plugins());
        $this->api->answer('POST', '/api/v1/purchases/'.$this->purchaseId.'/checkouts', 201, $this->checkoutStarted());

        $this->post('/donate', ['idempotencyKey' => str_repeat('ab', 16), 'price' => A::id('fund').':'.A::id('fundMonthly'), 'name' => 'Sample Giver', 'email' => ' giver@example.org '])
            ->assertStatus(303)->assertRedirect('/checkout/'.$this->checkoutId);

        $start = $this->api->callsTo('POST', '/api/v1/items/'.A::id('fund').'/purchases')[0];
        $this->assertSame(['itemPriceId' => A::id('fundMonthly'), 'name' => 'Sample Giver', 'email' => 'giver@example.org'], $start['body']);
        $this->assertSame(str_repeat('ab', 16), $start['headers']['Idempotency-Key']);
        $checkout = $this->api->callsTo('POST', '/api/v1/purchases/'.$this->purchaseId.'/checkouts')[0];
        $this->assertSame(['secret' => self::PURCHASE_SECRET, 'pluginId' => $this->pluginId, 'expectedTotal' => ['amount' => 2500, 'currency' => 'USD']], CheckoutWayBack::without($checkout['body']));
        $this->assertNotSame(str_repeat('ab', 16), $checkout['headers']['Idempotency-Key'], 'The checkout has a key of its own.');
        $kept = session(PurchaseSessions::SESSION);
        $this->assertIsArray($kept);
        $this->assertSame(self::PURCHASE_SECRET, $kept[$this->purchaseId]['secret'] ?? null);
    }

    public function test_while_a_check_is_asked_donate_draws_it_once_with_every_give_disabled_and_the_press_sends_its_answer(): void
    {
        $this->api->answer('GET', '/api/v1/organization', 200, ['etag' => '"rd54925ce55869cd2125fc8c6b9d6e87b"', ...A::organization('UTC'), 'checkoutChallengeRequired' => true, 'referralsOn' => false, 'doorUnlockMaxSeconds' => 28800, 'gravatarEnabled' => true, 'feedbackButton' => true, 'adminMessageSender' => 'The admins', 'adminMessageSentAs' => 'organization']);
        $this->listing([self::donation('fund', 'Space fund', [self::price('fundOnce', 'once', 500), self::price('fundMonthly', 'monthly', 500)])]);
        $this->api->answer('GET', '/api/v1/checkoutState', 200, ['etag' => '"raa1b696ce9a629835a50633010c1199c"', 'state' => 'challenged', 'challenge' => ['challengeId' => 'aChallengeId', 'parameters' => [
            'scriptUrl' => 'https://checks.example.net/api.js', 'widgetClass' => 'service-check', 'renderFunction' => 'checks.render', 'siteKey' => 'aSiteKey',
        ]], 'pausedAt' => null, 'pauseCause' => null]);
        $this->api->answer('POST', '/api/v1/items/'.A::id('fund').'/purchases', 201, ['purchase' => $this->purchase(), 'secret' => self::PURCHASE_SECRET]);
        $this->api->answer('GET', '/api/v1/paymentPlugins', 200, $this->plugins());
        $this->api->answer('POST', '/api/v1/purchases/'.$this->purchaseId.'/checkouts', 201, $this->checkoutStarted());

        $page = $this->get('/donate')->assertOk();
        $this->post('/donate', ['price' => A::id('fund').':'.A::id('fundOnce'), 'name' => 'Sample Giver', 'email' => 'giver@example.org', 'challengeAnswer' => 'aChallengeId.aToken'])->assertRedirect('/checkout/'.$this->checkoutId);

        $html = (string) $page->getContent();
        $this->assertSame(1, substr_count($html, 'data-mh-challenge="aChallengeId"'));
        $this->assertSame(2, substr_count($html, 'disabled data-mh-challenge-pay'), 'Each Give waits for the check.');
        $this->assertStringContainsString("script-src 'self' https://checks.example.net", (string) $page->headers->get('Content-Security-Policy'));
        $this->assertSame('aChallengeId.aToken', $this->api->callsTo('POST', '/api/v1/purchases/'.$this->purchaseId.'/checkouts')[0]['body']['challengeAnswer'] ?? null);
    }

    public function test_give_sends_the_amount_typed_in_minor_units_and_the_price_of_the_term_chosen(): void
    {
        $this->api->answer('POST', '/api/v1/items/'.A::id('fund').'/purchases', 201, ['purchase' => $this->purchase(), 'secret' => self::PURCHASE_SECRET]);
        $this->api->answer('GET', '/api/v1/paymentPlugins', 200, $this->plugins());
        $this->api->answer('POST', '/api/v1/purchases/'.$this->purchaseId.'/checkouts', 201, $this->checkoutStarted());

        $this->post('/donate', ['idempotencyKey' => str_repeat('ab', 16), 'chosen' => A::id('fund'), 'amount' => [A::id('fund') => '25', A::id('other') => '9'],
            'chosenPrice' => [A::id('fund') => A::id('fundMonthly')], 'name' => 'Sample Giver', 'email' => 'giver@example.org'])->assertRedirect('/checkout/'.$this->checkoutId);

        $this->assertSame(['itemPriceId' => A::id('fundMonthly'), 'amount' => 2500, 'name' => 'Sample Giver', 'email' => 'giver@example.org'], $this->api->callsTo('POST', '/api/v1/items/'.A::id('fund').'/purchases')[0]['body'] ?? null);
    }

    public function test_an_amount_that_is_none_is_refused_before_anything_is_sent_with_what_was_typed_kept(): void
    {
        $this->listing([self::donation('fund', 'Space fund', [self::price('fundOnce', 'once', null)])]);

        $this->post('/donate', ['idempotencyKey' => str_repeat('ab', 16), 'chosen' => A::id('fund'), 'amount' => [A::id('fund') => 'lots'], 'chosenPrice' => [A::id('fund') => A::id('fundOnce')],
            'name' => 'Sample Giver', 'email' => 'giver@example.org'])->assertRedirect('/donate');
        $html = (string) $this->get('/donate')->getContent();

        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/items/'.A::id('fund').'/purchases'));
        $this->assertStringContainsString('Enter an amount greater than zero', $html);
        $this->assertStringContainsString('value="lots"', $html);
        $this->assertStringContainsString('value="Sample Giver"', $html);
    }

    public function test_a_refusal_of_the_start_is_drawn_in_the_servers_words_with_what_was_typed_kept(): void
    {
        $this->listing([self::donation('fund', 'Space fund', [self::price('fundOnce', 'once', 500)])]);
        $this->api->answer('POST', '/api/v1/items/'.A::id('fund').'/purchases', 400, A::refusal('malformed', 'Check the email address.', ['email' => 'Enter an email address.']));

        $this->post('/donate', ['idempotencyKey' => str_repeat('ab', 16), 'price' => A::id('fund').':'.A::id('fundOnce'), 'name' => 'Sample Giver', 'email' => 'not an address'])->assertRedirect('/donate');
        $html = (string) $this->get('/donate')->getContent();

        $this->assertStringContainsString('Check the email address.', $html);
        $this->assertStringContainsString('Enter an email address.', $html);
        $this->assertStringContainsString('value="not an address"', $html);
        $this->assertStringContainsString('value="Sample Giver"', $html);
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/purchases/'.$this->purchaseId.'/checkouts'));
    }

    public function test_a_monthly_gift_refused_as_an_account_exists_offers_to_sign_in_and_come_back_or_to_ask_for_a_link(): void
    {
        $this->listing([self::donation('fund', 'Space fund', [self::price('fundMonthly', 'monthly', 900)])]);
        $words = 'An account with this email address exists already. Sign in, with your password or a link sent to that address, and continue as yourself.';
        $this->api->answer('POST', '/api/v1/items/'.A::id('fund').'/purchases', 409, A::refusal('accountExists', $words));

        $this->post('/donate', ['idempotencyKey' => str_repeat('cd', 16), 'price' => A::id('fund').':'.A::id('fundMonthly'), 'name' => 'Sample Giver', 'email' => 'giver@example.org'])->assertRedirect('/donate');
        $html = (string) $this->get('/donate')->getContent();

        $this->assertStringContainsString($words, $html);
        $this->assertStringContainsString('data-testid="donateSignIn"', $html);
        $this->assertStringContainsString('href="/signIn?returnTo=%2Fdonate"', $html);
        $this->assertStringContainsString('data-testid="donateForgotPassword"', $html);
        $this->assertStringContainsString('value="giver@example.org"', $html);
    }

    public function test_the_page_after_a_completed_donation_thanks_the_giver(): void
    {
        $this->keepPurchase();
        $this->api->answer('GET', '/api/v1/purchases/'.$this->purchaseId, 200, $this->purchase('completed'));

        $this->get('/donate/'.$this->purchaseId)->assertOk()->assertSee('Thank you. Your receipt is on its way to your email.')->assertDontSee('data-testid="donationPay"', false);
        $this->assertSame(self::PURCHASE_SECRET, $this->api->callsTo('GET', '/api/v1/purchases/'.$this->purchaseId)[0]['query']['secret'] ?? null);
    }

    public function test_the_page_after_an_expired_donation_says_nothing_was_charged_and_offers_to_start_again(): void
    {
        $this->keepPurchase();
        $this->api->answer('GET', '/api/v1/purchases/'.$this->purchaseId, 200, $this->purchase('expired'));

        $html = (string) $this->get('/donate/'.$this->purchaseId)->assertOk()->getContent();

        $this->assertStringContainsString('Nothing was charged.', $html);
        $this->assertMatchesRegularExpression('#<a[^>]*href="/donate"[^>]*>Start again</a>#', $html);
    }

    public function test_the_page_after_an_unfulfilled_donation_with_no_refund_answered_says_the_servers_words_alone(): void
    {
        $this->keepPurchase();
        $this->api->answer('GET', '/api/v1/purchases/'.$this->purchaseId, 200, $this->purchase('unfulfilled'));

        $this->get('/donate/'.$this->purchaseId)->assertOk()->assertSee('The donation was withdrawn while the payment went through.')
            ->assertDontSee('data-testid="donationRefund"', false);
    }

    #[DataProvider('refundStates')]
    public function test_the_page_after_an_unfulfilled_donation_says_where_the_money_is_as_the_server_says(string $state, string $words): void
    {
        $this->keepPurchase();
        $this->api->answer('GET', '/api/v1/purchases/'.$this->purchaseId, 200, $this->purchase('unfulfilled', ['refund' => RefundStates::refund($state)]));

        $this->get('/donate/'.$this->purchaseId)->assertOk()->assertSeeInOrder(['The donation was withdrawn while the payment went through.', $words]);
    }

    public function test_the_page_after_while_the_payment_goes_through_says_so_and_offers_no_button(): void
    {
        $this->keepPurchase();
        $this->api->answer('GET', '/api/v1/purchases/'.$this->purchaseId, 200, $this->purchase('open', ['paymentUnderWay' => true]));

        $this->get('/donate/'.$this->purchaseId)->assertOk()->assertSee('Your payment is still going through.')->assertDontSee('data-testid="donationPay"', false);
    }

    public function test_the_page_after_an_open_donation_offers_to_pay_it_as_the_joinings_page_does(): void
    {
        $this->keepPurchase();
        $this->api->answer('GET', '/api/v1/purchases/'.$this->purchaseId, 200, $this->purchase());
        $this->api->answer('GET', '/api/v1/checkoutState', 200, ['etag' => '"r5d7f72c13f447cacb0b2be99e18f7c76"', 'state' => 'open', 'challenge' => null, 'pausedAt' => null, 'pauseCause' => null]);
        $this->api->answer('GET', '/api/v1/paymentPlugins', 200, $this->plugins());
        $this->api->answer('POST', '/api/v1/purchases/'.$this->purchaseId.'/checkouts', 201, $this->checkoutStarted());

        $this->get('/donate/'.$this->purchaseId)->assertOk()->assertSee('Space fund, monthly')->assertSee('Give $25.00');
        $this->post('/donate/'.$this->purchaseId.'/checkouts', ['idempotencyKey' => str_repeat('cd', 16), 'shownTotal' => '2500 USD'])->assertRedirect('/checkout/'.$this->checkoutId);

        $this->assertSame(str_repeat('cd', 16), $this->api->callsTo('POST', '/api/v1/purchases/'.$this->purchaseId.'/checkouts')[0]['headers']['Idempotency-Key']);
    }

    public function test_a_givers_credit_is_shown_below_the_total_and_give_carries_what_is_due(): void
    {
        $this->keepPurchase();
        $this->api->answer('GET', '/api/v1/purchases/'.$this->purchaseId, 200, $this->purchase('open', ['creditApplied' => ['amount' => 1000, 'currency' => 'USD'], 'amountDue' => ['amount' => 1500, 'currency' => 'USD']]));
        $this->api->answer('GET', '/api/v1/checkoutState', 200, ['etag' => '"r5d7f72c13f447cacb0b2be99e18f7c76"', 'state' => 'open', 'challenge' => null, 'pausedAt' => null, 'pauseCause' => null]);

        $this->get('/donate/'.$this->purchaseId)->assertOk()->assertSeeInOrder(['Total', '$25.00', 'Credit', '−$10.00', 'You pay', '$15.00', 'name="shownTotal" value="1500 USD"', 'Give $15.00'], false);
    }

    public function test_a_signed_in_givers_credit_that_covers_the_gift_completes_it_with_no_checkout(): void
    {
        $this->signInAsMember();
        $this->api->answer('POST', '/api/v1/items/'.A::id('fund').'/purchases', 201, ['purchase' => $this->purchase('open', ['creditApplied' => ['amount' => 2500, 'currency' => 'USD'], 'amountDue' => ['amount' => 0, 'currency' => 'USD']]), 'secret' => self::PURCHASE_SECRET]);
        $this->api->answer('POST', '/api/v1/purchases/'.$this->purchaseId.'/complete', 200, $this->purchase('completed'));

        $this->post('/donate', ['idempotencyKey' => str_repeat('ab', 16), 'price' => A::id('fund').':'.A::id('fundMonthly')])->assertStatus(303)->assertRedirect('/donate/'.$this->purchaseId);

        $this->assertSame(['secret' => self::PURCHASE_SECRET], $this->api->callsTo('POST', '/api/v1/purchases/'.$this->purchaseId.'/complete')[0]['body']);
        $this->assertSame($this->purchase('open')['etag'], $this->api->callsTo('POST', '/api/v1/purchases/'.$this->purchaseId.'/complete')[0]['headers']['If-Match'] ?? null, 'It is completed with the tag of the purchase as its start answered it.');
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/purchases/'.$this->purchaseId.'/checkouts'), 'No checkout is started.');
    }

    public function test_credit_that_came_to_cover_the_gift_is_given_with_no_card_and_never_draws_give_nothing(): void
    {
        $this->keepPurchase();
        $covered = ['creditApplied' => ['amount' => 2500, 'currency' => 'USD'], 'amountDue' => ['amount' => 0, 'currency' => 'USD']];
        $this->api->answer('GET', '/api/v1/purchases/'.$this->purchaseId, 200, $this->purchase('open', $covered));
        $this->api->answer('GET', '/api/v1/checkoutState', 200, ['etag' => '"r5d7f72c13f447cacb0b2be99e18f7c76"', 'state' => 'open', 'challenge' => null, 'pausedAt' => null, 'pauseCause' => null]);

        $html = (string) $this->get('/donate/'.$this->purchaseId)->assertOk()->getContent();
        $this->assertStringContainsString('Give with your credit', $html);
        $this->assertStringNotContainsString('Give $0', $html);
        $this->assertStringNotContainsString('data-testid="donationPayForm"', $html);

        $this->api->answer('POST', '/api/v1/purchases/'.$this->purchaseId.'/complete', 200, $this->purchase('completed', $covered));
        $this->post('/donate/'.$this->purchaseId.'/checkouts', ['etag' => '"rTestTag"', 'idempotencyKey' => str_repeat('ef', 16)])->assertStatus(303)->assertRedirect('/donate/'.$this->purchaseId);
        $this->assertSame(['secret' => self::PURCHASE_SECRET], $this->api->callsTo('POST', '/api/v1/purchases/'.$this->purchaseId.'/complete')[0]['body']);
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/purchases/'.$this->purchaseId.'/checkouts'), 'No checkout is started.');
    }

    public function test_a_gift_paid_with_credit_says_so_and_that_its_receipt_is_on_its_way(): void
    {
        $this->keepPurchase();
        $this->api->answer('GET', '/api/v1/purchases/'.$this->purchaseId, 200, $this->purchase('completed', ['creditApplied' => ['amount' => 2500, 'currency' => 'USD'], 'amountDue' => ['amount' => 0, 'currency' => 'USD']]));

        $this->get('/donate/'.$this->purchaseId)->assertOk()->assertSee('Thank you. It was paid with your credit, and your receipt is on its way to your email.');
    }

    public function test_while_a_check_is_asked_the_donations_form_draws_it_with_give_disabled_and_the_press_sends_its_answer(): void
    {
        $this->keepPurchase();
        $this->api->answer('GET', '/api/v1/purchases/'.$this->purchaseId, 200, $this->purchase());
        $this->api->answer('GET', '/api/v1/checkoutState', 200, ['etag' => '"raa1b696ce9a629835a50633010c1199c"', 'state' => 'challenged', 'challenge' => ['challengeId' => 'aChallengeId', 'parameters' => [
            'scriptUrl' => 'https://checks.example.net/api.js', 'widgetClass' => 'service-check', 'renderFunction' => 'checks.render', 'siteKey' => 'aSiteKey',
        ]], 'pausedAt' => null, 'pauseCause' => null]);
        $this->api->answer('GET', '/api/v1/paymentPlugins', 200, $this->plugins());
        $this->api->answer('POST', '/api/v1/purchases/'.$this->purchaseId.'/checkouts', 201, $this->checkoutStarted());

        $page = $this->get('/donate/'.$this->purchaseId)->assertOk();
        $this->post('/donate/'.$this->purchaseId.'/checkouts', ['shownTotal' => '2500 USD', 'challengeAnswer' => 'aChallengeId.aToken'])->assertRedirect('/checkout/'.$this->checkoutId);

        $html = (string) $page->getContent();
        $this->assertStringContainsString('data-mh-challenge="aChallengeId"', $html);
        $this->assertStringContainsString('&quot;siteKey&quot;:&quot;aSiteKey&quot;', $html);
        $this->assertMatchesRegularExpression('#disabled data-mh-challenge-pay\s+data-testid="donationPay"#', $html);
        $this->assertStringContainsString("script-src 'self' https://checks.example.net;", (string) $page->headers->get('Content-Security-Policy'));
        $this->assertSame('aChallengeId.aToken', $this->api->callsTo('POST', '/api/v1/purchases/'.$this->purchaseId.'/checkouts')[0]['body']['challengeAnswer'] ?? null);
    }

    public function test_a_donation_this_browser_did_not_start_cannot_be_found_here(): void
    {
        $this->get('/donate/'.$this->purchaseId)->assertNotFound()->assertSee('This donation cannot be found here');

        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/purchases/'.$this->purchaseId));
    }

    public function test_the_public_menu_has_donate_and_marks_it_on_its_page(): void
    {
        $this->listing([]);

        $html = (string) $this->get('/donate')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#<a[^>]*href="[^"]*/donate"[^>]*aria-current="page"[^>]*>(<span[^>]*>)?Donate(</span>)?</a>#', $html);
    }

    public function test_no_view_of_donate_shows_service_take_or_buy(): void
    {
        $files = glob(dirname(__DIR__, 3).'/resources/views/public/donate/*.blade.php') ?: [];
        $this->assertNotSame([], $files);
        foreach ($files as $file) {
            $shown = (string) preg_replace('/\{\{--.*?--\}\}|@use\([^)]*\)|@php.*?@endphp|\{\{.*?\}\}|<[^>]*>/s', ' ', (string) file_get_contents($file));
            $this->assertDoesNotMatchRegularExpression('/\b(service|services|take|takes|taken|buy|buys|bought)\b/i', $shown, basename($file).' shows no such word.');
        }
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

    /**
     * Each place the server says the money is, with the sentence drawn for it.
     *
     * @return array<string, array{string, string}>
     */
    public static function refundStates(): array
    {
        return RefundStates::states();
    }

    /**
     * The two uses a purchase's checkout can be for, with whether it saves the card entered.
     *
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function purchaseUses(): array
    {
        return ['a single payment' => ['singlePayments', false], 'a recurring charge' => ['recurringCharges', true]];
    }

    #[DataProvider('purchaseUses')]
    public function test_the_donations_page_draws_and_its_press_starts_at_the_plugins_offered_for_the_purchases_checkout_use(string $use, bool $saves): void
    {
        $this->keepPurchase();
        $this->api->answer('GET', '/api/v1/purchases/'.$this->purchaseId, 200, $this->purchase('open', ['checkoutUse' => $use, 'savesMethod' => $saves]));
        $this->api->answer('GET', '/api/v1/paymentPlugins', 200, $this->twoPlugins());
        $this->api->answer('POST', '/api/v1/purchases/'.$this->purchaseId.'/checkouts', 201, $this->checkoutStarted());

        $page = (string) $this->get('/donate/'.$this->purchaseId)->assertOk()->getContent();
        $this->assertStringContainsString('<legend class="form-label">Pay with</legend>', $page);
        $this->assertStringContainsString('name="pluginId['.($saves ? 'save' : 'pay').']" value="'.$this->pluginId.'" checked', $page);
        $this->post('/donate/'.$this->purchaseId.'/checkouts', ['idempotencyKey' => str_repeat('cd', 16), 'shownTotal' => '2500 USD', 'pluginId' => [$saves ? 'save' : 'pay' => A::id('secondPlugin')]])->assertRedirect('/checkout/'.$this->checkoutId);

        $this->assertSame([['use' => $use], ['use' => $use]], array_column($this->api->callsTo('GET', '/api/v1/paymentPlugins'), 'query'), 'The page and the press each ask the use the purchase gives.');
        $this->assertSame(A::id('secondPlugin'), $this->api->callsTo('POST', '/api/v1/purchases/'.$this->purchaseId.'/checkouts')[0]['body']['pluginId'] ?? null);
    }
}
