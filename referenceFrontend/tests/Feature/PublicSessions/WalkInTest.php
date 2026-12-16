<?php

declare(strict_types=1);

namespace Tests\Feature\PublicSessions;

use App\Http\Controllers\Public\Sessions\HeldPurchases;
use App\Http\Controllers\Public\Sessions\SessionPanel;
use App\Http\Controllers\Public\Sessions\ShowSession;
use App\Http\Controllers\Public\Sessions\ShowWalkInNotWorking;
use App\Http\Controllers\Public\Sessions\WalkInCodes;
use App\Support\Sessions\PricingLevelChoices;
use Carbon\CarbonImmutable;
use Dom\HTMLDocument;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Portal\PortalTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;
use Tests\Support\CreditAnswers;
use Tests\Support\PricingLevelAnswers;

/**
 * A session walk-in registering and paying on their own phone (docs/design.md EVT-40), with the client's
 * answers scripted: the landing for each status of the code, and one malformed making no call; the session's
 * page with a code kept, drawn from the code's own read with both sides for a session that is full, closed,
 * started, over or for members, the price of its seat and the refund terms beside each button, under the
 * line that says until when; the saved card charged only from a page that drew the amount; each side's
 * call carrying the code, and a call with no code kept for that session carrying none; what the server says
 * is missing; a refusal of the code forgetting it, drawn on the short page too; a read that fails keeping
 * it; the keeper dropping a code past the moment it runs out; and the line once the person is registered.
 */
final class WalkInTest extends PortalTestCase
{
    /** The code's secret, as the card's address carries it. */
    private const string SECRET = 'aWalkInSecretOfTwoHundredFiftySixBitsAbcdefghijklmn';

    /** A purchase's secret. */
    private const string PURCHASE_SECRET = 'aPurchaseSecretOfAtLeastOneHundredTwentyEightBits00';

    /** The session's id. */
    private string $sessionId;

    /** The code's id. */
    private string $codeId;

    /** When the code runs out. */
    private CarbonImmutable $expiresAt;

