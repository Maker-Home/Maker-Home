<?php

declare(strict_types=1);

namespace Tests\Feature\PublicSessions;

use App\Http\Controllers\Public\Sessions\MemberSide;
use App\Http\Controllers\Public\Sessions\PanelChoices;
use App\Http\Controllers\Public\Sessions\ShowSession;
use App\Http\Middleware\RespondToModal;
use App\Services\Checkout\CheckoutSessions;
use App\Services\Purchases\DiscountCodeWords;
use App\Services\Purchases\DonationLine;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Session\Session;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Portal\PortalTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;
use Tests\Support\CheckoutWayBack;
use Tests\Support\CreditAnswers;
use Tests\Support\InPlace;
use Tests\Support\ItemAnswers as S;
use Tests\Support\PricingLevelAnswers;

/**
 * A discount code and a donation on the member's side of a session's panel (docs/design.md PAY-17,
 * PAY-18), with the client faked and failing on any call it did not expect: Apply quotes the side's lines
 * with the code and draws the quote's lines, the discount and the new total; a refused code is drawn in
 * the server's words with the old total; Remove; a donation's set amount and "Other amount" are quoted as a
 * donation item, and "No donation" takes it off; Register sends the code, the donation and the amount
 * drawn, for the person alone and for a guardian with a child; a price changed redraws with both choices
 * kept; a code refused at the press is forgotten; and another card sets both on the purchase before its
 * checkout and pays what it then charges. Presses are sent in place, as the script sends them, and as a
 * plain form.
 */
final class PanelCodeAndDonationTest extends PortalTestCase
{
    /** The whole page the last answer drew, read by drawn(). */
    private string $page = '';

    /** A purchase's secret, as the server shows it once. */
    private const string PURCHASE_SECRET = 'aMembersPurchaseSecretOfAtLeastOneHundredTwentyEight';

    /** A code the member types. */
    private const string CODE = 'SAMPLE-SPRING';

