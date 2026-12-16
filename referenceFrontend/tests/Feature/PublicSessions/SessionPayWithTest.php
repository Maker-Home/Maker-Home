<?php

declare(strict_types=1);

namespace Tests\Feature\PublicSessions;

use App\Http\Controllers\Public\Sessions\MemberSide;
use App\Http\Controllers\Public\Sessions\WaitlistWords;
use App\Services\Checkout\CheckoutWords;
use App\Support\Admin\FormFaults;
use Carbon\CarbonImmutable;
use Dom\HTMLDocument;
use Illuminate\Contracts\Session\Session;
use Tests\Feature\Checkout\CheckoutTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;
use Tests\Support\CreditAnswers;
use Tests\Support\PricingLevelAnswers;

/**
 * The ways to pay of the forms that open a purchase of seats and start its checkout in one press
 * (docs/design.md PAY-4, EVT-4, EVT-31, R524), with the client faked: the member's "Another card", shown
 * while it is chosen; the visitor's first step; "Take the seat" on the session's panel and on the page of
 * registrations. Each draws the plugins offered for the use the session names, both in order with the
 * first chosen, sends the one chosen to the checkout, sends nothing for a choice no longer offered and
 * says so in the server's words, and draws nothing for one plugin or a session that names no use.
 */
final class SessionPayWithTest extends CheckoutTestCase
{
    private const string PURCHASE_SECRET = 'aSeatPurchaseSecretOfAtLeastOneHundredTwentyEightBits';

    private string $sessionId;

    private string $entryId;

