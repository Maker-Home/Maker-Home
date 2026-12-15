<?php

declare(strict_types=1);

namespace Tests\Feature\Links;

use App\Http\Controllers\Public\Sessions\HeldPurchases;
use App\Http\Controllers\Public\Sessions\PayForSessionPurchase;
use App\Http\Controllers\Public\Sessions\WaitlistWords;
use App\Http\Controllers\Public\Waitlist\ShowWaitlistLinkNotWorking;
use App\Http\Controllers\Public\Waitlist\ShowWaitlistPlace;
use App\Http\Middleware\RespondToModal;
use App\Services\Checkout\CheckoutSessions;
use App\Services\Links\LinkTokens;
use App\Support\Sessions\PricingLevelChoices;
use Carbon\CarbonImmutable;
use Dom\HTMLDocument;
use Illuminate\Contracts\Session\Session;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Portal\PortalTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;
use Tests\Support\CheckoutWayBack;
use Tests\Support\CreditAnswers;
use Tests\Support\InPlace;
use Tests\Support\PricingLevelAnswers;

/**
 * The pages a waiting list's link opens, for a place joined without signing in (docs/design.md EVT-31,
 * SEC-32), with the client faked. The landing exchanges the secret and goes on to the place's page,
 * keeping the token, and one that does not work leads to the page that says so. The place's page says
 * where the place stands in the server's state alone, with the presses that state offers. Taking the
 * seat, which pays, is tested whole: it opens the purchase with the name typed and the form's key, and
 * goes on to the session's page for an agreement not signed, to the checkout for the total the server answered,
 * or completes a free seat; a press sent again with the same key is answered as the first and opens no
 * second purchase; an offer that ended is drawn in the server's words and opens nothing; no page says the
 * seat is the person's before its purchase is paid or completed; and with no token it calls nothing. No
 * thanks and Leave the list end the place behind the kit's box, in place.
 */