    /** The session's id. */
    private string $sessionId;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->sessionId = A::id('event');
    }

    /**
     * @return array<string, array{0: bool}>
     */
    public static function ways(): array
    {
        return ['as a page' => [false], 'in place' => [true]];
    }

    #[DataProvider('ways')]
    public function test_apply_quotes_the_code_and_the_side_draws_the_quotes_lines_discount_and_total(bool $inPlace): void
    {
        $this->scriptPricedEvent();
        $this->api->respond('POST', '/api/v1/quotePrice', 200, self::quote([self::seat(16000, -4000)]));

        $response = $this->call('PUT', $this->path().'/discount-code', ['idempotencyKey' => str_repeat('ab', 16), DiscountCodeWords::FIELD => ' '.self::CODE.' '], [], [], $this->pressed($inPlace));

        $side = $this->drawn($response, $inPlace);
        $quotes = $this->api->callsTo('POST', '/api/v1/quotePrice');
        $this->assertSame(['items' => [['type' => 'classSeat', 'thingId' => $this->sessionId]], 'code' => self::CODE], $quotes[0]['body'], 'The side\'s lines, quoted with the code typed.');
        $this->assertSame($quotes[0]['body'], end($quotes)['body'], 'The side is drawn from the quote with the code kept.');
        $this->assertInOrder($side, ['data-testid="eventLines"', 'A seat', '$160.00', 'data-testid="priceAdjustment"', 'Spring sample code', '-$40.00', 'Total', '$120.00',
            'name="_method" value="DELETE"', 'Discount code applied', '>Remove</button>',
            'name="'.MemberSide::SHOWN_FIELD.'" value="12000 USD"', 'Register and pay $120.00']);
        $this->assertStringNotContainsString(self::CODE, $side, 'An applied code is never drawn back.');
        $this->assertStringNotContainsString('data-testid="done"', $this->page, 'The side drawn again shows what the press did: nothing more is said.');
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/people/'.$this->personId.'/registrations'), 'Apply charges nothing.');
    }

    #[DataProvider('ways')]
    public function test_a_refused_code_keeps_nothing_and_draws_the_servers_words_under_the_field_with_the_old_total(bool $inPlace): void
    {
        $this->scriptPricedEvent();
        $this->api->respond('POST', '/api/v1/quotePrice', 422, A::refusal('codeRefused', 'This code cannot be used.'));
        $this->api->respond('POST', '/api/v1/quotePrice', 200, self::quote([self::seat(16000)]));

        $response = $this->call('PUT', $this->path().'/discount-code', ['idempotencyKey' => str_repeat('ab', 16), DiscountCodeWords::FIELD => 'WRONG-GUESS'], [], [], $this->pressed($inPlace));

        $side = $this->drawn($response, $inPlace, true);
        $this->assertInOrder($side, ['name="'.DiscountCodeWords::FIELD.'"', 'value="WRONG-GUESS"', '>Apply</button>', 'data-testid="discountCodeRefused"', 'This code cannot be used.', 'Register and pay $160.00']);
        $this->assertStringNotContainsString('data-testid="eventLines"', $side);
        $this->assertStringNotContainsString('data-testid="eventRefused"', $side, 'The refusal is under its field, not at the top of the side.');
        $this->assertNull($this->choices()->code($this->sessionId), 'Nothing is kept.');
    }

    #[DataProvider('ways')]
    public function test_remove_forgets_the_code_and_the_side_is_quoted_without_it(bool $inPlace): void
    {
        $this->scriptPricedEvent();
        $this->keep(['code' => self::CODE, 'donation' => null]);
        $this->api->respond('POST', '/api/v1/quotePrice', 200, self::quote([self::seat(16000)]));

        $response = $this->call('DELETE', $this->path().'/discount-code', ['idempotencyKey' => str_repeat('ab', 16)], [], [], $this->pressed($inPlace));

        $side = $this->drawn($response, $inPlace);
        $this->assertSame(['type' => 'classSeat', 'thingId' => $this->sessionId], $this->api->callsTo('POST', '/api/v1/quotePrice')[0]['body']);
        $this->assertInOrder($side, ['>Discount code</label>', '>Apply</button>', 'Register and pay $160.00']);
        $this->assertStringNotContainsString('data-testid="done"', $this->page, 'The side drawn again shows what the press did: nothing more is said.');
        $this->assertNull($this->choices()->code($this->sessionId));
    }

    /**
     * @return array<string, array{0: array<string, string>, 1: array<string, mixed>}>
     */
    public static function donations(): array
    {
        return [
            'a set amount' => [['priceWord' => 'giveFive'], ['type' => 'donation', 'thingId' => A::id('giveFive')]],
            'another amount' => [['priceWord' => 'giveOther', DonationLine::AMOUNT_FIELD => ' 12.50 '], ['type' => 'donation', 'thingId' => A::id('giveOther'), 'amount' => ['amount' => 1250, 'currency' => 'USD']]],
        ];
    }

    /**
     * @param  array<string, string>  $form  The choice pressed.
     * @param  array<string, mixed>  $item  The donation item the quote is sent.
     */
    #[DataProvider('donations')]
    public function test_a_donation_chosen_is_quoted_as_a_donation_item_after_the_seat_and_drawn_with_the_total(array $form, array $item): void
    {
        $this->scriptPricedEvent();
        $this->api->respond('POST', '/api/v1/quotePrice', 200, self::quote([self::seat(16000), self::donationLine(500)]));
        $priceId = A::id($form['priceWord']);
        unset($form['priceWord']);

        $response = $this->call('PUT', $this->path().'/donation', ['idempotencyKey' => str_repeat('ab', 16), DonationLine::PRICE_FIELD => $priceId, ...$form], [], [], $this->pressed(true));

        $side = $this->drawn($response, true);
        $quotes = $this->api->callsTo('POST', '/api/v1/quotePrice');
        $this->assertSame(['items' => [['type' => 'classSeat', 'thingId' => $this->sessionId], $item]], $quotes[0]['body']);
        $this->assertSame($quotes[0]['body'], end($quotes)['body'], 'The side is drawn from the quote with the donation kept.');
        $this->assertInOrder($side, ['A seat', '$160.00', 'Donation: General fund', '$5.00', 'Total', '$165.00', DonationLine::TITLE, 'General fund', '$5.00', DonationLine::OTHER,
            '>'.DonationLine::NONE.'</button>', 'Register and pay $165.00']);
        $this->assertStringContainsString('value="'.$priceId.'"', $side);
        $this->assertSame($priceId, $this->choices()->donation($this->sessionId)['priceId'] ?? null);
    }

    public function test_no_donation_takes_it_off_and_the_side_is_quoted_without_it(): void
    {
        $this->scriptPricedEvent();
        $this->keep(['code' => null, 'donation' => ['priceId' => A::id('giveFive'), 'amount' => null, 'currency' => null]]);
        $this->api->respond('POST', '/api/v1/quotePrice', 200, self::quote([self::seat(16000)]));

        $response = $this->call('DELETE', $this->path().'/donation', ['idempotencyKey' => str_repeat('ab', 16)], [], [], $this->pressed(true));

        $side = $this->drawn($response, true);
        $this->assertSame(['type' => 'classSeat', 'thingId' => $this->sessionId], $this->api->callsTo('POST', '/api/v1/quotePrice')[0]['body']);
        $this->assertStringNotContainsString('Donation: ', $side);
        $this->assertStringNotContainsString('>'.DonationLine::NONE.'</button>', $side);
        $this->assertStringContainsString('Register and pay $160.00', $side);
        $this->assertNull($this->choices()->donation($this->sessionId));
    }

    public function test_register_sends_the_code_the_donation_and_the_amount_drawn_and_forgets_both(): void
    {
        $this->scriptPricedEvent();
        $this->keep(['code' => self::CODE, 'donation' => ['priceId' => A::id('giveOther'), 'amount' => 1250, 'currency' => 'USD']]);
        $this->api->respond('POST', '/api/v1/quotePrice', 200, self::quote([self::seat(16000, -4000), self::donationLine(1250)]));
        $side = $this->side();
        $this->assertInOrder($side, ['Donation: General fund', '$12.50', 'Total', '$132.50', 'name="'.MemberSide::SHOWN_FIELD.'" value="13250 USD"', 'Register and pay $132.50']);
        $this->api->respond('POST', '/api/v1/people/'.$this->personId.'/registrations', 201, self::made());

        $this->post($this->path().'/registrations', ['idempotencyKey' => str_repeat('cd', 16), 'method' => MemberSide::SAVED, MemberSide::SHOWN_FIELD => '13250 USD'])->assertStatus(303);

        $this->assertSame(['sessionId' => $this->sessionId, 'expectedTotal' => ['amount' => 13250, 'currency' => 'USD'], 'code' => self::CODE,
            'donation' => ['itemPriceId' => A::id('giveOther'), 'amount' => ['amount' => 1250, 'currency' => 'USD']]], $this->api->callsTo('POST', '/api/v1/people/'.$this->personId.'/registrations')[0]['body']);
        $this->assertNull($this->choices()->code($this->sessionId), 'Forgotten once the registration goes through.');
        $this->assertNull($this->choices()->donation($this->sessionId));
    }

    public function test_a_guardian_applies_the_code_for_everyone_ticked_and_registers_them_with_the_amount_drawn(): void
    {
        $child = A::personSummary('child', 'Sample Child');
        $this->scriptPricedEvent(others: [C::other($child, under18: true)]);
        $party = ['whoAsked' => '1', 'who' => [$this->personId, $child['id']]];
        $this->api->respond('POST', '/api/v1/quotePrice', 200, self::quote([self::seat(16000, -4000), self::seat(16000, -4000)]));

        $response = $this->call('PUT', $this->path().'/discount-code', ['idempotencyKey' => str_repeat('ab', 16), DiscountCodeWords::FIELD => self::CODE, ...$party], [], [], $this->pressed(true));

        $side = $this->drawn($response, true);
        $items = [['type' => 'classSeat', 'thingId' => $this->sessionId], ['type' => 'classSeat', 'thingId' => $this->sessionId, 'personId' => $child['id']]];
        $quotes = $this->api->callsTo('POST', '/api/v1/quotePrice');
        $this->assertSame(['items' => $items, 'code' => self::CODE], $quotes[0]['body'], 'Each seat of the party, quoted with the code.');
        $this->assertSame($quotes[0]['body'], end($quotes)['body'], 'The side is drawn again for the same people.');
        $this->assertInOrder($side, ['name="who[]" value="'.$this->personId.'"', 'name="who[]" value="'.$child['id'].'"', '>Remove</button>',
            'name="'.MemberSide::SHOWN_FIELD.'" value="24000 USD"', 'name="'.MemberSide::SHOWN_FOR_FIELD.'" value="'.$this->personId.','.$child['id'].'"', 'value="'.$child['id'].'" checked', 'Register and pay $240.00']);
        $this->api->respond('POST', '/api/v1/people/'.$this->personId.'/registrations', 201, self::made());

        $this->post($this->path().'/registrations', ['idempotencyKey' => str_repeat('cd', 16), 'method' => MemberSide::SAVED, ...$party,
            MemberSide::SHOWN_FIELD => '24000 USD', MemberSide::SHOWN_FOR_FIELD => $this->personId.','.$child['id']])->assertStatus(303);

        $this->assertSame(['sessionId' => $this->sessionId, 'attendeeIds' => [$child['id']], 'expectedTotal' => ['amount' => 24000, 'currency' => 'USD'], 'code' => self::CODE],
            $this->api->callsTo('POST', '/api/v1/people/'.$this->personId.'/registrations')[0]['body']);
    }

    public function test_a_price_changed_at_the_press_redraws_with_the_servers_words_and_both_choices_kept(): void
    {
        $this->scriptPricedEvent();
        $kept = ['code' => self::CODE, 'donation' => ['priceId' => A::id('giveFive'), 'amount' => null, 'currency' => null]];
        $this->keep($kept);
        $this->api->respond('POST', '/api/v1/people/'.$this->personId.'/registrations', 409, A::refusal('priceChanged', 'This costs $130.00. Check the amount and try again.'));
        $this->api->respond('POST', '/api/v1/quotePrice', 200, self::quote([self::seat(16000, -3500), self::donationLine(500)]));

        $this->post($this->path().'/registrations', ['idempotencyKey' => str_repeat('cd', 16), 'method' => MemberSide::SAVED, MemberSide::SHOWN_FIELD => '12500 USD'])->assertStatus(303);

        $side = $this->side();
        $this->assertInOrder($side, ['data-testid="eventRefused"', 'This costs $130.00. Check the amount and try again.', 'Total', '$130.00', 'Discount code applied', 'aria-pressed="true">$5.00</button>', 'Register and pay $130.00']);
        $this->assertSame(['items' => [['type' => 'classSeat', 'thingId' => $this->sessionId], ['type' => 'donation', 'thingId' => A::id('giveFive')]], 'code' => self::CODE],
            $this->api->callsTo('POST', '/api/v1/quotePrice')[0]['body'], 'A fresh quote with both choices.');
        $this->assertSame(self::CODE, $this->choices()->code($this->sessionId));
        $this->assertSame(A::id('giveFive'), $this->choices()->donation($this->sessionId)['priceId'] ?? null);
    }

    public function test_a_code_refused_at_the_press_is_forgotten_and_its_words_are_drawn_under_the_field(): void
    {
        $this->scriptPricedEvent();
        $this->keep(['code' => self::CODE, 'donation' => null]);
        $this->api->respond('POST', '/api/v1/people/'.$this->personId.'/registrations', 422, A::refusal('codeRefused', 'This code has been used up.'));
        $this->api->respond('POST', '/api/v1/quotePrice', 200, self::quote([self::seat(16000)]));

        $this->post($this->path().'/registrations', ['idempotencyKey' => str_repeat('cd', 16), 'method' => MemberSide::SAVED, MemberSide::SHOWN_FIELD => '12000 USD'])->assertStatus(303);

        $this->assertNull($this->choices()->code($this->sessionId), 'The code is forgotten.');
        $side = $this->side();
        $this->assertInOrder($side, ['>Discount code</label>', '>Apply</button>', 'data-testid="discountCodeRefused"', 'This code has been used up.', 'Register and pay $160.00']);
        $this->assertSame(['type' => 'classSeat', 'thingId' => $this->sessionId], $this->api->callsTo('POST', '/api/v1/quotePrice')[0]['body'], 'Quoted without the code.');
    }

    public function test_a_donation_kept_on_an_event_made_free_is_forgotten_where_the_side_draws_no_line_and_the_press_registers(): void
    {
        $this->scriptPricedEvent(memberPrice: 0);
        $this->keep(['code' => null, 'donation' => ['priceId' => A::id('giveFive'), 'amount' => null, 'currency' => null]]);

        $side = $this->side();
        $this->assertStringContainsString('>Register</button>', $side);
        $this->assertStringNotContainsString(DonationLine::TITLE, $side, 'No donation line is drawn.');
        $this->assertNull($this->choices()->donation($this->sessionId), 'What the side does not draw is not kept.');
        $this->api->respond('POST', '/api/v1/people/'.$this->personId.'/registrations', 201, self::made());

        $this->post($this->path().'/registrations', ['idempotencyKey' => str_repeat('cd', 16), 'method' => MemberSide::SAVED])->assertStatus(303);

        $this->assertSame(['sessionId' => $this->sessionId], $this->api->callsTo('POST', '/api/v1/people/'.$this->personId.'/registrations')[0]['body'], 'The press sends no donation.');
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/quotePrice'), 'Nothing is quoted for a session with nothing to pay.');
        $this->assertNull($this->app->make(Session::class)->get(PanelChoices::SESSION)[$this->sessionId] ?? null, 'Nothing is kept.');
    }

    public function test_another_card_sets_the_code_and_the_donation_on_the_purchase_before_its_checkout_and_pays_what_it_then_charges(): void
    {
        $this->scriptPricedEvent();
        $this->keep(['code' => self::CODE, 'donation' => ['priceId' => A::id('giveFive'), 'amount' => null, 'currency' => null]]);
        $purchaseId = A::id('purchase');
        $checkoutId = A::id('checkout');
        $purchases = '/api/v1/purchases/'.$purchaseId;
        $this->api->respond('POST', '/api/v1/sessions/'.$this->sessionId.'/purchases', 201, ['purchase' => [...self::purchase($purchaseId, 16000), 'etag' => '"r1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a"'], 'secret' => self::PURCHASE_SECRET]);
        $this->api->respond('PUT', $purchases.'/discountCode', 200, [...self::purchase($purchaseId, 12000, ['discountCodeApplied' => true]), 'etag' => '"r2b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2b"']);
        $this->api->respond('PUT', $purchases.'/donation', 200, self::purchase($purchaseId, 12500, ['discountCodeApplied' => true]));
        $this->api->respond('GET', $purchases, 200, self::purchase($purchaseId, 12500, ['discountCodeApplied' => true]));
        $this->api->respond('GET', '/api/v1/paymentPlugins', 200, ['items' => [['id' => A::id('plugin'), 'etag' => '"rf7d63ea20eca98c0906b0fab486a43b8"', 'name' => 'Sample payments', 'presents' => 'fields', 'savesMethod' => false]]]);
        $this->api->respond('POST', $purchases.'/checkouts', 201, self::checkoutStarted($checkoutId, $purchaseId));

        $this->post($this->path().'/registrations', ['idempotencyKey' => str_repeat('e', 32), 'method' => MemberSide::ANOTHER])->assertStatus(303)->assertRedirect('/checkout/'.$checkoutId);

        $this->assertSame(['secret' => self::PURCHASE_SECRET, 'code' => self::CODE], $this->api->callsTo('PUT', $purchases.'/discountCode')[0]['body']);
        $this->assertSame(['secret' => self::PURCHASE_SECRET, 'itemPriceId' => A::id('giveFive')], $this->api->callsTo('PUT', $purchases.'/donation')[0]['body']);
        $this->assertSame(['"r1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a"', '"r2b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2b"'],
            [$this->api->callsTo('PUT', $purchases.'/discountCode')[0]['headers']['If-Match'] ?? null, $this->api->callsTo('PUT', $purchases.'/donation')[0]['headers']['If-Match'] ?? null],
            'Each call goes with the tag the call before it answered, from the start\'s on, and nothing is read again for it.');
        $this->assertSame(['secret' => self::PURCHASE_SECRET, 'pluginId' => A::id('plugin'), 'expectedTotal' => ['amount' => 12500, 'currency' => 'USD']],
            CheckoutWayBack::without($this->api->callsTo('POST', $purchases.'/checkouts')[0]['body']), 'The checkout is for what the last answer charges.');
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/people/'.$this->personId.'/registrations'), 'The saved card is not charged.');
        $this->assertNotNull($this->app->make(Session::class)->get(CheckoutSessions::SESSION)[$checkoutId] ?? null);
        $this->assertNull($this->choices()->code($this->sessionId));
    }

    public function test_another_card_whose_code_is_refused_starts_no_checkout_and_draws_the_servers_words(): void
    {
        $this->scriptPricedEvent();
        $this->keep(['code' => self::CODE, 'donation' => null]);
        $purchaseId = A::id('purchase');
        $purchases = '/api/v1/purchases/'.$purchaseId;
        $this->api->respond('POST', '/api/v1/sessions/'.$this->sessionId.'/purchases', 201, ['purchase' => self::purchase($purchaseId, 16000), 'secret' => self::PURCHASE_SECRET]);
        $this->api->respond('PUT', $purchases.'/discountCode', 422, A::refusal('codeRefused', 'This code has been used up.'));

        $this->post($this->path().'/registrations', ['idempotencyKey' => str_repeat('e', 32), 'method' => MemberSide::ANOTHER])->assertStatus(303)->assertRedirect('http://localhost'.$this->path());

        $this->assertSame([], $this->api->callsTo('POST', $purchases.'/checkouts'), 'No checkout is started.');
        $this->assertNull($this->choices()->code($this->sessionId));
    }

    /**
     * Sign the member in with a saved card, script a class at the member's price of $160 that they may
     * register for, and the donations offered: one item, a set $5 and an amount of the giver's choosing.
     *
     * @param  array<string, mixed>  $record  Fields of the member's record in place of the defaults.
     * @param  int  $memberPrice  The member's price in place of $160; 0 for a session that is free to them.
     * @param  list<array<string, mixed>>  $others  The other people the member may register, as `yours.others` answers them.
     */
    private function scriptPricedEvent(array $record = [], int $memberPrice = 16000, array $others = []): void
    {
        $this->signInAsMember($record);
        $starts = CarbonImmutable::now('UTC')->startOfDay()->addDays(7)->setTime(14, 0);
        $this->api->respond('GET', '/api/v1/sessions/'.$this->sessionId, 200, C::session('event', 'Sample class', $starts, [
            'priceFor' => 'member',
            'pricingLevels' => PricingLevelAnswers::one(C::money($memberPrice), C::money(22000), null),
            'yours' => [
                'registration' => null, 'mayRegister' => true, 'missing' => null, 'toSign' => [],
                'paymentUnderWay' => false, 'waitlistEntry' => null, 'mayMoveOrCancel' => false, 'mayMessage' => false, 'maySetLinks' => false, 'mayTakeAttendance' => false, 'maySubmitAttendance' => false,
                'others' => $others,
            ],
        ]));
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/paymentMethods', 200, A::list([[
            'id' => A::id('method'), 'etag' => '"rf13cc6191e59b377f29526fb44504541"', 'personId' => A::id('signedIn'), 'plugin' => ['id' => 'samplePayments', 'etag' => '"r7f526d7dd9eb7a3d8dbf56a19d3a5292"', 'name' => 'samplePayments'], 'type' => 'card',
            'brand' => 'visa', 'lastFour' => '4242', 'expiryMonth' => 12, 'expiryYear' => 2040, 'savedAt' => A::MOMENT, 'expiresBeforeNextRenewal' => false,
        ]]));
        $this->api->respond('GET', '/api/v1/items', 200, A::list([S::item('fund', 'General fund', ['donation' => true, 'numbered' => false, 'units' => null, 'freeUnits' => null, 'waitlistLength' => null, 'takenBy' => 'anyone',
            'prices' => [
                ['id' => A::id('giveFive'), 'etag' => '"r16e3909f8d35ce045ea1815843ad5cb1"', 'term' => 'once', 'price' => S::money(500), 'offered' => true],
                ['id' => A::id('giveOther'), 'etag' => '"r16e3909f8d35ce045ea1815843ad5cb1"', 'term' => 'once', 'price' => null, 'offered' => true],
                ['id' => A::id('giveMonthly'), 'etag' => '"r16e3909f8d35ce045ea1815843ad5cb1"', 'term' => 'monthly', 'price' => S::money(1000), 'offered' => true],
            ]])]));
    }

    /**
     * Keep the panel's choices for the session in this browser's session, as its presses keep them.
     *
     * @param  array{code: ?string, donation: ?array{priceId: string, amount: ?int, currency: ?string}}  $choices  The choices.
     */
    private function keep(array $choices): void
    {
        $this->withSession([PanelChoices::SESSION => [$this->sessionId => $choices]]);
    }

    /**
     * The panel's choices as this browser's session keeps them now.
     */
    private function choices(): PanelChoices
    {
        return new PanelChoices($this->app->make(Session::class));
    }

    /**
     * The headers of a press: as the script sends it, from the session's page, or as a plain form.
     *
     * @param  bool  $inPlace  Whether it is sent as the script sends it.
     * @return array<string, string>
     */
    private function pressed(bool $inPlace): array
    {
        return $inPlace ? InPlace::pressed(ShowSession::YOURS, url($this->path())) : [];
    }

    /**
     * The member's side the browser draws next: with MH-Target, the part read again once the answer names
     * the page; without, the page the redirect leads to.
     *
     * @param  TestResponse<Response>  $response  The press's answer.
     * @param  bool  $inPlace  Whether the press was sent as the script sends it.
     * @param  bool  $refused  Whether the press was refused, which comes back to the page either way.
     */
    private function drawn(TestResponse $response, bool $inPlace, bool $refused = false): string
    {
        if ($inPlace && ! $refused) {
            $response->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, url($this->path()));
        } else {
            $response->assertStatus(303)->assertRedirect(url($this->path()));
        }

        $this->page = (string) $this->get($this->sessionPage($this->path()), $inPlace ? InPlace::read(ShowSession::YOURS) : [])->assertOk()->getContent();

        return InPlace::part($this->page, ShowSession::YOURS);
    }

    /**
     * The member's side as the session's page draws it.
     */
    private function side(): string
    {
        return InPlace::part((string) $this->get($this->sessionPage($this->path()))->assertOk()->getContent(), ShowSession::YOURS);
    }

    /**
     * A seat's line as the quote prices it, with a discount where one is given.
     *
     * @param  int  $price  Its price before the discount.
     * @param  int  $discount  The discount, below nothing; 0 for none.
     * @return array<string, mixed>
     */
    private static function seat(int $price, int $discount = 0): array
    {
        $total = C::money($price + $discount);

        return ['type' => 'classSeat', 'forId' => A::id('event'), 'words' => 'A seat', 'listPrice' => C::money($price),
            'adjustments' => $discount === 0 ? [] : [['amount' => C::money($discount), 'reason' => 'Spring sample code']], 'beforeTax' => $total, 'taxes' => [], 'total' => $total];
    }

    /**
     * A donation's line as the quote prices it.
     *
     * @param  int  $amount  Its amount.
     * @return array<string, mixed>
     */
    private static function donationLine(int $amount): array
    {
        return ['type' => 'donation', 'forId' => A::id('fund'), 'words' => 'General fund', 'listPrice' => C::money($amount), 'adjustments' => [], 'beforeTax' => C::money($amount), 'taxes' => [], 'total' => C::money($amount)];
    }

    /**
     * A price quote of these lines, its total their sum, with no credit.
     *
     * @param  list<array<string, mixed>>  $lines  The lines.
     * @return array<string, mixed>
     */
    private static function quote(array $lines): array
    {
        $total = C::money(array_sum(array_map(static fn (array $line): int => $line['total']['amount'], $lines)));

        return CreditAnswers::off($total, ['lines' => $lines, 'beforeTax' => $total, 'tax' => C::money(0), 'total' => $total]);
    }

    /**
     * What registerForSession answers: the member's registration, confirmed, and no charge.
     *
     * @return array<string, mixed>
     */
    private static function made(): array
    {
        return ['registrations' => [[
            'id' => A::id('registration'),
            'etag' => '"rf087cd7989d9d30f4d09f2de659e3f77"', 'session' => ['id' => A::id('event'), 'etag' => '"rbf7aea46f3349aab565c78ad66dee175"', 'name' => 'Sample class'],
            'person' => A::personSummary('signedIn', 'Sample Member'), 'registeredBy' => A::personSummary('signedIn', 'Sample Member'), 'registeredByIntegrationKey' => null,
            'state' => 'confirmed', 'priceFor' => 'member', 'price' => C::money(16000), 'invoiceId' => null, 'withoutCharge' => false,
            'reason' => null, 'createdAt' => A::MOMENT, 'confirmedAt' => A::MOMENT, 'canceledAt' => null, 'pricingLevel' => PricingLevelAnswers::summary(), 'cancelReason' => null, 'fullRefundUntil' => null, 'mayCancel' => true,
            'sessionStartsAt' => '2030-01-15T09:30:00Z', 'mayCancelUntil' => '2030-01-15T09:30:00Z', 'mayChangePricingLevel' => false, 'mayMessage' => false, 'mayMessageUntil' => null, 'messageCount' => 0, 'pricingLevelChangeUntil' => null, 'materialsFeeKeptFrom' => null, 'guestCount' => 0, 'restsOn' => [], 'linked' => [], 'noShow' => null, 'sessionReview' => null, 'passIssuedAt' => null, 'checkedInAt' => null, 'attendance' => null, 'completedAt' => null, 'notCompletedAt' => null,
        ]], 'charge' => null];
    }

    /**
     * A purchase of one seat, as the server answers it, charging this much.
     *
     * @param  string  $purchaseId  Its id.
     * @param  int  $due  What it charges.
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @return array<string, mixed>
     */
    private static function purchase(string $purchaseId, int $due, array $fields = []): array
    {
        $money = C::money($due);

        return CreditAnswers::purchase([
            'id' => $purchaseId,
            'etag' => '"r7abd1fadc1687d4cf424b9d6a06b2f43"', 'type' => 'registration', 'state' => 'open', 'expiresAt' => CarbonImmutable::now('UTC')->addMinutes(10)->format('Y-m-d\TH:i:s\Z'),
            'subject' => ['type' => 'event', 'id' => A::id('event'), 'etag' => '"rf68072d3ba6105728aa76d299a87f10d"', 'name' => 'Sample class'], 'quantity' => 1,
            'price' => ['lines' => [['type' => 'classSeat', 'forId' => A::id('event'), 'words' => 'A seat', 'listPrice' => $money, 'adjustments' => [], 'beforeTax' => $money, 'taxes' => [], 'total' => $money]], 'beforeTax' => $money, 'tax' => C::money(0), 'total' => $money],
            'discountCodeApplied' => false, 'paymentUnderWay' => false, 'savesMethod' => false, 'checkoutUse' => 'singlePayments', 'agreements' => [], 'checkoutId' => null, 'made' => [], 'unfulfilledReason' => null, 'refund' => null,
            'createdAt' => A::MOMENT, 'completedAt' => null, 'canceledAt' => null, ...$fields,
        ]);
    }

    /**
     * What startPurchaseCheckout answers: a checkout of fields for the purchase.
     *
     * @param  string  $checkoutId  The checkout.
     * @param  string  $purchaseId  The purchase.
     * @return array<string, mixed>
     */
    private static function checkoutStarted(string $checkoutId, string $purchaseId): array
    {
        $hosts = ['script' => [], 'frame' => [], 'connect' => [], 'image' => [], 'style' => [], 'font' => []];

        return ['checkout' => [
            'id' => $checkoutId,
            'etag' => '"r6ddddb4ef6231aed03b3b59f2a9685d7"', 'state' => 'open', 'purpose' => 'purchase', 'purchaseId' => $purchaseId, 'pluginId' => A::id('plugin'),
            'amount' => C::money(12500), 'savesMethod' => false, 'description' => 'Sample class', 'expiresAt' => null, 'failureReason' => null, 'paymentId' => null,
            'presentation' => ['type' => 'fields', 'scripts' => [], 'hosts' => $hosts, 'settings' => ['checkout' => 'sample-co-1', 'saveMethod' => false], 'url' => null, 'nonceAttribute' => null],
        ], 'secret' => 'aCheckoutSecretOfAtLeastOneHundredTwentyEightBits00'];
    }

    /**
     * The session's page's path.
     */
    private function path(): string
    {
        return '/sessions/'.$this->sessionId;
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