    private string $purchaseId;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->sessionId = A::id('event');
        $this->entryId = A::id('entry');
        $this->purchaseId = A::id('purchase');
    }

    public function test_the_members_register_draws_pay_with_under_another_card_shown_while_it_is_chosen(): void
    {
        $this->memberRegistering();
        $this->api->respond('GET', '/api/v1/paymentPlugins', 200, $this->twoPlugins());

        $side = $this->part('eventRegisterMember');

        $this->assertStringContainsString('name="pluginUse[pay]" value="singlePayments"', $side, 'The press checks the choice against the use it was drawn from.');
        $this->assertInOrder($side, ['value="saved" checked', 'value="another"', 'data-mh-shown-when="method:another"', '<legend class="form-label">'.MemberSide::PLUGIN_LEGEND.'</legend>',
            'name="pluginId[pay]" value="'.$this->pluginId.'" checked', 'Sample payments', 'name="pluginId[pay]" value="'.A::id('secondPlugin').'"', 'Second payments', 'Register and pay $160.00']);
        $this->assertSame([['use' => 'singlePayments']], array_column($this->api->callsTo('GET', '/api/v1/paymentPlugins'), 'query'));
    }

    public function test_another_card_sends_the_plugin_chosen_to_the_checkout_of_the_seat(): void
    {
        $this->signInAsMember();
        $this->api->respond('POST', '/api/v1/sessions/'.$this->sessionId.'/purchases', 201, ['purchase' => $this->purchase(), 'secret' => self::PURCHASE_SECRET]);
        $this->scriptCheckout($this->twoPlugins());

        $this->post('/sessions/'.$this->sessionId.'/registrations', ['idempotencyKey' => str_repeat('e', 32), 'method' => 'another', ...self::chose(A::id('secondPlugin'))])
            ->assertRedirect('/checkout/'.$this->checkoutId);

        $this->assertChoiceSent();
    }

    public function test_another_card_with_a_choice_no_longer_offered_opens_nothing_and_the_side_says_so_with_the_choice_offered_now(): void
    {
        $this->api->respond('POST', '/api/v1/sessions/'.$this->sessionId.'/purchases', 201, ['purchase' => $this->purchase(), 'secret' => self::PURCHASE_SECRET]);
        $this->scriptCheckout($this->plugins());
        $this->memberRegistering();
        $this->api->respond('GET', '/api/v1/paymentPlugins', 200, $this->plugins());

        $this->post('/sessions/'.$this->sessionId.'/registrations', ['idempotencyKey' => str_repeat('e', 32), 'method' => 'another', ...self::chose(A::id('secondPlugin'))])
            ->assertRedirect('http://localhost/sessions/'.$this->sessionId);

        $this->assertNothingSent();
        $side = $this->part('eventRegisterMember');
        $this->assertStringContainsString(CheckoutWords::NOT_OFFERED, $side);
        $this->assertStringNotContainsString(A::id('secondPlugin'), $side, 'The side offers what the server offers now.');
    }

    public function test_another_card_with_no_choice_while_two_are_offered_opens_nothing_and_asks_for_one(): void
    {
        $this->api->respond('POST', '/api/v1/sessions/'.$this->sessionId.'/purchases', 201, ['purchase' => $this->purchase(), 'secret' => self::PURCHASE_SECRET]);
        $this->scriptCheckout($this->twoPlugins());
        $this->memberRegistering();
        $this->api->respond('GET', '/api/v1/paymentPlugins', 200, $this->twoPlugins());

        // The page was drawn while one plugin was offered, so it sent no choice; a second is offered by the press.
        $this->post('/sessions/'.$this->sessionId.'/registrations', ['idempotencyKey' => str_repeat('e', 32), 'method' => 'another', 'pluginUse' => ['pay' => 'singlePayments']])
            ->assertRedirect('http://localhost/sessions/'.$this->sessionId);

        $this->assertNothingSent();
        $this->assertInOrder($this->part('eventRegisterMember'), [CheckoutWords::NOT_CHOSEN, '<legend class="form-label">'.MemberSide::PLUGIN_LEGEND.'</legend>', 'name="pluginId[pay]" value="'.A::id('secondPlugin').'"']);
    }

    public function test_another_card_with_no_choice_while_one_is_offered_sends_that_one(): void
    {
        $this->signInAsMember();
        $this->api->respond('POST', '/api/v1/sessions/'.$this->sessionId.'/purchases', 201, ['purchase' => $this->purchase(), 'secret' => self::PURCHASE_SECRET]);
        $this->scriptCheckout($this->plugins());

        $this->post('/sessions/'.$this->sessionId.'/registrations', ['idempotencyKey' => str_repeat('e', 32), 'method' => 'another', 'pluginUse' => ['pay' => 'singlePayments']])
            ->assertRedirect('/checkout/'.$this->checkoutId);

        $this->assertSame($this->pluginId, $this->api->callsTo('POST', '/api/v1/purchases/'.$this->purchaseId.'/checkouts')[0]['body']['pluginId'] ?? null);
    }

    public function test_the_members_register_with_one_plugin_draws_no_choice(): void
    {
        $this->memberRegistering();
        $this->api->respond('GET', '/api/v1/paymentPlugins', 200, $this->plugins());

        $this->assertStringNotContainsString('pluginId[', $this->part('eventRegisterMember'));
    }

    public function test_the_members_register_at_an_event_that_names_no_use_draws_no_choice_and_reads_no_plugins(): void
    {
        $this->memberRegistering(false);

        $this->assertStringNotContainsString('pluginId[', $this->part('eventRegisterMember'));
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/paymentPlugins'));
    }

    public function test_the_visitors_first_step_draws_pay_with_above_its_button(): void
    {
        $this->scriptEvent();
        $this->api->respond('GET', '/api/v1/paymentPlugins', 200, $this->twoPlugins());

        $side = $this->part('eventRegisterNonmember');

        $this->assertInOrder($side, ['name="emailConfirmation"', '<legend class="form-label">Pay with</legend>', 'name="pluginId[pay]" value="'.$this->pluginId.'" checked',
            'name="pluginId[pay]" value="'.A::id('secondPlugin').'"', 'data-testid="eventPurchaseButton"']);
        $this->assertStringNotContainsString('data-mh-shown-when', $side);
        $this->assertSame([['use' => 'singlePayments']], array_column($this->api->callsTo('GET', '/api/v1/paymentPlugins'), 'query'));
    }

    public function test_the_visitors_press_sends_the_plugin_chosen_to_the_checkout_of_the_seats(): void
    {
        $this->scriptEvent();
        $this->api->respond('POST', '/api/v1/sessions/'.$this->sessionId.'/purchases', 201, ['purchase' => $this->purchase(), 'secret' => self::PURCHASE_SECRET]);
        $this->scriptCheckout($this->twoPlugins());

        $this->post('/sessions/'.$this->sessionId.'/purchases', [...self::visitor(), ...self::chose(A::id('secondPlugin'))])->assertRedirect('/checkout/'.$this->checkoutId);

        $this->assertChoiceSent();
    }

    public function test_the_visitors_press_with_a_choice_no_longer_offered_holds_nothing_and_the_first_step_says_so_with_the_choice_offered_now(): void
    {
        $this->api->respond('POST', '/api/v1/sessions/'.$this->sessionId.'/purchases', 201, ['purchase' => $this->purchase(), 'secret' => self::PURCHASE_SECRET]);
        $this->scriptCheckout($this->plugins());
        $this->scriptEvent();
        $this->api->respond('GET', '/api/v1/paymentPlugins', 200, $this->plugins());

        $this->post('/sessions/'.$this->sessionId.'/purchases', [...self::visitor(), ...self::chose(A::id('secondPlugin'))])->assertRedirect('http://localhost/sessions/'.$this->sessionId);

        $this->assertNothingSent();
        $side = $this->part('eventRegisterNonmember');
        $this->assertInOrder($side, [CheckoutWords::NOT_OFFERED, 'name="emailConfirmation"', 'data-testid="eventPurchaseButton"']);
        $this->assertStringNotContainsString(A::id('secondPlugin'), $side, 'The first step offers what the server offers now.');
    }

    public function test_the_visitors_press_with_no_choice_while_two_are_offered_holds_nothing_and_asks_for_one(): void
    {
        $this->api->respond('POST', '/api/v1/sessions/'.$this->sessionId.'/purchases', 201, ['purchase' => $this->purchase(), 'secret' => self::PURCHASE_SECRET]);
        $this->scriptCheckout($this->twoPlugins());
        $this->scriptEvent();
        $this->api->respond('GET', '/api/v1/paymentPlugins', 200, $this->twoPlugins());

        $this->post('/sessions/'.$this->sessionId.'/purchases', [...self::visitor(), 'pluginUse' => ['pay' => 'singlePayments']])->assertRedirect('http://localhost/sessions/'.$this->sessionId);

        $this->assertNothingSent();
        $this->assertInOrder($this->part('eventRegisterNonmember'), [CheckoutWords::NOT_CHOSEN, '<legend class="form-label">Pay with</legend>', 'name="pluginId[pay]" value="'.A::id('secondPlugin').'"']);
    }

    public function test_the_visitors_press_with_no_choice_while_one_is_offered_sends_that_one(): void
    {
        $this->api->respond('POST', '/api/v1/sessions/'.$this->sessionId.'/purchases', 201, ['purchase' => $this->purchase(), 'secret' => self::PURCHASE_SECRET]);
        $this->scriptCheckout($this->plugins());

        $this->post('/sessions/'.$this->sessionId.'/purchases', [...self::visitor(), 'pluginUse' => ['pay' => 'singlePayments']])->assertRedirect('/checkout/'.$this->checkoutId);

        $this->assertSame($this->pluginId, $this->api->callsTo('POST', '/api/v1/purchases/'.$this->purchaseId.'/checkouts')[0]['body']['pluginId'] ?? null);
    }

    public function test_the_visitors_first_step_with_one_plugin_draws_no_choice(): void
    {
        $this->scriptEvent();
        $this->api->respond('GET', '/api/v1/paymentPlugins', 200, $this->plugins());

        $this->assertStringNotContainsString('pluginId[', $this->part('eventRegisterNonmember'));
    }

    public function test_the_visitors_first_step_at_an_event_that_names_no_use_draws_no_choice_and_reads_no_plugins(): void
    {
        $this->scriptEvent(false);

        $this->assertStringNotContainsString('pluginId[', $this->part('eventRegisterNonmember'));
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/paymentPlugins'));
    }

    public function test_take_the_seat_on_the_panel_draws_pay_with_above_its_button(): void
    {
        $this->memberOffered();
        $this->api->respond('GET', '/api/v1/paymentPlugins', 200, $this->twoPlugins());

        $form = $this->part('eventTakeSeat');

        $this->assertInOrder($form, ['<legend class="form-label">Pay with</legend>', 'name="pluginId[pay]" value="'.$this->pluginId.'" checked',
            'name="pluginId[pay]" value="'.A::id('secondPlugin').'"', '>'.WaitlistWords::TAKE.'</button>']);
        $this->assertStringNotContainsString('data-mh-shown-when', $form);
        $this->assertSame([['use' => 'singlePayments']], array_column($this->api->callsTo('GET', '/api/v1/paymentPlugins'), 'query'));
    }

    public function test_take_the_seat_sends_the_plugin_chosen_to_the_checkout_of_the_seat(): void
    {
        $this->signInAsMember();
        $this->api->respond('POST', '/api/v1/sessionWaitlistEntries/'.$this->entryId.'/purchases', 201, ['purchase' => $this->purchase(), 'secret' => self::PURCHASE_SECRET]);
        $this->scriptCheckout($this->twoPlugins());

        $this->post('/sessions/'.$this->sessionId.'/waitlist-entries/'.$this->entryId.'/purchases', ['idempotencyKey' => str_repeat('f', 32), ...self::chose(A::id('secondPlugin'))])
            ->assertRedirect('/checkout/'.$this->checkoutId);

        $this->assertChoiceSent();
    }

    public function test_take_the_seat_with_a_choice_no_longer_offered_takes_nothing_and_the_seat_is_still_offered_with_the_choice_offered_now(): void
    {
        // Were the offer taken, the server would end the place and hold the seat in an unpaid purchase. Nothing
        // is taken, so the session is read again as the server answers it then: the seat still offered.
        $this->api->respond('POST', '/api/v1/sessionWaitlistEntries/'.$this->entryId.'/purchases', 201, ['purchase' => $this->purchase(), 'secret' => self::PURCHASE_SECRET]);
        $this->scriptCheckout($this->plugins());
        $this->memberOffered();
        $this->api->respond('GET', '/api/v1/paymentPlugins', 200, $this->plugins());

        $this->post('/sessions/'.$this->sessionId.'/waitlist-entries/'.$this->entryId.'/purchases', ['idempotencyKey' => str_repeat('f', 32), ...self::chose(A::id('secondPlugin'))])
            ->assertRedirect('http://localhost/sessions/'.$this->sessionId);

        $this->assertNothingSent();
        $side = $this->part('eventRegisterMember');
        $this->assertInOrder($side, [CheckoutWords::NOT_OFFERED, 'data-testid="eventTakeSeat"', '>'.WaitlistWords::TAKE.'</button>']);
        $this->assertStringNotContainsString(A::id('secondPlugin'), $side, 'Take the seat offers what the server offers now.');
    }

    public function test_take_the_seat_on_the_panel_of_a_seat_free_to_the_member_draws_no_choice_and_reads_no_plugins(): void
    {
        $this->memberOffered(true, PricingLevelAnswers::one(C::money(0), C::money(22000), null));

        $form = $this->part('eventTakeSeat');

        $this->assertStringNotContainsString('pluginId[', $form);
        $this->assertStringNotContainsString('pluginUse[', $form, 'The press sends no choice.');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/paymentPlugins'));
    }

    public function test_take_the_seat_on_the_panel_with_one_plugin_draws_no_choice(): void
    {
        $this->memberOffered();
        $this->api->respond('GET', '/api/v1/paymentPlugins', 200, $this->plugins());

        $this->assertStringNotContainsString('pluginId[', $this->part('eventTakeSeat'));
    }

    public function test_take_the_seat_on_the_panel_at_an_event_that_names_no_use_draws_no_choice_and_reads_no_plugins(): void
    {
        $this->memberOffered(false);

        $this->assertStringNotContainsString('pluginId[', $this->part('eventTakeSeat'));
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/paymentPlugins'));
    }

    public function test_the_page_of_registrations_draws_pay_with_in_each_take_the_seat_each_use_read_once_for_the_page(): void
    {
        $this->registrationsOffering();
        $this->api->respond('GET', '/api/v1/paymentPlugins', 200, $this->twoPlugins());

        $html = (string) $this->get('/portal/registrations')->assertOk()->getContent();

        preg_match_all('#<form[^>]*data-testid="eventTakeSeat">.*?</form>#s', $html, $forms);
        $this->assertCount(2, $forms[0]);
        foreach ($forms[0] as $form) {
            $this->assertInOrder($form, ['<legend class="form-label">Pay with</legend>', 'name="pluginId[pay]" value="'.$this->pluginId.'" checked',
                'name="pluginId[pay]" value="'.A::id('secondPlugin').'"', '>'.WaitlistWords::TAKE.'</button>']);
        }
        $this->assertSame([['use' => 'singlePayments']], array_column($this->api->callsTo('GET', '/api/v1/paymentPlugins'), 'query'), 'One read for both offers.');
    }

    public function test_take_the_seat_on_the_page_of_registrations_sends_the_plugin_chosen(): void
    {
        $this->registrationsOffering();
        $this->api->respond('GET', '/api/v1/paymentPlugins', 200, $this->twoPlugins());
        [$action, $key] = $this->firstTakeSeat();
        $this->api->respond('POST', '/api/v1/sessionWaitlistEntries/'.A::id('one').'/purchases', 201, ['purchase' => $this->purchase(), 'secret' => self::PURCHASE_SECRET]);
        $this->scriptCheckout($this->twoPlugins());

        $this->post($action, ['idempotencyKey' => $key, ...self::chose(A::id('secondPlugin'))])->assertRedirect('/checkout/'.$this->checkoutId);

        $this->assertSame(A::id('secondPlugin'), $this->api->callsTo('POST', '/api/v1/purchases/'.$this->purchaseId.'/checkouts')[0]['body']['pluginId'] ?? null);
    }

    public function test_take_the_seat_on_the_page_of_registrations_with_a_choice_no_longer_offered_takes_nothing_and_says_so(): void
    {
        $this->registrationsOffering();
        // The page is drawn with two offered; by the press, the payment settings offer one.
        $this->api->respond('GET', '/api/v1/paymentPlugins', 200, $this->twoPlugins());
        $this->api->respond('GET', '/api/v1/paymentPlugins', 200, $this->plugins());
        [$action, $key] = $this->firstTakeSeat();
        $this->api->respond('POST', '/api/v1/sessionWaitlistEntries/'.A::id('one').'/purchases', 201, ['purchase' => $this->purchase(), 'secret' => self::PURCHASE_SECRET]);
        $this->scriptCheckout($this->plugins());

        $response = $this->post($action, ['idempotencyKey' => $key, ...self::chose(A::id('secondPlugin'))]);

        $response->assertRedirect('http://localhost/sessions/'.A::id('oneclass'));
        $this->assertNothingSent();
        $this->assertSame(CheckoutWords::NOT_OFFERED, FormFaults::fromSession($this->app->make(Session::class))->refusalFor(MemberSide::WAITLIST_FORM)?->message, 'The session\'s side draws it at its top.');
    }

    public function test_the_page_of_registrations_with_seats_free_to_the_member_draws_no_choice_and_reads_no_plugins(): void
    {
        $this->registrationsOffering(true, ['priceFor' => 'member', 'pricingLevels' => PricingLevelAnswers::one(C::money(0), C::money(22000), null)]);

        $html = (string) $this->get('/portal/registrations')->assertOk()->getContent();

        $this->assertStringContainsString('data-testid="eventTakeSeat"', $html);
        $this->assertStringNotContainsString('pluginId[', $html);
        $this->assertStringNotContainsString('pluginUse[', $html, 'The press sends no choice.');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/paymentPlugins'));
    }

    public function test_the_members_home_loads_the_script_that_shows_the_ways_to_pay_only_with_another_card_in_the_modal(): void
    {
        $this->signInAsMember();

        $this->assertStringContainsString('src="/assets/formFits.js?v=', (string) $this->get('/portal')->assertOk()->getContent());
    }

    public function test_the_page_of_registrations_with_one_plugin_draws_no_choice(): void
    {
        $this->registrationsOffering();
        $this->api->respond('GET', '/api/v1/paymentPlugins', 200, $this->plugins());

        $this->assertStringNotContainsString('pluginId[', (string) $this->get('/portal/registrations')->assertOk()->getContent());
    }

    public function test_the_page_of_registrations_with_events_that_name_no_use_draws_no_choice_and_reads_no_plugins(): void
    {
        $this->registrationsOffering(false);

        $this->assertStringNotContainsString('pluginId[', (string) $this->get('/portal/registrations')->assertOk()->getContent());
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/paymentPlugins'));
    }

    /**
     * The member signed in, at a class priced for members with a saved card and the server's quote.
     *
     * @param  bool  $names  Whether the session names the use of its seats' checkout.
     */
    private function memberRegistering(bool $names = true): void
    {
        $this->signInAsMember();
        $this->scriptEvent($names, ['priceFor' => 'member', 'pricingLevels' => PricingLevelAnswers::one(C::money(16000), C::money(22000), null), 'yours' => self::yours(true)]);
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/paymentMethods', 200, A::list([[
            'id' => A::id('method'), 'etag' => '"rf13cc6191e59b377f29526fb44504541"', 'personId' => A::id('signedIn'), 'plugin' => ['id' => 'samplePayments', 'etag' => '"r09d061d5849c65cbc3be16211ac9afa2"', 'name' => 'samplePayments'], 'type' => 'card',
            'brand' => 'visa', 'lastFour' => '4242', 'expiryMonth' => 12, 'expiryYear' => 2040, 'savedAt' => A::MOMENT, 'expiresBeforeNextRenewal' => false,
        ]]));
        $money = C::money(16000);
        $this->api->respond('POST', '/api/v1/quotePrice', 200, CreditAnswers::off($money, [
            'lines' => [['type' => 'classSeat', 'forId' => $this->sessionId, 'words' => 'A seat', 'listPrice' => $money, 'adjustments' => [], 'beforeTax' => $money, 'taxes' => [], 'total' => $money]],
            'beforeTax' => $money, 'tax' => C::money(0), 'total' => $money,
        ]));
    }

    /**
     * The member signed in, at a full class whose waiting list offers them a seat.
     *
     * @param  bool  $names  Whether the session names the use of its seats' checkout.
     * @param  ?list<array<string, mixed>>  $prices  The session's pricing levels; null for one level with a member's price above nothing.
     */
    private function memberOffered(bool $names = true, ?array $prices = null): void
    {
        $this->signInAsMember();
        $this->scriptEvent($names, [
            'etag' => '"ra1e0cc41c905218c11d5bb7b0e2de357"',
            'priceFor' => 'member', 'pricingLevels' => $prices ?? PricingLevelAnswers::one(C::money(16000), C::money(22000), null), 'waitlistMode' => 'inTurn',
            'seats' => ['limit' => 8, 'left' => 0, 'status' => 'full', 'waitlistOpen' => true, 'reservedForWaitlistUntil' => null],
            'yours' => [...self::yours(false, 'sessionFull', 'This session is full.'), 'waitlistEntry' => self::entry($this->entryId, $this->sessionId, 'Sample class')],
        ]);
    }

    /**
     * The member signed in, on the page of registrations, offered a seat at two classes.
     *
     * @param  bool  $names  Whether the sessions name the use of their seats' checkout.
     * @param  array<string, mixed>  $fields  Fields of both sessions in place of the defaults.
     */
    private function registrationsOffering(bool $names = true, array $fields = []): void
    {
        $this->signInAsMember();
        $starts = CarbonImmutable::now('UTC')->startOfDay()->addDays(7)->setTime(14, 0);
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/registrations', 200, A::list([]));
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/sessionWaitlistEntries', 200, A::list([
            self::entry(A::id('one'), A::id('oneclass'), 'One class'),
            self::entry(A::id('two'), A::id('twoclass'), 'Two class'),
        ]));
        $uses = [...($names ? ['checkoutUse' => 'singlePayments', 'savesMethod' => false] : []), ...$fields];
        $this->api->respond('GET', '/api/v1/sessions/'.A::id('oneclass'), 200, C::session('oneclass', 'One class', $starts, $uses));
        $this->api->respond('GET', '/api/v1/sessions/'.A::id('twoclass'), 200, C::session('twoclass', 'Two class', $starts->addDays(1), $uses));
    }

    /**
     * The action and the key of the first "Take the seat" on the page of registrations.
     *
     * @return array{0: string, 1: string}
     */
    private function firstTakeSeat(): array
    {
        $html = (string) $this->get('/portal/registrations')->assertOk()->getContent();
        if (preg_match('#<form method="post" action="([^"]+)"[^>]*data-testid="eventTakeSeat">.*?name="idempotencyKey" value="([0-9a-f]{32})"#s', $html, $found) !== 1) {
            $this->fail('The page draws Take the seat.');
        }

        return [$found[1], $found[2]];
    }

    /**
     * Script readSession's answer: a class a week away, priced, registered for here.
     *
     * @param  bool  $names  Whether it names the use of its seats' checkout.
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     */
    private function scriptEvent(bool $names = true, array $fields = []): void
    {
        $starts = CarbonImmutable::now('UTC')->startOfDay()->addDays(7)->setTime(14, 0);
        $this->api->respond('GET', '/api/v1/sessions/'.$this->sessionId, 200, C::session('event', 'Sample class', $starts, [
            'dateOfBirthAsked' => false, ...($names ? ['checkoutUse' => 'singlePayments', 'savesMethod' => false] : []), ...$fields,
        ]));
    }

    /**
     * Script what the press reads and starts once the seats are held: the purchase, the plugins offered
     * and the checkout.
     *
     * @param  array<string, mixed>  $plugins  What listPaymentPlugins answers.
     */
    private function scriptCheckout(array $plugins): void
    {
        $this->api->fallback('GET', '/api/v1/purchases/'.$this->purchaseId, 200, $this->purchase());
        $this->api->respond('GET', '/api/v1/paymentPlugins', 200, $plugins);
        $this->api->respond('POST', '/api/v1/purchases/'.$this->purchaseId.'/checkouts', 201, ['checkout' => [
            'etag' => '"rc47ebe36fdc9d1952bb347085a68c5e8"', ...$this->checkout('open', null, self::fields(), false, 16000), 'purpose' => 'purchase', 'purchaseId' => $this->purchaseId,
        ], 'secret' => self::SECRET]);
    }

    /**
     * Assert that the press asked the use the purchase gives and sent the plugin chosen.
     */
    private function assertChoiceSent(): void
    {
        $this->assertSame([['use' => 'singlePayments']], array_column($this->api->callsTo('GET', '/api/v1/paymentPlugins'), 'query'));
        $this->assertSame(A::id('secondPlugin'), $this->api->callsTo('POST', '/api/v1/purchases/'.$this->purchaseId.'/checkouts')[0]['body']['pluginId'] ?? null);
    }

    /**
     * Assert that the press sent nothing that opens, accepts or changes anything: no call but reads.
     */
    private function assertNothingSent(): void
    {
        $this->assertSame([], array_values(array_filter($this->api->callsBesideTheOrganization(), static fn (array $call): bool => $call['method'] !== 'GET')));
    }

    /**
     * What a form with the ways to pay of the session sends for a plugin chosen: the use its set was drawn
     * from, and the plugin.
     *
     * @param  string  $pluginId  The plugin chosen.
     * @return array<string, array<string, string>>
     */
    private static function chose(string $pluginId): array
    {
        return ['pluginUse' => ['pay' => 'singlePayments'], 'pluginId' => ['pay' => $pluginId]];
    }

    /**
     * What a visitor types on the first step.
     *
     * @return array<string, string>
     */
    private static function visitor(): array
    {
        return ['idempotencyKey' => str_repeat('a', 32), 'name' => 'Sample Visitor', 'email' => 'visitor@example.org', 'emailConfirmation' => 'visitor@example.org'];
    }

    /**
     * What the session is to the member, as the server answers it.
     *
     * @param  bool  $may  Whether they may register.
     * @param  ?string  $code  What is missing; null for nothing.
     * @param  string  $words  Its words.
     * @return array<string, mixed>
     */
    private static function yours(bool $may, ?string $code = null, string $words = ''): array
    {
        return [
            'registration' => null, 'mayRegister' => $may,
            'missing' => $code === null ? null : ['code' => $code, 'words' => $words], 'toSign' => [],
            'paymentUnderWay' => false, 'waitlistEntry' => null, 'mayMoveOrCancel' => false, 'mayMessage' => false, 'maySetLinks' => false, 'mayTakeAttendance' => false, 'maySubmitAttendance' => false,
        ];
    }

    /**
     * A place with a seat offered to the member alone for half an hour.
     *
     * @param  string  $id  Its id.
     * @param  string  $sessionId  Its session.
     * @param  string  $title  Its session's title.
     * @return array<string, mixed>
     */
    private static function entry(string $id, string $sessionId, string $title): array
    {
        return [
            'id' => $id,
            'etag' => '"r35551bcd9f63dcd5555a6e1206bd86dd"', 'session' => ['id' => $sessionId, 'etag' => '"r1592598962cfd0716e7dd3a229875a73"', 'name' => $title], 'quantity' => 1, 'state' => 'offered',
            'person' => A::personSummary('signedIn', 'Sample Member'), 'position' => 1,
            'offerExpiresAt' => CarbonImmutable::now('UTC')->addMinutes(30)->format(C::MOMENT), 'offerShared' => false, 'createdAt' => A::MOMENT,
        ];
    }

    /**
     * A purchase of one seat, open and held for ten minutes, as the server answers it.
     *
     * @return array<string, mixed>
     */
    private function purchase(): array
    {
        $money = C::money(16000);

        return CreditAnswers::purchase([
            'id' => $this->purchaseId,
            'etag' => '"r7abd1fadc1687d4cf424b9d6a06b2f43"', 'type' => 'registration', 'state' => 'open', 'expiresAt' => CarbonImmutable::now('UTC')->addMinutes(10)->format(C::MOMENT),
            'subject' => ['type' => 'event', 'id' => $this->sessionId, 'etag' => '"rf68072d3ba6105728aa76d299a87f10d"', 'name' => 'Sample class'], 'quantity' => 1,
            'price' => ['lines' => [['type' => 'classSeat', 'forId' => $this->sessionId, 'words' => 'A seat', 'listPrice' => $money, 'adjustments' => [], 'beforeTax' => $money, 'taxes' => [], 'total' => $money]], 'beforeTax' => $money, 'tax' => C::money(0), 'total' => $money],
            'discountCodeApplied' => false, 'paymentUnderWay' => false, 'savesMethod' => false, 'checkoutUse' => 'singlePayments', 'agreements' => [], 'checkoutId' => null, 'made' => [], 'unfulfilledReason' => null, 'refund' => null,
            'createdAt' => A::MOMENT, 'completedAt' => null, 'canceledAt' => null,
        ]);
    }

    /**
     * The element of the session's page whose id or test id is given.
     *
     * @param  string  $id  The element's id or test id.
     */
    private function part(string $id): string
    {
        $document = HTMLDocument::createFromString((string) $this->get($this->sessionPage('/sessions/'.$this->sessionId))->assertOk()->getContent(), LIBXML_NOERROR);
        $element = $document->getElementById($id) ?? $document->querySelector('[data-testid="'.$id.'"]');
        $this->assertNotNull($element, 'The page draws '.$id.'.');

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