final class WaitlistLinksTest extends PortalTestCase
{
    private const string LINK_SECRET = 'aWaitlistLinkSecretOfAtLeastOneHundredTwentyEightBits00';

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
    }

    public function test_the_landing_exchanges_the_secret_and_goes_on_to_the_places_page_and_changes_nothing(): void
    {
        $this->api->respond('POST', '/api/v1/linkSessions', 201, ['token' => self::LINK_TOKEN, 'expiresAt' => CarbonImmutable::now('UTC')->addMinutes(15)->format(C::MOMENT), 'type' => 'waitlistEntry', 'recordId' => $this->entryId]);

        $this->get('/waitlist/open?secret='.self::LINK_SECRET)->assertStatus(303)->assertRedirect('/waitlist/'.$this->entryId)->assertHeader('Referrer-Policy', 'no-referrer');

        $this->assertSame(['secret' => self::LINK_SECRET], $this->api->callsTo('POST', '/api/v1/linkSessions')[0]['body']);
        $session = (string) json_encode($this->app->make(Session::class)->all());
        $this->assertStringContainsString(self::LINK_TOKEN, $session, 'The token is kept.');
        $this->assertStringNotContainsString(self::LINK_SECRET, $session, 'The secret is kept nowhere.');
        $this->assertCount(1, $this->api->calls, 'Opening the link does nothing more.');
    }

    public function test_a_link_that_does_not_work_leads_to_the_page_that_says_so(): void
    {
        $this->api->respond('POST', '/api/v1/linkSessions', 401, A::refusal('linkRefused', 'This link does not work any more.'));

        $this->get('/waitlist/open?secret='.self::LINK_SECRET)->assertRedirect('/waitlist/notWorking');

        $page = $this->get('/waitlist/notWorking')->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $page->assertSeeInOrder([ShowWaitlistLinkNotWorking::TITLE, 'This link does not work any more.', ShowWaitlistLinkNotWorking::WORDS, 'See upcoming sessions'], false);
        $page->assertDontSee(self::LINK_SECRET);
        $this->assertNull(session(LinkTokens::SESSION));
    }

    /**
     * @return array<string, array{0: string, 1: ?int, 2: ?bool, 3: string, 4: bool, 5: ?string}>
     */
    public static function states(): array
    {
        return [
            'waiting' => ['waiting', 3, null, 'You\'re number 3 on the waiting list.', false, ShowWaitlistPlace::LEAVE],
            'offered to the place alone' => ['offered', 1, false, 'A seat is held for you until ', true, ShowWaitlistPlace::NO_THANKS],
            'offered to everyone waiting' => ['offered', 2, true, 'A seat is open. The first person on the list to take it has it, until ', true, ShowWaitlistPlace::LEAVE],
            'taken' => ['accepted', null, null, ShowWaitlistPlace::TAKEN, false, null],
            'left' => ['left', null, null, ShowWaitlistPlace::LEFT, false, null],
            'closed' => ['closed', null, null, ShowWaitlistPlace::CLOSED, false, null],
        ];
    }

    #[DataProvider('states')]
    public function test_the_places_page_says_where_it_stands_and_offers_what_that_state_allows(string $state, ?int $position, ?bool $shared, string $words, bool $take, ?string $leave): void
    {
        $this->holdToken();
        $this->scriptEntry($state, $position, $shared);
        $this->scriptEvent();

        $page = $this->get('/waitlist/'.$this->entryId)->assertOk()->assertHeader('Cache-Control', 'no-store, private');

        $page->assertSeeInOrder(['Sample class', 'href="http://localhost/sessions/'.$this->sessionId.'"', 'For 2 seats.', $words], false);
        $take ? $page->assertSee('>'.WaitlistWords::TAKE.'</button>', false) : $page->assertDontSee(WaitlistWords::TAKE);
        $take ? $page->assertSee('name="name"', false) : $page->assertDontSee('name="name"', false);
        if ($leave === null) {
            $page->assertDontSee('data-testid="waitlistLeave"', false);
        } else {
            $page->assertSeeInOrder(['data-testid="waitlistLeave"', $leave.'</summary>', ShowWaitlistPlace::LEAVE_TITLE], false);
        }
        $take ? $page->assertSee(ShowWaitlistPlace::PASSES_ON) : $page->assertDontSee(ShowWaitlistPlace::PASSES_ON);
        $this->assertSame($take ? 1 : 0, count($this->api->callsTo('GET', '/api/v1/sessions/'.$this->sessionId)), 'The session is read only for what Take the seat asks.');
    }

    public function test_take_the_seat_asks_the_date_of_birth_where_the_event_asks_it_and_is_a_page_of_its_own(): void
    {
        $this->holdToken();
        $this->scriptEntry('offered', 1, false);
        $this->scriptEvent(['dateOfBirthAsked' => true]);

        $html = (string) $this->get('/waitlist/'.$this->entryId)->assertOk()->getContent();

        $take = self::element($html, 'waitlistTake');
        $this->assertStringContainsString('data-mh-page', $take);
        $this->assertStringContainsString('name="dateOfBirth"', $take);
        $this->assertMatchesRegularExpression('#name="idempotencyKey" value="[0-9a-f]{32}"#', $take);
    }

    public function test_a_place_in_the_events_own_list_chooses_a_level_for_each_seat_and_taking_it_sends_them(): void
    {
        $this->holdToken();
        $this->scriptEntry('offered', 1, false);
        $this->scriptEvent(['severalPricingLevels' => true, 'pricingLevels' => [
            PricingLevelAnswers::level(PricingLevelAnswers::ID, 'Regular', C::money(0), C::money(0)),
            PricingLevelAnswers::level('LevelLevelLevelLevel02', 'VIP', C::money(0), C::money(0)),
        ]]);

        $take = self::element((string) $this->get('/waitlist/'.$this->entryId)->assertOk()->getContent(), 'waitlistTake');

        $this->assertSame(2, substr_count($take, 'data-testid="eventLevelChoice"'), 'One choice for each of the place\'s two seats.');
        $this->assertStringContainsString('name="'.PricingLevelChoices::OF_FIELD.'[seat2]"', $take);
        $this->api->respond('POST', '/api/v1/sessionWaitlistEntries/'.$this->entryId.'/purchases', 201, $this->started(0));
        $this->api->respond('POST', '/api/v1/purchases/'.$this->purchaseId.'/complete', 200, $this->purchase(0, ['state' => 'completed', 'completedAt' => A::MOMENT]));

        $this->post('/waitlist/'.$this->entryId.'/purchases', ['idempotencyKey' => str_repeat('d', 32), 'name' => 'Sample Visitor', PricingLevelChoices::OF_FIELD => ['seat1' => PricingLevelAnswers::ID, 'seat2' => 'LevelLevelLevelLevel02']]);

        $this->assertSame(['name' => 'Sample Visitor', 'pricingLevelIds' => [PricingLevelAnswers::ID, 'LevelLevelLevelLevel02']], $this->api->callsTo('POST', '/api/v1/sessionWaitlistEntries/'.$this->entryId.'/purchases')[0]['body']);
    }

    public function test_a_place_in_a_levels_list_says_its_level_and_draws_no_choice(): void
    {
        $this->holdToken();
        $this->api->respond('GET', '/api/v1/sessionWaitlistEntries/'.$this->entryId, 200, ['etag' => '"rc9d6952d71b2e7c3d1883a66e17a5f63"', ...$this->entry('offered', 1, false), 'pricingLevel' => PricingLevelAnswers::summary('VIP', 'LevelLevelLevelLevel02')]);
        $this->scriptEvent(['severalPricingLevels' => true, 'pricingLevels' => [
            PricingLevelAnswers::level(PricingLevelAnswers::ID, 'Regular', C::money(0), C::money(0)),
            PricingLevelAnswers::level('LevelLevelLevelLevel02', 'VIP', C::money(0), C::money(0), null, ['limit' => 1, 'soldOut' => true]),
        ]]);

        $html = (string) $this->get('/waitlist/'.$this->entryId)->assertOk()->getContent();

        $this->assertStringContainsString('A seat at VIP is held for you until ', $html);
        $this->assertStringNotContainsString('eventLevelChoice', self::element($html, 'waitlistTake'));
    }

    public function test_taking_a_free_seat_opens_its_purchase_with_the_name_and_key_completes_it_and_goes_to_the_event(): void
    {
        $this->holdToken();
        $this->api->respond('POST', '/api/v1/sessionWaitlistEntries/'.$this->entryId.'/purchases', 201, $this->started(0));
        $this->api->respond('POST', '/api/v1/purchases/'.$this->purchaseId.'/complete', 200, $this->purchase(0, ['state' => 'completed', 'completedAt' => A::MOMENT]));

        $this->post('/waitlist/'.$this->entryId.'/purchases', ['idempotencyKey' => str_repeat('d', 32), 'name' => 'Sample Visitor'])->assertStatus(303)->assertRedirect('/sessions/'.$this->sessionId);

        $accept = $this->api->callsTo('POST', '/api/v1/sessionWaitlistEntries/'.$this->entryId.'/purchases')[0];
        $this->assertSame(['name' => 'Sample Visitor'], $accept['body']);
        $this->assertSame(str_repeat('d', 32), $accept['headers']['Idempotency-Key'] ?? null);
        $completion = $this->api->callsTo('POST', '/api/v1/purchases/'.$this->purchaseId.'/complete')[0];
        $this->assertSame(['secret' => self::PURCHASE_SECRET], $completion['body']);
        $this->assertMatchesRegularExpression('#^[0-9a-f]{32}$#', $completion['headers']['Idempotency-Key'] ?? '');
        $this->assertNotSame(str_repeat('d', 32), $completion['headers']['Idempotency-Key'] ?? null, 'The completion has a key of its own, made from the form\'s.');
        $this->assertSame($this->purchaseId, $this->app->make(HeldPurchases::class)->find($this->sessionId)['purchaseId'] ?? null, 'Kept, so the session\'s page says how it stands.');
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/purchases/'.$this->purchaseId.'/checkouts'));
    }

    public function test_taking_a_seat_that_costs_money_goes_to_the_checkout_for_the_total_the_server_answered_and_completes_nothing(): void
    {
        $this->holdToken();
        $this->api->respond('POST', '/api/v1/sessionWaitlistEntries/'.$this->entryId.'/purchases', 201, $this->started(3500));
        $checkoutId = $this->scriptCheckout();

        $this->post('/waitlist/'.$this->entryId.'/purchases', ['idempotencyKey' => str_repeat('e', 32), 'name' => 'Sample Visitor', 'dateOfBirth' => '1990-04-02'])
            ->assertStatus(303)->assertRedirect('/checkout/'.$checkoutId);

        $this->assertSame(['name' => 'Sample Visitor', 'dateOfBirth' => '1990-04-02'], $this->api->callsTo('POST', '/api/v1/sessionWaitlistEntries/'.$this->entryId.'/purchases')[0]['body']);
        $call = $this->api->callsTo('POST', '/api/v1/purchases/'.$this->purchaseId.'/checkouts')[0];
        $this->assertSame(['secret' => self::PURCHASE_SECRET, 'pluginId' => A::id('plugin'), 'expectedTotal' => ['amount' => 3500, 'currency' => 'USD']], CheckoutWayBack::without($call['body']));
        $this->assertNotSame(str_repeat('e', 32), $call['headers']['Idempotency-Key'] ?? null, 'The checkout has a key of its own, made from the form\'s.');
        $kept = $this->app->make(Session::class)->get(CheckoutSessions::SESSION)[$checkoutId] ?? [];
        $this->assertSame(['/sessions/'.$this->sessionId, PayForSessionPurchase::BACK_LABEL], [$kept['backTo'] ?? null, $kept['backLabel'] ?? null], 'The checkout comes back to the session, whose page says how the purchase stands.');
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/purchases/'.$this->purchaseId.'/complete'), 'Nothing is completed before it is paid.');
    }

    public function test_while_a_check_is_asked_take_the_seat_draws_it_disabled_and_the_press_sends_its_answer_to_the_checkout(): void
    {
        $this->holdToken();
        $this->scriptEntry('offered', 1, false);
        $this->scriptEvent();
        $this->api->respond('GET', '/api/v1/organization', 200, ['etag' => '"rfaf124a2aa7e49160726e7d2c9cfc1b6"', ...A::organization('UTC'), 'challengeRequired' => true, 'referralsOn' => false, 'doorUnlockMaxSeconds' => 28800, 'gravatarEnabled' => true, 'feedbackButton' => true, 'adminMessageSender' => 'The admins', 'adminMessageSentAs' => 'organization']);
        $this->api->respond('GET', '/api/v1/checkoutState', 200, ['etag' => '"rce3da5aa90fc8ebabd012ba93e8d010e"', 'state' => 'open', 'challenge' => ['etag' => '"rfe7bf7fb2d5c2edcbc389b0b3c94af91"', 'challengeId' => 'aChallengeId', 'parameters' => [
            'scriptUrl' => 'https://checks.example.net/api.js', 'widgetClass' => 'service-check', 'renderFunction' => 'checks.render', 'siteKey' => 'aSiteKey',
        ]], 'pausedAt' => null, 'pauseCause' => null]);
        $page = $this->get('/waitlist/'.$this->entryId)->assertOk();
        $this->api->respond('POST', '/api/v1/sessionWaitlistEntries/'.$this->entryId.'/purchases', 201, $this->started(3500));
        $checkoutId = $this->scriptCheckout();

        $this->post('/waitlist/'.$this->entryId.'/purchases', ['idempotencyKey' => str_repeat('c', 32), 'name' => 'Sample Visitor', 'challengeAnswer' => 'aChallengeId.aToken'])
            ->assertRedirect('/checkout/'.$checkoutId);

        $take = self::element((string) $page->getContent(), 'waitlistTake');
        $this->assertStringContainsString('data-mh-challenge="aChallengeId"', $take);
        $this->assertStringContainsString('disabled="" data-mh-challenge-send="aChallengeId"', $take);
        $this->assertStringContainsString("script-src 'self' https://checks.example.net", (string) $page->headers->get('Content-Security-Policy'));
        $this->assertSame('aChallengeId.aToken', $this->api->callsTo('POST', '/api/v1/purchases/'.$this->purchaseId.'/checkouts')[0]['body']['challengeAnswer'] ?? null);
    }

    public function test_taking_a_seat_whose_purchase_asks_a_agreement_not_signed_goes_to_the_event_and_neither_pays_nor_completes(): void
    {
        $this->holdToken();
        $this->api->respond('POST', '/api/v1/sessionWaitlistEntries/'.$this->entryId.'/purchases', 201, $this->started(3500, ['agreements' => [
            ['documentId' => 'liabilityWaiverxxxxxxx', 'versionNumber' => 3, 'title' => 'Liability waiver', 'attendee' => 0, 'required' => true, 'signed' => false, 'guardianSigns' => false],
        ]]));

        $this->post('/waitlist/'.$this->entryId.'/purchases', ['idempotencyKey' => str_repeat('f', 32), 'name' => 'Sample Visitor'])->assertStatus(303)->assertRedirect('/sessions/'.$this->sessionId);

        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/purchases/'.$this->purchaseId.'/checkouts'));
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/purchases/'.$this->purchaseId.'/complete'));
        $this->assertSame($this->purchaseId, $this->app->make(HeldPurchases::class)->find($this->sessionId)['purchaseId'] ?? null, 'Kept, so the session\'s held step offers the agreement.');
    }

    public function test_a_press_sent_again_after_its_answer_was_lost_carries_the_same_key_and_opens_no_second_purchase(): void
    {
        $this->holdToken();
        $this->scriptEntry('offered', 1, false);
        $this->scriptEvent();
        $this->api->respond('POST', '/api/v1/sessionWaitlistEntries/'.$this->entryId.'/purchases', 503, A::refusal('unavailable', 'The member system is busy. Try again in a moment.'))
            ->respond('POST', '/api/v1/sessionWaitlistEntries/'.$this->entryId.'/purchases', 201, $this->started(0))
            ->respond('POST', '/api/v1/sessionWaitlistEntries/'.$this->entryId.'/purchases', 201, $this->started(0));
        $this->api->respond('POST', '/api/v1/purchases/'.$this->purchaseId.'/complete', 200, $this->purchase(0, ['state' => 'completed', 'completedAt' => A::MOMENT]));
        $key = str_repeat('a', 32);

        $this->post('/waitlist/'.$this->entryId.'/purchases', ['idempotencyKey' => $key, 'name' => 'Sample Visitor'])->assertRedirect('/waitlist/'.$this->entryId);
        $page = $this->get('/waitlist/'.$this->entryId)->assertOk();
        $page->assertSee('The member system is busy. Try again in a moment.');
        $page->assertSee('name="idempotencyKey" value="'.$key.'"', false);
        $page->assertSee('value="Sample Visitor"', false);
        $this->post('/waitlist/'.$this->entryId.'/purchases', ['idempotencyKey' => $key, 'name' => 'Sample Visitor'])->assertRedirect('/sessions/'.$this->sessionId);
        $this->post('/waitlist/'.$this->entryId.'/purchases', ['idempotencyKey' => $key, 'name' => 'Sample Visitor'])->assertRedirect('/sessions/'.$this->sessionId);

        $accepts = $this->api->callsTo('POST', '/api/v1/sessionWaitlistEntries/'.$this->entryId.'/purchases');
        $this->assertSame([$key, $key, $key], array_map(static fn (array $call): ?string => $call['headers']['Idempotency-Key'] ?? null, $accepts));
        $completions = $this->api->callsTo('POST', '/api/v1/purchases/'.$this->purchaseId.'/complete');
        $this->assertCount(2, $completions);
        $this->assertSame($completions[0]['headers']['Idempotency-Key'] ?? null, $completions[1]['headers']['Idempotency-Key'] ?? null, 'The completion sent again is the same one.');
    }

    public function test_an_offer_that_ended_is_drawn_again_in_the_servers_words_and_opens_nothing(): void
    {
        $this->holdToken();
        $this->api->respond('POST', '/api/v1/sessionWaitlistEntries/'.$this->entryId.'/purchases', 409, A::refusal('offerRanOut', 'The seat offered to you is no longer held. You are back on the waiting list.'));

        $this->post('/waitlist/'.$this->entryId.'/purchases', ['idempotencyKey' => str_repeat('b', 32), 'name' => 'Sample Visitor'])->assertStatus(303)->assertRedirect('/waitlist/'.$this->entryId);
        $this->scriptEntry('waiting', 4, null);
        $page = $this->get('/waitlist/'.$this->entryId)->assertOk();

        $page->assertSeeInOrder(['The seat offered to you is no longer held. You are back on the waiting list.', 'You\'re number 4 on the waiting list.'], false);
        $page->assertDontSee('>'.WaitlistWords::TAKE.'</button>', false);
        $this->assertNull($this->app->make(HeldPurchases::class)->find($this->sessionId), 'No purchase is kept.');
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/purchases/'.$this->purchaseId.'/complete'));
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/paymentPlugins'));
    }

    public function test_no_page_says_the_seat_is_the_persons_before_its_purchase_is_paid_or_completed(): void
    {
        $this->holdToken();
        $this->api->respond('POST', '/api/v1/sessionWaitlistEntries/'.$this->entryId.'/purchases', 201, $this->started(3500));
        $checkoutId = $this->scriptCheckout();
        $this->post('/waitlist/'.$this->entryId.'/purchases', ['idempotencyKey' => str_repeat('c', 32), 'name' => 'Sample Visitor'])->assertRedirect('/checkout/'.$checkoutId);
        $this->scriptEntry('accepted', null, null);

        $page = $this->get('/waitlist/'.$this->entryId)->assertOk();

        $page->assertSee(ShowWaitlistPlace::TAKEN);
        foreach (['You took the seat', 'You are registered', 'is yours.', 'Your seat is'] as $claim) {
            $page->assertDontSee($claim);
        }
        $page->assertDontSee('>'.WaitlistWords::TAKE.'</button>', false);
    }

    public function test_with_no_token_held_take_the_seat_and_leave_call_nothing_and_the_page_says_the_link_no_longer_works(): void
    {
        $this->post('/waitlist/'.$this->entryId.'/purchases', ['idempotencyKey' => str_repeat('a', 32), 'name' => 'Sample Visitor'])->assertRedirect('/waitlist/'.$this->entryId);
        $this->delete('/waitlist/'.$this->entryId)->assertRedirect('http://localhost/waitlist/'.$this->entryId);
        $this->get('/waitlist/'.$this->entryId)->assertOk()->assertSee(ShowWaitlistPlace::NOT_WORKING)->assertDontSee(WaitlistWords::TAKE);

        $this->assertSame([], array_filter($this->api->calls, static fn (array $call): bool => str_contains($call['path'], 'eventWaitlistEntries') || str_contains($call['path'], 'purchases')));
    }

    public function test_no_thanks_declines_the_seat_offered_in_place_and_the_place_is_drawn_ended(): void
    {
        $this->holdToken();
        $this->scriptEntry('offered', 1, false);
        $this->scriptEvent();
        $html = (string) $this->get('/waitlist/'.$this->entryId)->assertOk()->getContent();
        $this->assertStringContainsString('data-mh-target="'.ShowWaitlistPlace::PART.'"', self::element($html, 'waitlistLeave'));
        $this->api->forgetResponses();
        $this->api->respond('DELETE', '/api/v1/sessionWaitlistEntries/'.$this->entryId, 200, $this->entry('left', null, null));

        $this->call('DELETE', '/waitlist/'.$this->entryId, ['etag' => '"r0a0b0c0d0e0f00112233445566778899"'], [], [], InPlace::pressed(ShowWaitlistPlace::PART, url('/waitlist/'.$this->entryId)))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, url('/waitlist/'.$this->entryId));
        $this->scriptEntry('left', null, null);
        $html = (string) $this->get('/waitlist/'.$this->entryId, InPlace::read(ShowWaitlistPlace::PART))->assertOk()->getContent();
        $part = InPlace::parts($html, ShowWaitlistPlace::PART)[ShowWaitlistPlace::PART];

        $this->assertStringNotContainsString('data-testid="done"', $html, 'The place drawn again says it was left: nothing more is said.');
        $this->assertStringContainsString(ShowWaitlistPlace::LEFT, $part);
        $this->assertStringNotContainsString('waitlistLeave', $part);
        $this->assertCount(1, $this->api->callsTo('DELETE', '/api/v1/sessionWaitlistEntries/'.$this->entryId));
    }

    public function test_leave_the_list_while_waiting_ends_the_place_and_comes_back_to_it(): void
    {
        $this->holdToken();
        $this->api->respond('DELETE', '/api/v1/sessionWaitlistEntries/'.$this->entryId, 200, $this->entry('left', null, null));

        $this->delete('/waitlist/'.$this->entryId, ['etag' => '"r0a0b0c0d0e0f00112233445566778899"'])->assertStatus(303)->assertRedirect('http://localhost/waitlist/'.$this->entryId);
        $this->scriptEntry('left', null, null);

        $this->get('/waitlist/'.$this->entryId)->assertOk()->assertSee(ShowWaitlistPlace::LEFT)->assertDontSee('data-testid="done"', false);
        $this->assertCount(1, $this->api->callsTo('DELETE', '/api/v1/sessionWaitlistEntries/'.$this->entryId));
    }

    /**
     * @return array<string, array{0: string, 1: ?int, 2: ?bool, 3: string, 4: int, 5: string, 6: string}>
     */
    public static function refusedLeaving(): array
    {
        return [
            'No thanks' => ['offered', 1, false, ShowWaitlistPlace::NO_THANKS, 404, 'notFound', 'There is no such place on the waiting list.'],
            'Leave the list' => ['waiting', 2, null, ShowWaitlistPlace::LEAVE, 403, 'permissionMissing', 'You can\'t leave this waiting list.'],
        ];
    }

    #[DataProvider('refusedLeaving')]
    public function test_a_refused_press_that_leaves_draws_the_servers_refusal_on_the_place_as_it_stands(string $state, ?int $position, ?bool $shared, string $button, int $status, string $code, string $words): void
    {
        $this->holdToken();
        $this->api->respond('DELETE', '/api/v1/sessionWaitlistEntries/'.$this->entryId, $status, A::refusal($code, $words));

        $this->delete('/waitlist/'.$this->entryId, ['etag' => '"r0a0b0c0d0e0f00112233445566778899"'])->assertStatus(303)->assertRedirect('http://localhost/waitlist/'.$this->entryId);
        $this->scriptEntry($state, $position, $shared);
        $this->scriptEvent();
        $page = $this->get('/waitlist/'.$this->entryId)->assertOk();

        $page->assertSee(e($words), false)->assertSeeInOrder(['data-testid="waitlistLeave"', $button.'</summary>'], false);
        $page->assertDontSee(WaitlistWords::LEFT);
        $this->assertCount(1, $this->api->callsTo('DELETE', '/api/v1/sessionWaitlistEntries/'.$this->entryId));
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function purchaseStates(): array
    {
        return [
            'open' => ['open', ShowWaitlistPlace::TAKEN],
            'paid' => ['paid', ShowWaitlistPlace::PAID],
            'ended unpaid' => ['endedUnpaid', ShowWaitlistPlace::ENDED_UNPAID],
        ];
    }

    #[DataProvider('purchaseStates')]
    public function test_a_place_taken_says_what_became_of_its_purchase_in_the_servers_state_alone(string $purchaseState, string $words): void
    {
        $this->holdToken();
        $this->api->respond('GET', '/api/v1/sessionWaitlistEntries/'.$this->entryId, 200, ['etag' => '"ra28f91949e9385bbb1965d98675420f1"', ...$this->entry('accepted', null, null), 'purchaseState' => $purchaseState]);

        $page = $this->get('/waitlist/'.$this->entryId)->assertOk();

        $page->assertSee(e($words), false);
        foreach (array_diff([ShowWaitlistPlace::TAKEN, ShowWaitlistPlace::PAID, ShowWaitlistPlace::ENDED_UNPAID], [$words]) as $other) {
            $page->assertDontSee(e($other), false);
        }
        $page->assertDontSee('data-testid="waitlistLeave"', false)->assertDontSee('>'.WaitlistWords::TAKE.'</button>', false);
    }

    public function test_leave_sends_the_tag_of_the_place_as_its_page_read_it_and_a_change_made_since_is_drawn_with_the_place_as_it_stands(): void
    {
        $this->holdToken();
        $changed = 'Someone changed this since you opened it. Open it again and make your change there.';
        $drawn = $this->entry('waiting', 3, null);
        $this->scriptEntry('waiting', 3, null);
        $this->api->respond('GET', '/api/v1/sessionWaitlistEntries/'.$this->entryId, 200, [...$this->entry('waiting', 1, null), 'etag' => '"r3d3d3d3d3d3d3d3d3d3d3d3d3d3d3d3d"']);
        $this->api->respond('DELETE', '/api/v1/sessionWaitlistEntries/'.$this->entryId, 412, A::refusal('changedSinceRead', $changed));

        $before = (string) $this->get('/waitlist/'.$this->entryId)->assertOk()->getContent();
        $this->delete('/waitlist/'.$this->entryId, ['etag' => $drawn['etag']])->assertRedirect('http://localhost/waitlist/'.$this->entryId);
        $after = (string) $this->get('/waitlist/'.$this->entryId)->assertOk()->getContent();

        $hidden = '<input type="hidden" name="etag" value="'.e($drawn['etag']).'">';
        $this->assertStringContainsString($hidden, $before);
        $this->assertSame($drawn['etag'], $this->api->callsTo('DELETE', '/api/v1/sessionWaitlistEntries/'.$this->entryId)[0]['headers']['If-Match'] ?? null);
        $this->assertStringContainsString($changed, $after);
        $this->assertStringContainsString($hidden, $after, 'The box keeps the tag it was sent with until the place is opened again.');
        $this->assertStringContainsString(e('You\'re number 1 on the waiting list.'), $after, 'The page is drawn from the place as it stands.');
    }

    /**
     * Keep the link's token for the place in the browser's session, as the landing keeps it.
     */
    private function holdToken(): void
    {
        $this->withSession([LinkTokens::SESSION => ['waitlistEntry '.$this->entryId => ['token' => self::LINK_TOKEN, 'type' => 'waitlistEntry', 'recordId' => $this->entryId, 'expiresAt' => time() + 900]]]);
    }

    /**
     * Script readSessionWaitlistEntry's answer for the place.
     *
     * @param  string  $state  Where it stands.
     * @param  ?int  $position  Its place in line; null for none.
     * @param  ?bool  $shared  Whether a seat offered goes to everyone waiting; null for no offer.
     */
    private function scriptEntry(string $state, ?int $position, ?bool $shared): void
    {
        $this->api->respond('GET', '/api/v1/sessionWaitlistEntries/'.$this->entryId, 200, $this->entry($state, $position, $shared));
    }

    /**
     * The place, as the link's read answers it: joined without signing in, so it names nobody.
     *
     * @param  string  $state  Where it stands.
     * @param  ?int  $position  Its place in line; null for none.
     * @param  ?bool  $shared  Whether a seat offered goes to everyone waiting; null for no offer.
     * @return array<string, mixed>
     */
    private function entry(string $state, ?int $position, ?bool $shared): array
    {
        return array_filter([
            'id' => $this->entryId,
            'etag' => '"r72ea550f27ad7180f468be481fe36acb"', 'session' => ['id' => $this->sessionId, 'etag' => '"r16ab289c414dba66078714070e3319e7"', 'name' => 'Sample class'], 'quantity' => 2, 'state' => $state, 'position' => $position,
            'offerExpiresAt' => $shared === null ? null : CarbonImmutable::now('UTC')->addMinutes(30)->format(C::MOMENT), 'offerShared' => $shared,
            'createdAt' => A::MOMENT, 'endedAt' => in_array($state, ['left', 'accepted'], true) ? A::MOMENT : null,
        ], static fn (mixed $value): bool => $value !== null);
    }

    /**
     * Script readSession's answer for the place's session, a class a week away.
     *
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     */
    private function scriptEvent(array $fields = []): void
    {
        $this->api->respond('GET', '/api/v1/sessions/'.$this->sessionId, 200, C::session('event', 'Sample class', CarbonImmutable::now('UTC')->startOfDay()->addDays(7)->setTime(14, 0), $fields));
    }

    /**
     * Script the checkout as the press starts it: the purchase read, the payment plugin and the checkout.
     *
     * @return string The checkout's id.
     */
    private function scriptCheckout(): string
    {
        $checkoutId = A::id('checkout');
        $hosts = ['script' => [], 'frame' => [], 'connect' => [], 'image' => [], 'style' => [], 'font' => []];
        $this->api->fallback('GET', '/api/v1/purchases/'.$this->purchaseId, 200, $this->purchase(3500));
        $this->api->respond('GET', '/api/v1/paymentPlugins', 200, ['items' => [['id' => A::id('plugin'), 'etag' => '"r10ba71ae387acecd441e5704fa48b88c"', 'name' => 'Sample payments', 'presents' => 'fields', 'savesMethod' => false]]]);
        $this->api->respond('POST', '/api/v1/purchases/'.$this->purchaseId.'/checkouts', 201, ['checkout' => [
            'id' => $checkoutId,
            'etag' => '"r0dc09b299b6d57f9b1961c3247e54c1e"', 'state' => 'open', 'purpose' => 'purchase', 'purchaseId' => $this->purchaseId, 'pluginId' => A::id('plugin'),
            'amount' => C::money(3500), 'savesMethod' => false, 'description' => 'Sample class', 'expiresAt' => null, 'failureReason' => null, 'paymentId' => null,
            'presentation' => ['type' => 'fields', 'scripts' => [], 'hosts' => $hosts, 'settings' => ['checkout' => 'sample-co-1', 'saveMethod' => false], 'url' => null, 'nonceAttribute' => null],
        ], 'secret' => 'aCheckoutSecretOfAtLeastOneHundredTwentyEightBits00']);

        return $checkoutId;
    }

    /**
     * What acceptWaitlistOffer answers: the purchase opened and its secret.
     *
     * @param  int  $total  Its total, in cents.
     * @param  array<string, mixed>  $fields  Fields of the purchase in place of the defaults.
     * @return array<string, mixed>
     */
    private function started(int $total, array $fields = []): array
    {
        return ['purchase' => $this->purchase($total, $fields), 'secret' => self::PURCHASE_SECRET];
    }

    /**
     * A purchase of two seats as the server answers it, open and held for ten minutes.
     *
     * @param  int  $total  Its total, in cents.
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @return array<string, mixed>
     */
    private function purchase(int $total, array $fields = []): array
    {
        $money = C::money($total);
        $lines = $total === 0 ? [] : [['type' => 'classSeat', 'forId' => $this->sessionId, 'words' => 'A seat', 'listPrice' => $money, 'adjustments' => [], 'beforeTax' => $money, 'taxes' => [], 'total' => $money]];

        return CreditAnswers::purchase([
            'id' => $this->purchaseId,
            'etag' => '"r2e337b9ad4c5ede8da054936f90ca8f4"', 'type' => 'registration', 'state' => 'open', 'expiresAt' => CarbonImmutable::now('UTC')->addMinutes(10)->format(C::MOMENT),
            'subject' => ['type' => 'event', 'id' => $this->sessionId, 'etag' => '"r16ab289c414dba66078714070e3319e7"', 'name' => 'Sample class'], 'quantity' => 2,
            'price' => ['lines' => $lines, 'beforeTax' => $money, 'tax' => C::money(0), 'total' => $money],
            'discountCodeApplied' => false, 'paymentUnderWay' => false, 'savesMethod' => false, 'checkoutUse' => 'singlePayments', 'agreements' => [], 'checkoutId' => null, 'made' => [], 'unfulfilledReason' => null, 'refund' => null,
            'createdAt' => A::MOMENT, 'completedAt' => null, 'canceledAt' => null, ...$fields,
        ]);
    }

    /**
     * The element of the page with this test id, as the page draws it.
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
}