    /** @var array<string, mixed> The session, as readSession and the code's read answer it. */
    private array $session = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->sessionId = A::id('event');
        $this->codeId = A::id('walkInCode');
        $this->expiresAt = CarbonImmutable::now('UTC')->startOfMinute()->addMinutes(10);
    }

    public function test_an_open_code_is_kept_for_its_event_until_it_runs_out_and_the_landing_goes_on_to_the_events_page(): void
    {
        $this->scriptEvent();
        $this->scriptCode('open');

        $this->get('/walk-in?code='.$this->codeId.'&secret='.self::SECRET)->assertStatus(303)->assertRedirect('/sessions/'.$this->sessionId);

        $this->assertSame(['secret' => self::SECRET], $this->api->callsTo('GET', '/api/v1/walkInCodes/'.$this->codeId)[0]['query']);
        $this->assertSame([$this->sessionId => ['id' => $this->codeId, 'secret' => self::SECRET, 'expiresAt' => $this->expiresAt->getTimestamp(), 'pressed' => false]], session(WalkInCodes::SESSION));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function notOpen(): array
    {
        return ['paying' => ['paying'], 'used' => ['used'], 'ended' => ['ended']];
    }

    #[DataProvider('notOpen')]
    public function test_a_code_that_is_not_open_is_said_at_its_address_to_no_longer_work(string $status): void
    {
        $this->scriptCode($status, withEvent: false);

        $this->get('/walk-in?code='.$this->codeId.'&secret='.self::SECRET)->assertOk()->assertSee('data-testid="walkInNotWorking"', false);

        $this->assertNull(session(WalkInCodes::SESSION));
    }

    public function test_a_wrong_code_and_a_landing_with_no_secret_draw_the_same_page_and_the_second_calls_nothing(): void
    {
        $this->api->respond('GET', '/api/v1/walkInCodes/'.$this->codeId, 404, A::refusal('notFound', 'There is no such code.'));

        $this->get('/walk-in?code='.$this->codeId.'&secret='.self::SECRET)->assertOk()->assertSee('data-testid="walkInNotWorking"', false);
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/walkInCodes/'.$this->codeId));
        $before = count($this->api->callsBesideTheOrganization());

        $page = $this->get('/walk-in?code='.$this->codeId)->assertOk()->assertSee('data-testid="walkInNotWorking"', false);

        $this->assertStringContainsString(ShowWalkInNotWorking::TITLE, strip_tags((string) $page->getContent()));
        $this->assertStringContainsString(ShowWalkInNotWorking::WHAT_TO_DO, (string) $page->getContent());
        $this->assertCount($before, $this->api->callsBesideTheOrganization(), 'The page calls nothing.');
        $this->assertNull(session(WalkInCodes::SESSION));
    }

    public function test_a_malformed_code_and_a_secret_past_its_length_make_no_call(): void
    {
        $this->get('/walk-in?code=not-a-code!&secret='.self::SECRET)->assertOk()->assertSee('data-testid="walkInNotWorking"', false);
        $this->get('/walk-in?code='.$this->codeId.'&secret='.str_repeat('a', 201))->assertOk()->assertSee('data-testid="walkInNotWorking"', false);

        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/walkInCodes/'.$this->codeId));
        $this->assertSame([], array_filter($this->api->callsBesideTheOrganization(), static fn (array $call): bool => str_starts_with($call['path'], '/api/v1/walkInCodes/')));
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function lifted(): array
    {
        $now = CarbonImmutable::now('UTC');

        return [
            'full' => [['seats' => ['limit' => 8, 'left' => 0, 'status' => 'full', 'waitlistOpen' => true, 'reservedForWaitlistUntil' => null]]],
            'closed' => [['effectiveTerms' => ['pricingLevelChangeAllowed' => false, 'keepsMaterialsFee' => false, 'cancelHoursBefore' => 24, 'cancellationFeePercent' => 100, 'registrationClosesAt' => $now->subDay()->format('Y-m-d\TH:i:s\Z'), 'registrationClosesHoursBefore' => 0]]],
            'started' => [['starts' => $now->subHour()]],
            'over' => [['starts' => $now->subHours(3), 'over' => true]],
        ];
    }

    /**
     * @param  array<string, mixed>  $fields  What the session says of itself.
     */
    #[DataProvider('lifted')]
    public function test_with_a_code_kept_a_visitor_sees_both_sides_whatever_the_event_says_and_the_line_until_when(array $fields): void
    {
        $this->keepCode();
        $this->scriptEvent($fields);
        $this->scriptCode('open', ['price' => C::money(3500)]);

        $page = (string) $this->get($this->sessionPage($this->path()))->assertOk()->getContent();

        $this->assertStringContainsString(ShowSession::WALK_IN_LINE.' '.$this->expiresAt->format('g:i A').'.', $page);
        $nonmember = self::part($page, 'eventRegisterNonmember');
        $this->assertStringContainsString('data-testid="eventPurchaseForm"', $nonmember);
        $this->assertStringNotContainsString('eventJoinWaitlist', $nonmember);
        $this->assertStringNotContainsString('This session is over.', $page);
        $this->assertStringContainsString('id="eventSignInAddress"', self::part($page, 'eventRegisterMember'));
    }

    public function test_a_visitor_at_an_event_for_members_sees_it_whole_from_the_codes_read_with_the_price_and_terms_beside_the_button(): void
    {
        $this->keepCode();
        $this->scriptMembersEvent();
        $this->scriptCode('open', ['price' => C::money(3500)]);

        $page = (string) $this->get($this->sessionPage($this->path()))->assertOk()->getContent();

        $nonmember = self::part($page, 'eventRegisterNonmember');
        $this->assertStringContainsString('$35.00', $nonmember);
        $this->assertStringContainsString('Continue to payment', $nonmember);
        $this->assertStringContainsString('Cancel up to', $page);
        $this->assertStringContainsString('Members night', $page);
        $this->assertStringContainsString(ShowSession::WALK_IN_LINE, $page);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/sessions/'.$this->sessionId), 'The page is drawn from the code\'s read alone.');
    }

    public function test_a_signed_in_person_who_is_not_a_member_sees_the_amount_and_the_saved_card_beside_it_at_an_event_for_members(): void
    {
        $this->signInAsMember();
        $this->keepCode();
        $this->savedMethod();
        $this->scriptMembersEvent(['yours' => self::yours(false, 'forMembers', 'This is for members.')]);
        $this->scriptCode('open', ['price' => C::money(3500), 'yours' => ['mayRegister' => true, 'missing' => null, 'toSign' => [], 'others' => []]]);

        $side = self::part((string) $this->get($this->sessionPage($this->path()))->assertOk()->getContent(), 'eventRegisterMember');

        $this->assertStringContainsString('$35.00', $side);
        $this->assertStringContainsString('Visa ending 4242', $side);
        $this->assertStringContainsString('Register and pay $35.00', $side);
        $this->assertStringContainsString('name="walkInAmount" value="3500 USD"', $side);
        $this->assertStringContainsString('Cancel up to', $side);
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/quotePrice'), 'No quote: the amount is the code\'s read\'s own.');
    }

    public function test_a_person_let_in_with_a_code_is_offered_no_discount_code_and_no_donation(): void
    {
        $this->signInAsMember();
        $this->keepCode();
        $this->savedMethod();
        $this->scriptMembersEvent(['yours' => self::yours(false, 'forMembers', 'This is for members.')]);
        $this->scriptCode('open', ['price' => C::money(3500), 'yours' => ['mayRegister' => true, 'missing' => null, 'toSign' => [], 'others' => []]]);

        $side = self::part((string) $this->get($this->sessionPage($this->path()))->assertOk()->getContent(), 'eventRegisterMember');

        $this->assertStringContainsString('Register and pay $35.00', $side);
        $this->assertStringNotContainsString('data-testid="discountCode"', $side, 'The amount is the code\'s read\'s, with no quote behind it.');
        $this->assertStringNotContainsString('data-testid="donationLine"', $side);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/items'), 'No donation is read.');
    }

    public function test_the_amount_is_the_codes_price_alone_where_the_event_has_a_materials_fee(): void
    {
        $this->signInAsMember();
        $this->keepCode();
        $this->savedMethod();
        $this->scriptMembersEvent(['pricingLevels' => PricingLevelAnswers::one(C::money(2500), null, C::money(700))]);
        $this->scriptCode('open', ['price' => C::money(3200), 'yours' => ['mayRegister' => true, 'missing' => null, 'toSign' => [], 'others' => []]]);

        $side = self::part((string) $this->get($this->sessionPage($this->path()))->assertOk()->getContent(), 'eventRegisterMember');

        $this->assertStringContainsString('Register and pay $32.00', $side, 'The price is the seat and the fee together, as the server bills them.');
        $this->assertStringContainsString('name="walkInAmount" value="3200 USD"', $side);
    }

    public function test_a_free_seat_with_a_materials_fee_asks_the_fee_alone(): void
    {
        $this->signInAsMember();
        $this->keepCode();
        $this->savedMethod();
        $this->scriptMembersEvent(['priceFor' => 'member', 'pricingLevels' => PricingLevelAnswers::one(C::money(0), null, C::money(700))]);
        $this->scriptCode('open', ['price' => C::money(700), 'yours' => ['mayRegister' => true, 'missing' => null, 'toSign' => [], 'others' => []]]);

        $side = self::part((string) $this->get($this->sessionPage($this->path()))->assertOk()->getContent(), 'eventRegisterMember');

        $this->assertStringContainsString('Register and pay $7.00', $side, 'The price holds the fee, which is not added again.');
        $this->assertStringContainsString('name="walkInAmount" value="700 USD"', $side);
        $this->assertStringContainsString('Visa ending 4242', $side);
    }

    public function test_a_read_of_the_code_that_fails_at_the_press_opens_a_purchase_and_charges_no_saved_method(): void
    {
        $this->signInAsMember();
        $this->keepCode();
        $this->api->respond('GET', '/api/v1/walkInCodes/'.$this->codeId, 503, A::refusal('unavailable', 'The server cannot answer now.'));
        $this->api->respond('POST', '/api/v1/sessions/'.$this->sessionId.'/purchases', 409, A::refusal('sessionCanceled', 'This class is canceled.'));

        $this->post($this->path().'/registrations', ['idempotencyKey' => str_repeat('g', 32), 'method' => 'saved', 'walkInAmount' => '3500 USD'])->assertStatus(303);

        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/people/'.$this->personId.'/registrations'), 'The saved method is not charged.');
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/sessions/'.$this->sessionId.'/purchases'));
    }

    public function test_a_press_that_carries_a_walk_in_amount_with_no_code_kept_goes_the_way_of_another_card(): void
    {
        $this->signInAsMember();
        $this->keepCode();
        $this->savedMethod();
        $this->scriptMembersEvent();
        $this->scriptCode('open', ['price' => C::money(3500), 'yours' => ['mayRegister' => true, 'missing' => null, 'toSign' => [], 'others' => []]]);
        $this->assertStringContainsString('name="walkInAmount" value="3500 USD"', (string) $this->get($this->sessionPage($this->path()))->assertOk()->getContent());
        $this->travelTo($this->expiresAt->addSecond());
        $this->api->respond('POST', '/api/v1/sessions/'.$this->sessionId.'/purchases', 409, A::refusal('sessionCanceled', 'This class is canceled.'));

        $this->post($this->path().'/registrations', ['idempotencyKey' => str_repeat('h', 32), 'method' => 'saved', 'walkInAmount' => '3500 USD'])->assertStatus(303);

        $this->assertSame([], session(WalkInCodes::SESSION), 'The code ran out and was dropped.');
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/people/'.$this->personId.'/registrations'), 'The saved method is not charged.');
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/sessions/'.$this->sessionId.'/purchases'));
    }

    public function test_the_saved_card_is_charged_from_a_page_that_drew_the_amount_the_codes_read_still_gives(): void
    {
        $this->signInAsMember();
        $this->keepCode();
        $this->scriptMembersEvent();
        $this->scriptCode('open', ['price' => C::money(3500), 'yours' => ['mayRegister' => true, 'missing' => null, 'toSign' => [], 'others' => []]]);
        $this->api->respond('POST', '/api/v1/people/'.$this->personId.'/registrations', 201, ['registrations' => [self::registration('confirmed')], 'charge' => null]);

        $this->post($this->path().'/registrations', ['idempotencyKey' => str_repeat('b', 32), 'method' => 'saved', 'walkInAmount' => '3500 USD'])->assertStatus(303);

        $calls = $this->api->callsTo('POST', '/api/v1/people/'.$this->personId.'/registrations');
        $this->assertCount(1, $calls);
        $this->assertSame(['amount' => 3500, 'currency' => 'USD'], $calls[0]['body']['expectedTotal'] ?? null, 'The amount the page drew is sent.');
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/sessions/'.$this->sessionId.'/purchases'));
    }

    public function test_at_an_event_with_several_levels_the_code_is_priced_at_the_level_chosen_and_the_press_sends_it(): void
    {
        $this->signInAsMember();
        $this->keepCode();
        $this->savedMethod();
        $this->scriptEvent(['priceFor' => 'member', 'severalPricingLevels' => true, 'pricingLevels' => [
            PricingLevelAnswers::level(PricingLevelAnswers::ID, 'Regular', C::money(2000), C::money(3500)),
            PricingLevelAnswers::level('Leveel02', 'VIP', C::money(6000), C::money(8000)),
        ]]);
        $this->scriptCode('open', ['price' => C::money(100), 'yours' => ['mayRegister' => true, 'missing' => null, 'toSign' => [], 'others' => []]]);
        $atVip = ['id' => $this->codeId, 'etag' => '"r2b8ec1c6e68e24674eebe4f536840446"', 'sessionId' => $this->sessionId, 'createdAt' => A::MOMENT, 'expiresAt' => $this->expiresAt->format('Y-m-d\TH:i:s\Z'), 'status' => 'open',
            'session' => $this->session, 'price' => C::money(8000), 'yours' => ['mayRegister' => true, 'missing' => null, 'toSign' => [], 'others' => []]];
        $this->api->respondTo('GET', '/api/v1/walkInCodes/'.$this->codeId, ['secret' => self::SECRET, 'pricingLevelId' => PricingLevelAnswers::ID], 200, [...$atVip, 'price' => C::money(3500)]);

        $side = self::part((string) $this->get($this->sessionPage($this->path()))->assertOk()->getContent(), 'eventRegisterMember');

        $this->assertStringContainsString('data-testid="eventLevelChoice"', $side);
        $this->assertStringContainsString('name="walkInAmount" value="3500 USD"', $side, 'The code is priced at the level the choice starts on.');
        $this->api->respondTo('GET', '/api/v1/walkInCodes/'.$this->codeId, ['secret' => self::SECRET, 'pricingLevelId' => 'Leveel02'], 200, $atVip);
        $this->api->respond('POST', '/api/v1/people/'.$this->personId.'/registrations', 201, ['registrations' => [self::registration('confirmed')], 'charge' => null]);

        $this->post($this->path().'/registrations', ['idempotencyKey' => str_repeat('b', 32), 'method' => 'saved', 'walkInAmount' => '8000 USD', PricingLevelChoices::OF_FIELD => [PricingLevelChoices::SELF => 'Leveel02']])->assertStatus(303);

        $body = $this->api->callsTo('POST', '/api/v1/people/'.$this->personId.'/registrations')[0]['body'];
        $this->assertSame(['Leveel02'], $body['pricingLevelIds'] ?? null);
        $this->assertSame(['amount' => 8000, 'currency' => 'USD'], $body['expectedTotal'] ?? null, 'The amount is checked against the code read at the level chosen.');
    }

    public function test_the_persons_credit_is_shown_below_the_price_and_the_saved_card_is_charged_what_is_due(): void
    {
        $this->signInAsMember();
        $this->keepCode();
        $this->savedMethod();
        $this->scriptMembersEvent(['yours' => self::yours(false, 'forMembers', 'This is for members.')]);
        $code = ['etag' => '"rcec78a304d0764213a8442945a465eab"', 'price' => C::money(3500), 'creditApplied' => C::money(1000), 'amountDue' => C::money(2500), 'yours' => ['mayRegister' => true, 'missing' => null, 'toSign' => [], 'others' => []]];
        $this->scriptCode('open', $code);

        $side = self::part((string) $this->get($this->sessionPage($this->path()))->assertOk()->getContent(), 'eventRegisterMember');

        $this->assertInOrderOf($side, ['Credit', '−$10.00', 'You pay', '$25.00', 'name="walkInAmount" value="2500 USD"', 'Register and pay $25.00']);
        $this->scriptCode('open', $code);
        $this->api->respond('POST', '/api/v1/people/'.$this->personId.'/registrations', 201, ['registrations' => [self::registration('confirmed')], 'charge' => null]);
        $this->post($this->path().'/registrations', ['idempotencyKey' => str_repeat('b', 32), 'method' => 'saved', 'walkInAmount' => '2500 USD'])->assertStatus(303);
        $this->assertSame(['amount' => 2500, 'currency' => 'USD'], $this->api->callsTo('POST', '/api/v1/people/'.$this->personId.'/registrations')[0]['body']['expectedTotal'] ?? null, 'What is due is sent.');
    }

    /**
     * Assert that some words stand in a part of a page in their order.
     *
     * @param  string  $html  The part.
     * @param  list<string>  $words  The words, in order.
     */
    private function assertInOrderOf(string $html, array $words): void
    {
        $at = 0;
        foreach ($words as $word) {
            $found = strpos($html, $word, $at);
            $this->assertNotFalse($found, "\"{$word}\" stands in order.");
            $at = $found + strlen($word);
        }
    }

    public function test_a_price_changed_since_the_page_was_drawn_is_drawn_again_from_a_fresh_read_with_the_servers_words(): void
    {
        $this->signInAsMember();
        $this->keepCode();
        $this->savedMethod();
        $this->scriptMembersEvent();
        $this->scriptCode('open', ['price' => C::money(3500), 'yours' => ['mayRegister' => true, 'missing' => null, 'toSign' => [], 'others' => []]]);
        $this->api->respond('POST', '/api/v1/people/'.$this->personId.'/registrations', 409, A::refusal('priceChanged', 'This costs $41.00. Check the amount and try again.'));

        $this->post($this->path().'/registrations', ['idempotencyKey' => str_repeat('m', 32), 'method' => 'saved', 'walkInAmount' => '3500 USD'])->assertStatus(303)->assertRedirect('http://localhost'.$this->path());
        $this->scriptCode('open', ['price' => C::money(4100), 'yours' => ['mayRegister' => true, 'missing' => null, 'toSign' => [], 'others' => []]]);

        $page = (string) $this->get($this->sessionPage($this->path()))->assertOk()->getContent();
        $side = self::part($page, 'eventRegisterMember');
        $this->assertStringContainsString('This costs $41.00. Check the amount and try again.', self::part($side, 'eventRefused'), 'The server\'s words at the top of the side.');
        $this->assertStringContainsString('Register and pay $41.00', $side, 'The new amount, from a fresh read.');
        $this->assertStringContainsString('name="walkInAmount" value="4100 USD"', $side);
        $this->assertNotNull(session(WalkInCodes::SESSION)[$this->sessionId] ?? null, 'The code is kept.');
    }

    /**
     * @return array<string, array{0: array<string, string>}>
     */
    public static function noAmountShown(): array
    {
        return [
            'no amount drawn' => [['method' => 'saved']],
            'another amount drawn' => [['method' => 'saved', 'walkInAmount' => '2000 USD']],
        ];
    }

    /**
     * @param  array<string, string>  $form  What the form sends beside its key.
     */
    #[DataProvider('noAmountShown')]
    public function test_a_press_from_a_page_that_did_not_draw_the_amount_goes_the_way_of_another_card(array $form): void
    {
        $this->signInAsMember();
        $this->keepCode();
        $this->scriptMembersEvent();
        $this->scriptCode('open', ['price' => C::money(3500), 'yours' => ['mayRegister' => true, 'missing' => null, 'toSign' => [], 'others' => []]]);
        $this->api->respond('POST', '/api/v1/sessions/'.$this->sessionId.'/purchases', 409, A::refusal('sessionCanceled', 'This class is canceled.'));

        $this->post($this->path().'/registrations', ['idempotencyKey' => str_repeat('c', 32), ...$form])->assertStatus(303);

        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/people/'.$this->personId.'/registrations'), 'The saved card is not charged.');
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/sessions/'.$this->sessionId.'/purchases'));
    }

    public function test_a_seat_the_codes_read_gives_0_for_reads_as_free_on_both_sides(): void
    {
        $this->keepCode();
        $this->scriptEvent();
        $this->scriptCode('open', ['price' => C::money(0)]);

        $nonmember = self::part((string) $this->get($this->sessionPage($this->path()))->assertOk()->getContent(), 'eventRegisterNonmember');

        $this->assertStringContainsString('Free', $nonmember);
        $this->assertStringContainsString('>Register</button>', $nonmember);
        $this->assertStringNotContainsString('Continue to payment', $nonmember);
    }

    public function test_a_priced_seat_the_codes_read_gives_no_price_for_draws_no_amount_and_nothing_free_and_goes_to_the_checkout(): void
    {
        $this->keepCode();
        $this->scriptEvent();
        $this->scriptCode('open');

        $nonmember = self::part((string) $this->get($this->sessionPage($this->path()))->assertOk()->getContent(), 'eventRegisterNonmember');

        $this->assertStringNotContainsString('Free', $nonmember);
        $this->assertStringNotContainsString('$', $nonmember, 'No amount is drawn.');
        $this->assertStringContainsString('Continue to payment', $nonmember);

        $this->signInAsMember();
        $this->savedMethod();
        $this->scriptCode('open', ['yours' => ['mayRegister' => true, 'missing' => null, 'toSign' => [], 'others' => []]]);
        $side = self::part((string) $this->get($this->sessionPage($this->path()))->assertOk()->getContent(), 'eventRegisterMember');
        $this->assertStringNotContainsString('Free', $side);
        $this->assertStringNotContainsString('$', $side, 'No amount is drawn.');
        $this->assertStringNotContainsString('Visa ending 4242', $side, 'The saved card is not offered.');
        $this->assertStringNotContainsString('name="walkInAmount"', $side);
        $this->assertStringContainsString('>Register and pay</button>', $side);
        $this->api->respond('POST', '/api/v1/sessions/'.$this->sessionId.'/purchases', 409, A::refusal('sessionCanceled', 'This class is canceled.'));

        $this->post($this->path().'/registrations', ['idempotencyKey' => str_repeat('k', 32), 'method' => 'another'])->assertStatus(303);

        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/people/'.$this->personId.'/registrations'), 'The saved card is not charged.');
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/sessions/'.$this->sessionId.'/purchases'), 'The checkout shows its own total.');
    }

    public function test_the_visitors_press_carries_the_code_and_brings_no_guest(): void
    {
        $this->keepCode();
        $this->scriptEvent(['guestLimit' => 3]);
        $this->scriptCode('open');
        $this->assertStringNotContainsString('name="guestCount"', $this->get($this->sessionPage($this->path()))->getContent() ?: '');
        $purchaseId = A::id('purchase');
        $this->api->respond('POST', '/api/v1/sessions/'.$this->sessionId.'/purchases', 201, ['purchase' => self::purchase($purchaseId, $this->sessionId, ['agreements' => [['documentId' => 'liabc48a', 'versionNumber' => 1, 'title' => 'Liability waiver', 'attendee' => 0, 'signed' => false, 'required' => true, 'guardianSigns' => false]]]), 'secret' => self::PURCHASE_SECRET]);

        $this->post($this->path().'/purchases', ['idempotencyKey' => str_repeat('a', 32), 'name' => 'Sample Person', 'email' => 'person@example.org', 'emailConfirmation' => 'person@example.org', 'guestCount' => '2'])->assertStatus(303);

        $body = $this->api->callsTo('POST', '/api/v1/sessions/'.$this->sessionId.'/purchases')[0]['body'];
        $this->assertSame(['id' => $this->codeId, 'secret' => self::SECRET], $body['walkInCode'] ?? null);
        $this->assertArrayNotHasKey('guestCount', $body);
    }

    public function test_a_party_the_codes_read_names_is_priced_by_the_quote_and_sent_with_the_attendees_and_that_amount(): void
    {
        $child = A::personSummary('child', 'Sample Child');
        $this->signInAsMember();
        $this->savedMethod();
        $this->keepCode();
        $this->scriptEvent(['etag' => '"rffb60232699f992eb045845299ee03fb"', 'priceFor' => 'member', 'pricingLevels' => PricingLevelAnswers::one(C::money(3000), C::money(3500), null), 'guestLimit' => 2,
            'seats' => ['limit' => 8, 'left' => 0, 'status' => 'full', 'waitlistOpen' => true, 'reservedForWaitlistUntil' => null], 'yours' => self::yours(false, 'sessionFull', 'This class is full.')]);
        $this->scriptCode('open', ['price' => C::money(3000), 'yours' => ['mayRegister' => true, 'missing' => null, 'toSign' => [], 'others' => [C::other($child, under18: true)]]]);
        $both = C::money(6500);
        $this->api->respond('POST', '/api/v1/quotePrice', 200, CreditAnswers::off($both, ['lines' => [], 'beforeTax' => $both, 'tax' => C::money(0), 'total' => $both]));
        $this->withSession(['_old_input' => ['who' => [$this->personId, $child['id']]]]);

        $side = self::part((string) $this->get($this->sessionPage($this->path()))->assertOk()->getContent(), 'eventRegisterMember');

        $this->assertSame([['type' => 'classSeat', 'thingId' => $this->sessionId], ['type' => 'classSeat', 'thingId' => $this->sessionId, 'personId' => $child['id']]], $this->api->callsTo('POST', '/api/v1/quotePrice')[0]['body']['items'] ?? null, 'The party is quoted, each seat for its person.');
        $this->assertInOrder($side, ['Attendees', 'value="'.$this->personId.'" checked', 'value="'.$child['id'].'" checked', 'Register and pay $65.00']);
        $this->assertStringContainsString('name="shown" value="6500 USD"', $side);
        foreach (['name="guestCount"', 'name="walkInAmount"', 'data-testid="eventWaitlist'] as $absent) {
            $this->assertStringNotContainsString($absent, $side);
        }
        $this->api->respond('POST', '/api/v1/people/'.$this->personId.'/registrations', 201, ['registrations' => [self::registration('confirmed')], 'charge' => null]);

        $this->post($this->path().'/registrations', ['idempotencyKey' => str_repeat('g', 32), 'method' => 'saved', 'whoAsked' => '1', 'who' => [$this->personId, $child['id']], 'shown' => '6500 USD', 'shownFor' => $this->personId.','.$child['id']])->assertStatus(303);

        $this->assertSame(['sessionId' => $this->sessionId, 'attendeeIds' => [$child['id']], 'walkInCode' => ['id' => $this->codeId, 'secret' => self::SECRET], 'expectedTotal' => ['amount' => 6500, 'currency' => 'USD']], $this->api->callsTo('POST', '/api/v1/people/'.$this->personId.'/registrations')[0]['body']);
    }

    public function test_a_visitors_child_rows_are_sent_with_the_code(): void
    {
        $this->keepCode();
        $this->scriptEvent();
        $this->scriptCode('open', ['price' => C::money(3500)]);
        $this->assertStringContainsString('Add a child', (string) $this->get($this->sessionPage($this->path()))->getContent());
        $this->api->respond('POST', '/api/v1/sessions/'.$this->sessionId.'/purchases', 201, ['purchase' => self::purchase(A::id('purchase'), $this->sessionId, ['quantity' => 2, 'agreements' => [['documentId' => 'liabc48a', 'versionNumber' => 1, 'title' => 'Liability waiver', 'attendee' => 0, 'signed' => false, 'required' => true, 'guardianSigns' => false]]]), 'secret' => self::PURCHASE_SECRET]);
        $born = CarbonImmutable::now('UTC')->subYears(9)->format('Y-m-d');

        $this->post($this->path().'/purchases', ['idempotencyKey' => str_repeat('h', 32), 'name' => 'Sample Person', 'email' => 'person@example.org', 'emailConfirmation' => 'person@example.org',
            'childRows' => '1', 'attends' => '1', 'children' => [['name' => 'Sample Child', 'dateOfBirth' => $born]]])->assertStatus(303);

        $body = $this->api->callsTo('POST', '/api/v1/sessions/'.$this->sessionId.'/purchases')[0]['body'];
        $this->assertSame([['name' => 'Sample Child', 'dateOfBirth' => $born]], $body['children'] ?? null);
        $this->assertSame(['id' => $this->codeId, 'secret' => self::SECRET], $body['walkInCode'] ?? null);
        $this->assertArrayNotHasKey('guestCount', $body);
    }

    public function test_a_press_with_no_code_kept_carries_none(): void
    {
        $this->scriptEvent();
        $this->api->respond('POST', '/api/v1/sessions/'.$this->sessionId.'/purchases', 409, A::refusal('sessionFull', 'This class is full.'));

        $this->post($this->path().'/purchases', ['idempotencyKey' => str_repeat('a', 32), 'name' => 'Sample Person', 'email' => 'person@example.org', 'emailConfirmation' => 'person@example.org'])->assertStatus(303);

        $body = $this->api->callsTo('POST', '/api/v1/sessions/'.$this->sessionId.'/purchases')[0]['body'];
        $this->assertIsArray($body);
        $this->assertArrayNotHasKey('walkInCode', $body);
    }

    public function test_a_code_kept_for_one_event_is_carried_by_no_press_on_another_events_page(): void
    {
        $this->keepCode();
        $otherId = A::id('otherEvent');
        $this->signInAsMember();
        $this->api->respond('POST', '/api/v1/sessions/'.$otherId.'/purchases', 409, A::refusal('sessionFull', 'This class is full.'));
        $this->api->respond('POST', '/api/v1/people/'.$this->personId.'/registrations', 409, A::refusal('sessionFull', 'This class is full.'));

        $this->post('/sessions/'.$otherId.'/registrations', ['idempotencyKey' => str_repeat('e', 32)])->assertStatus(303);
        $this->post('/sessions/'.$otherId.'/registrations', ['idempotencyKey' => str_repeat('f', 32), 'method' => 'another'])->assertStatus(303);

        $registered = $this->api->callsTo('POST', '/api/v1/people/'.$this->personId.'/registrations')[0]['body'];
        $this->assertIsArray($registered);
        $this->assertArrayNotHasKey('walkInCode', $registered);
        $started = $this->api->callsTo('POST', '/api/v1/sessions/'.$otherId.'/purchases')[0]['body'];
        $this->assertIsArray($started);
        $this->assertArrayNotHasKey('walkInCode', $started);
    }

    public function test_the_members_side_takes_what_the_code_is_to_them_and_its_saved_card_press_carries_the_code(): void
    {
        $this->signInAsMember();
        $this->keepCode();
        $this->scriptEvent(['etag' => '"rffb60232699f992eb045845299ee03fb"', 'priceFor' => 'member', 'pricingLevels' => PricingLevelAnswers::one(C::money(0), C::money(3500), null),
            'seats' => ['limit' => 8, 'left' => 0, 'status' => 'full', 'waitlistOpen' => true, 'reservedForWaitlistUntil' => null],
            'yours' => self::yours(false, 'sessionFull', 'This class is full.')]);
        $this->scriptCode('open', ['price' => C::money(0), 'yours' => ['mayRegister' => true, 'missing' => null, 'toSign' => [], 'others' => []]]);

        $side = self::part((string) $this->get($this->sessionPage($this->path()))->assertOk()->getContent(), 'eventRegisterMember');

        $this->assertStringContainsString('>Register</button>', $side);
        $this->assertStringNotContainsString('This class is full.', $side);
        $this->assertStringContainsString('name="walkInAmount" value="0 USD"', $side);
        $this->api->respond('POST', '/api/v1/people/'.$this->personId.'/registrations', 201, ['registrations' => [self::registration('confirmed')], 'charge' => null]);

        $this->post($this->path().'/registrations', ['idempotencyKey' => str_repeat('b', 32), 'walkInAmount' => '0 USD'])->assertStatus(303);

        $this->assertSame(['sessionId' => $this->sessionId, 'walkInCode' => ['id' => $this->codeId, 'secret' => self::SECRET], 'expectedTotal' => ['amount' => 0, 'currency' => 'USD']], $this->api->callsTo('POST', '/api/v1/people/'.$this->personId.'/registrations')[0]['body'], 'A free seat is sent as 0.');
    }

    public function test_a_walk_in_codes_panel_lists_each_the_code_says_is_left_to_sign(): void
    {
        $this->signInAsMember();
        $this->keepCode();
        $this->scriptEvent(['etag' => '"r8586889d810bc305c84524947a013eee"', 'agreementsAsked' => true, 'priceFor' => 'member', 'pricingLevels' => PricingLevelAnswers::one(C::money(0), C::money(3500), null),
            'documents' => [['id' => A::id('laserRules'), 'etag' => '"re35475ca82535ac4c89a64f3a3e88d78"', 'title' => 'Laser safety rules', 'description' => '', 'version' => 1, 'bodyFormat' => 'markdown', 'mustBeSigned' => true, 'linkUrl' => null]], 'yours' => self::yours(true)]);
        $this->scriptCode('open', ['price' => C::money(0), 'yours' => ['mayRegister' => true, 'missing' => null,
            'toSign' => [['documentId' => 'liabc48a', 'versionNumber' => 3, 'title' => 'Liability waiver'], ['documentId' => A::id('laserRules'), 'versionNumber' => 2, 'title' => 'Laser safety rules']], 'others' => []]]);

        $side = self::part((string) $this->get($this->sessionPage($this->path()))->assertOk()->getContent(), 'eventRegisterMember');

        $this->assertSame(2, substr_count($side, 'data-testid="eventToSignItem"'), 'Each the code\'s read names is offered, not the session\'s own list.');
        $this->assertStringContainsString('href="/portal/agreements/'.A::id('laserRules').'/versions/2?session='.$this->sessionId.'"', $side);
        $this->assertStringContainsString('href="/portal/agreements/liabc48a/versions/3?session='.$this->sessionId.'"', $side);
    }

    public function test_the_members_another_card_press_carries_the_code(): void
    {
        $this->signInAsMember();
        $this->keepCode();
        $this->scriptEvent();
        $this->api->respond('POST', '/api/v1/sessions/'.$this->sessionId.'/purchases', 409, A::refusal('sessionCanceled', 'This class is canceled.'));

        $this->post($this->path().'/registrations', ['idempotencyKey' => str_repeat('c', 32), 'method' => 'another'])->assertStatus(303);

        $this->assertSame(['walkInCode' => ['id' => $this->codeId, 'secret' => self::SECRET]], $this->api->callsTo('POST', '/api/v1/sessions/'.$this->sessionId.'/purchases')[0]['body']);
        $this->assertNotNull(session(WalkInCodes::SESSION)[$this->sessionId] ?? null, 'A refusal of something else keeps the code.');
    }

    public function test_an_age_line_the_code_does_not_lift_draws_register_disabled_with_the_servers_words_under_it(): void
    {
        $this->signInAsMember();
        $this->keepCode();
        $this->scriptEvent(['yours' => self::yours(true)]);
        $this->scriptCode('open', ['yours' => ['mayRegister' => false, 'missing' => ['code' => 'guardianNeeded', 'words' => 'A parent or guardian registers you for this class.'], 'toSign' => [], 'others' => []]]);

        $side = self::part((string) $this->get($this->sessionPage($this->path()))->assertOk()->getContent(), 'eventRegisterMember');

        $this->assertInOrder($side, ['<button type="button" class="btn btn-primary w-100" disabled="" data-testid="eventRegisterButton">Register</button>', 'data-testid="eventMissing"', 'A parent or guardian registers you for this class.']);
        $this->assertStringNotContainsString('<form', $side);
    }

    public function test_a_block_the_code_does_not_lift_draws_register_disabled_with_the_servers_words_under_it(): void
    {
        $this->signInAsMember();
        $this->keepCode();
        $this->scriptEvent(['yours' => self::yours(true)]);
        $this->scriptCode('open', ['yours' => ['mayRegister' => false, 'missing' => ['code' => 'registrationBlocked', 'words' => "You can't register for classes until Friday, December 18."], 'toSign' => [], 'others' => []]]);

        $side = self::part((string) $this->get($this->sessionPage($this->path()))->assertOk()->getContent(), 'eventRegisterMember');

        $this->assertInOrder($side, ['<button type="button" class="btn btn-primary w-100" disabled="" data-testid="eventRegisterButton">Register</button>', 'data-testid="eventBlocked"', "You can't register for classes until Friday, December 18."]);
        $this->assertStringNotContainsString('<form', $side);
    }

    public function test_an_address_refused_with_the_code_kept_is_said_in_the_servers_words_at_the_top_and_at_the_email_and_nothing_more(): void
    {
        $this->keepCode();
        $this->scriptEvent();
        $this->scriptCode('open');
        $words = "We can't register this address online. Please contact us.";
        $this->api->respond('POST', '/api/v1/sessions/'.$this->sessionId.'/purchases', 422, A::refusal('emailRefused', $words, ['email' => $words]));

        $this->post($this->path().'/purchases', ['idempotencyKey' => str_repeat('a', 32), 'name' => 'Sample Person', 'email' => 'person@example.org', 'emailConfirmation' => 'person@example.org'])->assertStatus(303);
        $side = self::part((string) $this->get($this->sessionPage($this->path()))->assertOk()->getContent(), 'eventRegisterNonmember');

        $this->assertInOrder($side, ['data-testid="eventNonmemberRefused"', $words, 'value="Sample Person"', 'class="form-control is-invalid" id="startPurchase-email" name="email"', 'value="person@example.org"', $words]);
        $this->assertSame(2, substr_count($side, 'register this address online'), 'The words are said twice and nothing else is said of it.');
    }

    public function test_a_refusal_of_the_code_forgets_it_and_the_page_is_drawn_as_for_anybody_with_the_servers_words(): void
    {
        $this->keepCode();
        $this->scriptEvent(['seats' => ['limit' => 8, 'left' => 0, 'status' => 'full', 'waitlistOpen' => true, 'reservedForWaitlistUntil' => null]]);
        $this->api->respond('POST', '/api/v1/sessions/'.$this->sessionId.'/purchases', 422, A::refusal('walkInCodeRefused', 'This code no longer works. Ask the instructor for a new one.'));

        $this->post($this->path().'/purchases', ['idempotencyKey' => str_repeat('a', 32), 'name' => 'Sample Person', 'email' => 'person@example.org', 'emailConfirmation' => 'person@example.org'])->assertStatus(303);

        $this->assertSame([], session(WalkInCodes::SESSION));
        $page = (string) $this->get($this->sessionPage($this->path()))->assertOk()->getContent();
        $this->assertStringContainsString('This code no longer works. Ask the instructor for a new one.', $page);
        $this->assertStringContainsString('eventJoinWaitlist', $page, 'Drawn as for anybody: the full class offers its waiting list.');
        $this->assertStringNotContainsString(ShowSession::WALK_IN_LINE, $page);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/walkInCodes/'.$this->codeId));
    }

    public function test_a_refusal_of_the_code_is_drawn_on_the_short_page_of_an_event_for_members(): void
    {
        $this->keepCode();
        $this->scriptShortMembersEvent();
        $this->api->respond('GET', '/api/v1/plans', 200, A::list([]));
        $this->api->respond('POST', '/api/v1/sessions/'.$this->sessionId.'/purchases', 422, A::refusal('walkInCodeRefused', 'This code no longer works. Ask the instructor for a new one.'));

        $this->post($this->path().'/purchases', ['idempotencyKey' => str_repeat('a', 32), 'name' => 'Sample Person', 'email' => 'person@example.org', 'emailConfirmation' => 'person@example.org'])->assertStatus(303);
        $page = (string) $this->get($this->sessionPage($this->path()))->assertOk()->getContent();

        $this->assertStringContainsString('This code no longer works. Ask the instructor for a new one.', self::part($page, 'eventMembersRefused'));
        $this->assertStringContainsString(SessionPanel::FOR_MEMBERS, $page);
    }

    public function test_a_read_that_fails_keeps_the_code_and_says_the_page_could_not_be_loaded(): void
    {
        $this->keepCode();
        $this->api->respond('GET', '/api/v1/walkInCodes/'.$this->codeId, 503, A::refusal('unavailable', 'The server cannot answer now.'));

        $page = $this->get($this->sessionPage($this->path()))->assertStatus(503);

        $this->assertStringContainsString(ShowSession::NOT_LOADED, (string) $page->getContent());
        $this->assertNotNull(session(WalkInCodes::SESSION)[$this->sessionId] ?? null);
    }

    /**
     * @return array<string, array{0: int, 1: string}>
     */
    public static function notTheirs(): array
    {
        return ['not found' => [404, 'notFound'], 'ended' => [200, 'ended'], 'held by another' => [200, 'paying']];
    }

    #[DataProvider('notTheirs')]
    public function test_a_code_not_found_or_not_theirs_is_forgotten_and_the_page_drawn_as_for_anybody(int $status, string $what): void
    {
        $this->keepCode();
        $this->scriptEvent();
        if ($status === 404) {
            $this->api->respond('GET', '/api/v1/walkInCodes/'.$this->codeId, 404, A::refusal('notFound', 'There is no such code.'));
        } else {
            $this->scriptCode($what, withEvent: false);
        }

        $page = (string) $this->get($this->sessionPage($this->path()))->assertOk()->getContent();

        $this->assertStringNotContainsString(ShowSession::WALK_IN_LINE, $page);
        $this->assertSame([], session(WalkInCodes::SESSION));
    }

    public function test_the_keeper_drops_a_code_past_the_moment_it_runs_out(): void
    {
        $this->scriptEvent();
        $this->scriptCode('open');
        $this->get('/walk-in?code='.$this->codeId.'&secret='.self::SECRET)->assertStatus(303);
        $this->assertNotNull(session(WalkInCodes::SESSION)[$this->sessionId] ?? null, 'Kept until it runs out.');
        $this->travelTo($this->expiresAt->addSecond());

        $page = (string) $this->get($this->sessionPage($this->path()))->assertOk()->getContent();

        $this->assertStringNotContainsString(ShowSession::WALK_IN_LINE, $page);
        $this->assertSame([], session(WalkInCodes::SESSION));
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/walkInCodes/'.$this->codeId), 'A code run out is not read again.');
    }

    public function test_a_code_a_members_press_went_through_with_is_not_dropped_by_time_and_the_page_says_they_are_on_the_roster(): void
    {
        $this->signInAsMember();
        $this->keepCode();
        $this->scriptMembersEvent();
        $this->scriptCode('open', ['price' => C::money(3500), 'yours' => ['mayRegister' => true, 'missing' => null, 'toSign' => [], 'others' => []]]);
        $this->api->respond('POST', '/api/v1/people/'.$this->personId.'/registrations', 201, ['registrations' => [self::registration('confirmed')], 'charge' => null]);
        $this->post($this->path().'/registrations', ['idempotencyKey' => str_repeat('b', 32), 'method' => 'saved', 'walkInAmount' => '3500 USD'])->assertStatus(303);
        $this->travelTo($this->expiresAt->addMinute());
        $this->scriptMembersEvent(['yours' => self::yours(false, registered: 'confirmed')]);
        $this->scriptCode('used', ['yours' => ['mayRegister' => false, 'missing' => ['code' => 'alreadyRegistered', 'words' => 'You are registered already.'], 'toSign' => [], 'others' => []]]);

        $page = (string) $this->get($this->sessionPage($this->path()))->assertOk()->getContent();

        $this->assertStringContainsString(ShowSession::ON_ROSTER, $page);
        $this->assertStringNotContainsString(SessionPanel::MEMBERS_ONLY, $page);
        $this->assertSame([], session(WalkInCodes::SESSION), 'Forgotten once the page has said so.');
    }

    public function test_a_code_a_visitors_purchase_opened_with_is_not_dropped_by_time_and_the_page_says_they_are_on_the_roster(): void
    {
        $this->keepCode();
        $this->scriptMembersEvent();
        $this->scriptCode('open', ['price' => C::money(3500)]);
        $purchaseId = A::id('purchase');
        $this->api->respond('POST', '/api/v1/sessions/'.$this->sessionId.'/purchases', 201, ['purchase' => self::purchase($purchaseId, $this->sessionId, ['agreements' => [['documentId' => 'liabc48a', 'versionNumber' => 1, 'title' => 'Liability waiver', 'attendee' => 0, 'signed' => false, 'required' => true, 'guardianSigns' => false]]]), 'secret' => self::PURCHASE_SECRET]);
        $this->post($this->path().'/purchases', ['idempotencyKey' => str_repeat('a', 32), 'name' => 'Sample Person', 'email' => 'person@example.org', 'emailConfirmation' => 'person@example.org'])->assertStatus(303);
        $this->travelTo($this->expiresAt->addMinute());
        $this->scriptShortMembersEvent();
        $this->scriptCode('used', withEvent: false);
        $this->api->respond('GET', '/api/v1/purchases/'.$purchaseId, 200, self::purchase($purchaseId, $this->sessionId, ['state' => 'completed', 'completedAt' => A::MOMENT]));

        $page = (string) $this->get($this->sessionPage($this->path()))->assertOk()->getContent();

        $this->assertStringContainsString(ShowSession::ON_ROSTER, $page);
        $this->assertStringNotContainsString(SessionPanel::MEMBERS_ONLY, $page);
        $this->assertSame([], session(WalkInCodes::SESSION), 'Forgotten once the page has said so.');
    }

    public function test_once_the_member_holds_a_registration_the_page_says_they_are_on_the_roster_and_forgets_the_code(): void
    {
        $this->signInAsMember();
        $this->keepCode();
        $this->scriptMembersEvent(['yours' => self::yours(false, registered: 'confirmed')]);
        $this->scriptCode('used', ['yours' => ['mayRegister' => false, 'missing' => ['code' => 'alreadyRegistered', 'words' => 'You are registered already.'], 'toSign' => [], 'others' => []]]);

        $page = (string) $this->get($this->sessionPage($this->path()))->assertOk()->getContent();

        $this->assertStringContainsString(ShowSession::ON_ROSTER, $page);
        $this->assertStringContainsString('You are registered', $page);
        $this->assertStringNotContainsString(SessionPanel::MEMBERS_ONLY, $page);
        $this->assertSame([], session(WalkInCodes::SESSION));
    }

    public function test_once_the_visitors_purchase_is_paid_the_page_says_they_are_on_the_roster_and_forgets_the_code(): void
    {
        $purchaseId = A::id('purchase');
        $this->keepCode([HeldPurchases::SESSION => [$this->sessionId => ['purchaseId' => $purchaseId, 'secret' => self::PURCHASE_SECRET, 'children' => 0, 'email' => 'person@example.org']]]);
        $this->scriptShortMembersEvent();
        $this->scriptCode('used', withEvent: false);
        $this->api->respond('GET', '/api/v1/purchases/'.$purchaseId, 200, self::purchase($purchaseId, $this->sessionId, ['state' => 'completed', 'completedAt' => A::MOMENT]));

        $page = (string) $this->get($this->sessionPage($this->path()))->assertOk()->getContent();

        $this->assertStringContainsString(ShowSession::ON_ROSTER, $page);
        $this->assertStringContainsString('You are registered', $page);
        $this->assertSame([], session(WalkInCodes::SESSION));
    }

    /**
     * Keep the code for the session in this browser's session, as the landing keeps it.
     *
     * @param  array<string, mixed>  $more  More of the session.
     */
    private function keepCode(array $more = []): void
    {
        $this->withSession([WalkInCodes::SESSION => [$this->sessionId => ['id' => $this->codeId, 'secret' => self::SECRET, 'expiresAt' => $this->expiresAt->getTimestamp()]], ...$more]);
    }

    /**
     * Script the code's read: with the session as scripted last, unless it is left out.
     *
     * @param  string  $status  How it stands.
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @param  bool  $withEvent  Whether the read gives the session.
     */
    private function scriptCode(string $status, array $fields = [], bool $withEvent = true): void
    {
        $this->api->fallback('GET', '/api/v1/walkInCodes/'.$this->codeId, 200, [
            'id' => $this->codeId,
            'etag' => '"r2b8ec1c6e68e24674eebe4f536840446"', 'sessionId' => $this->sessionId, 'createdAt' => A::MOMENT,
            'expiresAt' => $this->expiresAt->format('Y-m-d\TH:i:s\Z'), 'status' => $status,
            ...($withEvent && $this->session !== [] ? ['session' => $this->session] : []), ...$fields,
        ]);
    }

    /**
     * Script readSession's answer, which the code's read gives too: a class for everyone, in a
     * week's time unless `starts` says otherwise, with these fields in place of its own.
     *
     * @param  array<string, mixed>  $fields  Fields of the answer in place of the defaults.
     */
    private function scriptEvent(array $fields = []): void
    {
        $starts = $fields['starts'] ?? CarbonImmutable::now('UTC')->startOfDay()->addDays(7)->setTime(14, 0);
        unset($fields['starts']);
        $this->session = C::session('event', 'Sample class', $starts, ['dateOfBirthAsked' => false, ...$fields]);
        $this->api->fallback('GET', '/api/v1/sessions/'.$this->sessionId, 200, $this->session);
    }

    /**
     * Script a session for members, whole, as the code's read gives it; readSession is not scripted.
     *
     * @param  array<string, mixed>  $fields  Fields of the answer in place of the defaults.
     */
    private function scriptMembersEvent(array $fields = []): void
    {
        $starts = CarbonImmutable::now('UTC')->startOfDay()->addDays(7)->setTime(14, 0);
        $this->session = C::session('event', 'Members night', $starts, ['audience' => 'members', 'dateOfBirthAsked' => false, ...$fields]);
    }

    /**
     * Script readSession's short answer of a session for members, to a caller outside its audience.
     */
    private function scriptShortMembersEvent(): void
    {
        $starts = CarbonImmutable::now('UTC')->startOfDay()->addDays(7)->setTime(14, 0);
        $short = C::session('event', 'Members night', $starts, ['audience' => 'members', 'whole' => false, 'forWhom' => 'This is for members.']);
        $this->api->fallback('GET', '/api/v1/sessions/'.$this->sessionId, 200, array_intersect_key($short, array_flip(['id', 'etag', 'title', 'whoCanCome', 'startsAt', 'endsAt', 'startsOn', 'whole', 'type', 'program', 'forWhom'])));
    }

    /**
     * Script the person's saved card.
     */
    private function savedMethod(): void
    {
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId.'/paymentMethods', 200, A::list([[
            'id' => A::id('method'),
            'etag' => '"r0ce2fac7cc2be23f3376edbc82bfbd6c"', 'personId' => $this->personId, 'plugin' => ['id' => 'samplePayments', 'etag' => '"rf07b3a1be91d40d61bf863e1770efadb"', 'name' => 'samplePayments'], 'type' => 'card',
            'brand' => 'visa', 'lastFour' => '4242', 'expiryMonth' => 12, 'expiryYear' => 2040, 'savedAt' => A::MOMENT,
            'expiresBeforeNextRenewal' => false,
        ]]));
    }

    /**
     * What the session is to the caller, as the server answers it.
     *
     * @param  bool  $may  Whether they may register.
     * @param  ?string  $code  What is missing; null for nothing.
     * @param  string  $words  Its words.
     * @param  ?string  $registered  The state of their registration; null for none.
     * @return array<string, mixed>
     */
    private static function yours(bool $may, ?string $code = null, string $words = '', ?string $registered = null): array
    {
        return [
            'registration' => $registered === null ? null : C::yoursRegistration(A::id('registration'), state: $registered),
            'mayRegister' => $may,
            'missing' => $code === null ? null : ['code' => $code, 'words' => $words],
            'toSign' => [], 'paymentUnderWay' => false, 'waitlistEntry' => null,
            'mayMoveOrCancel' => false, 'mayMessage' => false, 'maySetLinks' => false, 'mayTakeAttendance' => false, 'maySubmitAttendance' => false,
        ];
    }

    /**
     * A purchase of one seat, as the server answers it.
     *
     * @param  string  $purchaseId  Its id.
     * @param  string  $sessionId  Its session.
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @return array<string, mixed>
     */
    private static function purchase(string $purchaseId, string $sessionId, array $fields = []): array
    {
        $money = C::money(3500);

        return CreditAnswers::purchase([
            'id' => $purchaseId,
            'etag' => '"rd9a46899b143eb178e9bb43a0bc0f8e3"', 'type' => 'registration', 'state' => 'open', 'expiresAt' => CarbonImmutable::now('UTC')->addMinutes(10)->format('Y-m-d\TH:i:s\Z'),
            'subject' => ['type' => 'event', 'id' => $sessionId, 'etag' => '"r9c170f8bec2f53412ec97ad66db2f363"', 'name' => 'Sample class'], 'quantity' => 1,
            'price' => ['lines' => [['type' => 'classSeat', 'forId' => $sessionId, 'words' => 'A seat', 'listPrice' => $money, 'adjustments' => [], 'beforeTax' => $money, 'taxes' => [], 'total' => $money]], 'beforeTax' => $money, 'tax' => C::money(0), 'total' => $money],
            'discountCodeApplied' => false, 'paymentUnderWay' => false, 'savesMethod' => false, 'checkoutUse' => 'singlePayments', 'agreements' => [], 'checkoutId' => null, 'made' => [], 'unfulfilledReason' => null, 'refund' => null,
            'createdAt' => A::MOMENT, 'completedAt' => null, 'canceledAt' => null, ...$fields,
        ]);
    }

    /**
     * A registration as the server answers it.
     *
     * @param  string  $state  Its state.
     * @return array<string, mixed>
     */
    private static function registration(string $state): array
    {
        return [
            'id' => A::id('registration'),
            'etag' => '"r6253b01cd5ceecddd77f1d06bd54a427"', 'session' => ['id' => A::id('event'), 'etag' => '"r70f390ef25cef435638d7d69fd0b6d2d"', 'name' => 'Sample class'],
            'person' => A::personSummary('signedIn', 'Sample Member'), 'registeredBy' => A::personSummary('signedIn', 'Sample Member'), 'registeredByIntegrationKey' => null,
            'state' => $state, 'priceFor' => 'member', 'price' => C::money(0), 'invoiceId' => null, 'withoutCharge' => false,
            'reason' => null, 'createdAt' => A::MOMENT, 'confirmedAt' => A::MOMENT, 'canceledAt' => null, 'pricingLevel' => PricingLevelAnswers::summary(), 'cancelReason' => null, 'fullRefundUntil' => null,
            'mayCancel' => true, 'sessionStartsAt' => '2030-01-15T09:30:00Z', 'mayCancelUntil' => '2030-01-15T09:30:00Z', 'mayChangePricingLevel' => false, 'mayMessage' => false, 'mayMessageUntil' => null, 'messageCount' => 0, 'pricingLevelChangeUntil' => null, 'materialsFeeKeptFrom' => null, 'guestCount' => 0, 'restsOn' => [], 'linked' => [], 'noShow' => null, 'sessionReview' => null, 'passIssuedAt' => null, 'checkedInAt' => null, 'attendance' => null, 'completedAt' => null, 'notCompletedAt' => null,
        ];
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

    /**
     * The element whose id or test id is given, as the page draws it.
     *
     * @param  string  $html  The page.
     * @param  string  $id  The element's id.
     */
    private static function part(string $html, string $id): string
    {
        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $element = $document->getElementById($id) ?? $document->querySelector('[data-testid="'.$id.'"]');
        self::assertNotNull($element, 'The page draws '.$id.'.');

        return $document->saveHtml($element);
    }
}
