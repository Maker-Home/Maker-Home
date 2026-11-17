<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Services\Checkout\CheckoutSessions;
use App\Services\Checkout\CheckoutWait;
use App\Support\Admin\MembershipWords;
use Tests\Feature\Checkout\CheckoutTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CheckoutWayBack;
use Tests\Support\ServiceAnswers as S;

/**
 * The member's Services page (docs/design.md POR-6, SVC-2, SVC-4, SVC-8, W-20), with the client faked: what
 * they hold and what they can take, from its two reads; taking a service with the price shown before the
 * press, paid by the saved card and waiting for the charge; a member with no saved card sent to the
 * checkout page and brought back; a service with no free unit; one priced at nothing; ending one of theirs;
 * and each refusal in the API's words.
 */
final class ServicesTest extends CheckoutTestCase
{
    /**
     * The member's path at the API.
     */
    private function person(): string
    {
        return '/api/v1/people/'.$this->personId;
    }

    /**
     * The page that takes the storage tote by the month.
     */
    private static function takePage(): string
    {
        return '/portal/services/'.A::id('tote').'/terms/'.A::id('toteM');
    }

    /**
     * The member's saved card.
     *
     * @return array<string, mixed>
     */
    private function method(): array
    {
        return ['id' => A::id('method'), 'personId' => $this->personId, 'pluginId' => $this->pluginId, 'type' => 'card', 'brand' => 'Visa', 'lastFour' => '4242',
            'expiryMonth' => 8, 'expiryYear' => 2099, 'savedAt' => A::MOMENT, 'runsOutBeforeNextRenewal' => false];
    }

    /**
     * Script what the page that takes the tote reads.
     *
     * @param  array<string, mixed>  $preview  What taking it would charge.
     * @param  bool  $withMethod  Whether a card is saved.
     */
    private function scriptTake(array $preview, bool $withMethod = true): void
    {
        $this->api->answer('GET', '/api/v1/services/'.A::id('tote'), 200, S::service('tote', 'Storage tote'));
        $this->api->answer('POST', $this->person().'/serviceHoldingPreviews', 200, $preview);
        $this->api->answer('GET', $this->person().'/paymentMethods', 200, A::list($withMethod ? [$this->method()] : []));
    }

    public function test_the_page_shows_what_the_member_holds_and_what_they_can_take_from_its_two_reads(): void
    {
        $this->signInAsMember();
        $this->api->answer('GET', $this->person().'/serviceHoldings', 200, A::list([
            S::holding('holding', 'signedIn', 'Sample Member'),
            S::holding('gone', 'signedIn', 'Sample Member', ['serviceName' => 'Old locker', 'state' => 'ended', 'unitReleasedAt' => A::MOMENT]),
        ]));
        $this->api->answer('GET', '/api/v1/services', 200, A::list([
            S::service('tote', 'Storage tote'),
            S::service('pallet', 'Pallet space', ['freeUnits' => 0]),
            S::service('given', 'Given by admins', ['takenBy' => 'adminsAssign']),
        ]));

        $page = $this->get('/portal/services');

        self::assertPortalPage($page);
        $this->assertStringContainsString('<span class="nav-link-title">Services</span>', self::barOf($page), 'The member\'s menu offers the page.');
        $page->assertSeeInOrder(['Yours', 'Storage tote', '14, Rack B', 'Every month', 'Active', MembershipWords::day(S::day('+16 days')),
            'Next charged on '.MembershipWords::day(S::day('+17 days')), 'End it']);
        $page->assertDontSee('Old locker')->assertDontSee('Given by admins');
        $page->assertSeeInOrder(['You can take', 'Storage tote', '3 of 10 free', 'Take it for $5.00 a month', 'Take it for $50.00 a year', 'Pallet space', 'Every unit of this service is taken.']);
        $this->assertSame(2, substr_count((string) $page->getContent(), 'data-testid="takeService"'), 'A service with no free unit offers no take.');
        $page->assertSee('href="'.url(self::takePage()).'"', false);
        $this->assertCount(1, $this->api->callsTo('GET', $this->person().'/serviceHoldings'));
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/services'));
        $this->assertSame([], $this->api->callsTo('GET', $this->person().'/paymentMethods'), 'The page asks nothing it does not draw.');
    }

    public function test_with_nothing_held_and_a_list_refused_the_page_says_so_and_draws_the_rest(): void
    {
        $this->signInAsMember();
        $this->api->answer('GET', $this->person().'/serviceHoldings', 200, A::list([]));
        $this->api->answer('GET', '/api/v1/services', 503, A::refusal('unavailable', 'The member system is not answering. Try again in a minute.'));

        $this->get('/portal/services')->assertOk()->assertSee('You have no service now.')->assertSee('The member system is not answering. Try again in a minute.')
            ->assertDontSee('A developer\'s message the page never shows.');
    }

    public function test_taking_shows_the_price_before_the_press_and_the_saved_card_it_is_charged_to(): void
    {
        $this->signInAsMember();
        $this->scriptTake(S::preview(250));

        $page = $this->get(self::takePage());

        self::assertPortalPage($page);
        $page->assertSeeInOrder(['Storage tote', '$5.00 a month', 'For', MembershipWords::day(S::day('+0 days')).' to '.MembershipWords::day(S::day('+16 days')),
            'Price', '$2.50', 'Tax', '$0.00', 'Charged now', '$2.50', 'After that it is charged $5.00 a month', 'Take it and pay $2.50', 'Charged to your Visa ending in 4242.']);
        $this->assertSame(['serviceTermId' => A::id('toteM')], $this->api->callsTo('POST', $this->person().'/serviceHoldingPreviews')[0]['body']);
        foreach (['GET /api/v1/services/'.A::id('tote'), 'POST '.$this->person().'/serviceHoldingPreviews', 'GET '.$this->person().'/paymentMethods'] as $call) {
            [$method, $path] = explode(' ', $call);
            $this->assertCount(1, $this->api->callsTo($method, $path), $call.' is made once.');
        }
    }

    public function test_taking_with_the_saved_card_sends_the_key_once_and_shows_what_came_of_the_charge(): void
    {
        $this->signInAsMember();
        $key = str_repeat('cd', 16);
        $this->api->answer('POST', $this->person().'/serviceHoldings', 202, ['holding' => S::holding('holding', 'signedIn', 'Sample Member'), 'charge' => S::charge('ordered', 'signedIn')]);
        $chargeId = A::id('charge');

        $this->post(self::takePage().'/holdings', ['idempotencyKey' => $key])->assertStatus(303)->assertRedirect('/portal/services/charges/'.$chargeId);
        $sent = $this->api->callsTo('POST', $this->person().'/serviceHoldings')[0];
        $this->assertSame(['serviceTermId' => A::id('toteM')], $sent['body']);
        $this->assertSame($key, $sent['headers']['Idempotency-Key']);

        $this->api->answer('GET', '/api/v1/charges/'.$chargeId, 200, S::charge('pending', 'signedIn'));
        $this->api->answer('GET', '/api/v1/charges/'.$chargeId, 200, S::charge('succeeded', 'signedIn'));
        $page = $this->get('/portal/services/charges/'.$chargeId);

        self::assertPortalPage($page);
        $page->assertSee('Paid. Thank you. It is yours now')->assertSee('href="'.url('/portal/services').'"', false);
        $this->assertCount(2, $this->api->callsTo('GET', '/api/v1/charges/'.$chargeId));
    }

    public function test_a_charge_that_failed_says_why_and_that_the_service_was_not_taken(): void
    {
        $this->signInAsMember();
        $chargeId = A::id('charge');
        $this->api->answer('GET', '/api/v1/charges/'.$chargeId, 200, S::charge('failed', 'signedIn', 'payerMustAct'));

        $this->get('/portal/services/charges/'.$chargeId)->assertSee('Your bank declined the card')->assertSee('You do not have it yet.')->assertDontSee('payerMustAct');
    }

    public function test_a_charge_still_not_settled_says_so_and_checks_again_by_itself(): void
    {
        $this->signInAsMember();
        $chargeId = A::id('charge');
        $this->api->answer('GET', '/api/v1/charges/'.$chargeId, 200, S::charge('sending', 'signedIn'));

        $this->get('/portal/services/charges/'.$chargeId)->assertOk()->assertSee('data-mh-check-again', false)->assertSee('/assets/checkAgain.js', false)
            ->assertSee('href="'.url('/portal/services/charges/'.$chargeId).'"', false)
            ->assertSee('Your payment is being processed. This page updates by itself in a moment. Do not take it again.')->assertDontSee('payment company');
        $this->assertCount(CheckoutWait::READS, $this->api->callsTo('GET', '/api/v1/charges/'.$chargeId));
    }

    public function test_a_member_with_no_saved_card_is_sent_to_the_checkout_page_and_brought_back_to_take_it(): void
    {
        $this->signInAsMember();
        $this->scriptTake(S::preview(250), false);

        $page = $this->get(self::takePage());

        $page->assertSee('You have no saved card. Save one first, and you come back here to take it.')->assertSee('Save a card')->assertDontSee('data-testid="takeForm"', false);
        $page->assertSee('action="'.url(self::takePage().'/methodSaves').'"', false);
        $this->api->answer('GET', '/api/v1/paymentPlugins', 200, $this->plugins());
        $this->api->answer('POST', $this->person().'/paymentMethodSaves', 201, $this->started(true, 0));

        $this->post(self::takePage().'/methodSaves', ['idempotencyKey' => str_repeat('ab', 16)])->assertRedirect('/checkout/'.$this->checkoutId);

        $this->assertSame(['pluginId' => $this->pluginId], CheckoutWayBack::without($this->api->callsTo('POST', $this->person().'/paymentMethodSaves')[0]['body']));
        $kept = session(CheckoutSessions::SESSION);
        $this->assertIsArray($kept);
        $this->assertSame(self::takePage(), $kept[$this->checkoutId]['backTo'] ?? null, 'The checkout page comes back to the page that takes it.');
        $this->assertSame('Back to the service', $kept[$this->checkoutId]['backLabel'] ?? null);
    }

    public function test_with_no_plugin_on_offer_saving_a_card_says_so_and_starts_nothing(): void
    {
        $this->signInAsMember();
        $this->api->answer('GET', '/api/v1/paymentPlugins', 200, ['items' => []]);

        $this->from(self::takePage())->post(self::takePage().'/methodSaves')->assertRedirect(self::takePage());
        $this->scriptTake(S::preview(250), false);

        $this->get(self::takePage())->assertSee('No way to pay is set up here yet');
        $this->assertSame([], $this->api->callsTo('POST', $this->person().'/paymentMethodSaves'));
    }

    public function test_a_service_with_no_free_unit_says_so_and_offers_no_press(): void
    {
        $this->signInAsMember();
        $this->scriptTake(S::preview(250, 0));

        $this->get(self::takePage())->assertSee('Every unit of this service is taken.')->assertDontSee('data-testid="takeForm"', false)->assertDontSee('Save a card');
    }

    public function test_a_take_the_api_refuses_shows_its_words_and_offers_no_press(): void
    {
        $this->signInAsMember();
        $this->api->answer('GET', '/api/v1/services/'.A::id('tote'), 200, S::service('tote', 'Storage tote'));
        $this->api->answer('POST', $this->person().'/serviceHoldingPreviews', 422, A::refusal('notInGoodStanding', 'An extra service is taken by a member in good standing.'));
        $this->api->answer('GET', $this->person().'/paymentMethods', 200, A::list([$this->method()]));

        $this->get(self::takePage())->assertSee('An extra service is taken by a member in good standing.')->assertDontSee('data-testid="takeForm"', false);
    }

    public function test_the_last_unit_taken_by_someone_else_first_goes_back_in_the_apis_words(): void
    {
        $this->signInAsMember();
        $this->api->answer('POST', $this->person().'/serviceHoldings', 409, A::refusal('noUnitFree', 'Every unit of this service is taken.'));

        $this->post(self::takePage().'/holdings', ['idempotencyKey' => str_repeat('ab', 16)])->assertRedirect(self::takePage());
        $this->scriptTake(S::preview(250, 0));

        $this->get(self::takePage())->assertSee('data-testid="refusal" data-code="noUnitFree"', false)->assertSee('Every unit of this service is taken.');
    }

    public function test_a_take_priced_at_nothing_needs_no_card_and_goes_back_to_the_page_with_the_unit(): void
    {
        $this->signInAsMember();
        $this->scriptTake(S::preview(0), false);

        $page = $this->get(self::takePage());

        $page->assertSee('Take it</button>', false)->assertDontSee('Save a card');
        $this->api->answer('POST', $this->person().'/serviceHoldings', 202, ['holding' => S::holding('holding', 'signedIn', 'Sample Member'), 'charge' => null]);
        $this->post(self::takePage().'/holdings', ['idempotencyKey' => str_repeat('ab', 16)])->assertRedirect('/portal/services');
        $this->assertSame('You now have Storage tote. Yours is 14, Rack B.', session('admin.done'));
    }

    public function test_a_term_the_service_is_not_offered_on_is_not_found(): void
    {
        $this->signInAsMember();
        $this->api->answer('GET', '/api/v1/services/'.A::id('tote'), 200, S::service('tote', 'Storage tote', ['terms' => [S::term('toteM', 'monthly', 500, false)]]));

        $this->get(self::takePage())->assertNotFound();
        $this->assertSame([], $this->api->callsTo('POST', $this->person().'/serviceHoldingPreviews'));
    }

    public function test_ending_a_service_says_until_when_it_is_theirs(): void
    {
        $this->signInAsMember();
        $holdingId = A::id('holding');
        $this->api->answer('PUT', '/api/v1/serviceHoldings/'.$holdingId.'/ending', 200, S::holding('holding', 'signedIn', 'Sample Member', ['endingAskedAt' => A::MOMENT, 'nextDueOn' => null]));

        $this->put('/portal/services/holdings/'.$holdingId.'/ending')->assertRedirect('/portal/services');

        $this->assertSame('Storage tote is ended. It is yours until '.MembershipWords::day(S::day('+16 days')).', and you will not be charged for it again.', session('admin.done'));
        $this->assertCount(1, $this->api->callsTo('PUT', '/api/v1/serviceHoldings/'.$holdingId.'/ending'));
    }

    public function test_a_holding_asked_to_end_says_when_it_ends_and_offers_no_end(): void
    {
        $this->signInAsMember();
        $this->api->answer('GET', $this->person().'/serviceHoldings', 200, A::list([S::holding('holding', 'signedIn', 'Sample Member', ['endingAskedAt' => A::MOMENT, 'nextDueOn' => null])]));
        $this->api->answer('GET', '/api/v1/services', 200, A::list([]));

        $this->get('/portal/services')->assertSee('Ends after '.MembershipWords::day(S::day('+16 days')))->assertDontSee('data-testid="endMyService"', false)
            ->assertSee('There is nothing to take just now.');
    }

    public function test_a_holding_of_someone_elses_is_answered_as_one_that_does_not_exist(): void
    {
        $this->signInAsMember();
        $holdingId = A::id('holding');
        $this->api->answer('PUT', '/api/v1/serviceHoldings/'.$holdingId.'/ending', 404, A::refusal('notFound', 'There is no such holding.'));

        $this->from('/portal/services')->put('/portal/services/holdings/'.$holdingId.'/ending')->assertRedirect('/portal/services');
        $this->api->answer('GET', $this->person().'/serviceHoldings', 200, A::list([]));
        $this->api->answer('GET', '/api/v1/services', 200, A::list([]));

        $this->get('/portal/services')->assertSee('There is no such holding.');
    }

    public function test_the_pages_ask_a_sign_in(): void
    {
        $this->get('/portal/services')->assertRedirect();
        $this->get(self::takePage())->assertRedirect();
        $this->assertSame([], $this->api->callsTo('GET', $this->person().'/serviceHoldings'));
    }
}
