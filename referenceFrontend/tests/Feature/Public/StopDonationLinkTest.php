<?php

declare(strict_types=1);

namespace Tests\Feature\Public;

use App\Services\Links\LinkTokens;
use App\Support\Admin\MembershipWords;
use Illuminate\Contracts\Session\Session;
use Tests\Feature\Checkout\CheckoutTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\ItemAnswers as S;

/**
 * The pages of the link in a monthly donation's receipt (docs/design.md PAY-18, SEC-32), with the client
 * faked: the landing exchanges the secret and goes on to an address with none; the donation's page shows
 * its item, amount and next charge day, read with the link's token and nothing more of the donor; Stop
 * donation stops it with that token and the page then says so; and a link that no longer works says so.
 */
final class StopDonationLinkTest extends CheckoutTestCase
{
    /** The version tag a form here is drawn with and sends back. */
    private const string TAG = '"r5d0e9f1a2b3c4d5e6f708192a3b4c5d6"';

    private const string LINK_SECRET = 'aStopDonationSecretOfAtLeastOneHundredTwentyEightBits01';

    private const string LINK_TOKEN = 'theStopLinksOwnTokenGivenOnce';

    private string $recurringId;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->recurringId = A::id('monthlyGift');
    }

    /**
     * What the exchange of the link answers.
     *
     * @param  string  $type  The link's type.
     * @return array<string, mixed>
     */
    private function exchanged(string $type = 'stopDonation'): array
    {
        return ['token' => self::LINK_TOKEN, 'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 900), 'type' => $type, 'recordId' => $this->recurringId];
    }

    /**
     * The monthly donation, as readRecurringItem and endRecurringItem answer it.
     *
     * @param  string  $state  Where it stands.
     * @return array<string, mixed>
     */
    private function donation(string $state = 'active'): array
    {
        return S::holding('monthlyGift', 'giver', 'Name Never Shown', ['item' => ['id' => A::id('fund'), 'etag' => '"rb81e1a4063a02f00cff041d83b2de0a4"', 'name' => 'Space fund', 'donation' => true], 'unit' => null,
            'amount' => S::money(1500), 'state' => $state, 'nextDueOn' => S::day('+9 days')]);
    }

    /**
     * Keep the link's token in this browser's session, as the landing keeps it.
     */
    private function holdToken(): void
    {
        $this->withSession([LinkTokens::SESSION => ['stopDonation '.$this->recurringId => ['token' => self::LINK_TOKEN, 'type' => 'stopDonation', 'recordId' => $this->recurringId, 'expiresAt' => time() + 900]]]);
    }

    public function test_the_landing_exchanges_the_secret_and_goes_on_to_an_address_without_it(): void
    {
        $this->api->answer('POST', '/api/v1/linkExchanges', 201, $this->exchanged());

        $this->get('/donate/stop?secret='.self::LINK_SECRET)->assertStatus(303)->assertRedirect('/donate/stop/'.$this->recurringId)->assertHeader('Referrer-Policy', 'no-referrer');

        $this->assertSame(['secret' => self::LINK_SECRET], $this->api->callsTo('POST', '/api/v1/linkExchanges')[0]['body']);
        $session = (string) json_encode($this->app->make(Session::class)->all());
        $this->assertStringContainsString(self::LINK_TOKEN, $session, 'The token is kept.');
        $this->assertStringNotContainsString(self::LINK_SECRET, $session, 'The secret is kept nowhere.');
        $this->assertSame([], $this->api->callsTo('PUT', '/api/v1/recurringItems/'.$this->recurringId.'/ending'), 'Opening the link does nothing more.');
    }

    public function test_the_donations_page_shows_its_item_amount_and_next_charge_and_nothing_of_the_donor(): void
    {
        $this->holdToken();
        $this->api->answer('GET', '/api/v1/recurringItems/'.$this->recurringId, 200, $this->donation());

        $page = $this->get('/donate/stop/'.$this->recurringId);

        $page->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertHeader('Referrer-Policy', 'no-referrer');
        $page->assertSee('Space fund')->assertSee('$15.00')->assertSee(MembershipWords::day(S::day('+9 days')))->assertDontSee('Name Never Shown');
        $page->assertSee('Stop donation')->assertSee('data-mh-confirm-action', false)->assertSee('action="/donate/stop/'.$this->recurringId.'/ending"', false);
    }

    public function test_stop_donation_stops_it_with_the_links_token_and_the_page_then_says_so(): void
    {
        $this->holdToken();
        $this->api->answer('PUT', '/api/v1/recurringItems/'.$this->recurringId.'/ending', 200, $this->donation('ended'));

        $this->put('/donate/stop/'.$this->recurringId.'/ending', ['etag' => self::TAG])->assertRedirect('/donate/stop/'.$this->recurringId);
        $this->get('/donate/stop/'.$this->recurringId)->assertOk()->assertSee('Your monthly donation is stopped.')->assertDontSee('Name Never Shown');

        $this->assertCount(1, $this->api->callsTo('PUT', '/api/v1/recurringItems/'.$this->recurringId.'/ending'));
        $this->assertSame(self::TAG, $this->api->callsTo('PUT', '/api/v1/recurringItems/'.$this->recurringId.'/ending')[0]['headers']['If-Match'] ?? null, 'The stop goes with the tag the page was drawn from, through the link\'s own client.');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/recurringItems/'.$this->recurringId), 'The page once stopped calls nothing.');
        $this->assertNull(app(LinkTokens::class)->tokenFor($this->recurringId, 'stopDonation', time()), 'The link works no more, so its token is dropped.');
    }

    public function test_a_refused_stop_goes_back_to_the_page_in_the_servers_words(): void
    {
        $this->holdToken();
        $this->api->answer('PUT', '/api/v1/recurringItems/'.$this->recurringId.'/ending', 503, A::refusal('unavailable', 'The member system is busy. Try again.'));
        $this->api->answer('GET', '/api/v1/recurringItems/'.$this->recurringId, 200, $this->donation());

        $this->put('/donate/stop/'.$this->recurringId.'/ending', ['etag' => self::TAG])->assertRedirect('/donate/stop/'.$this->recurringId);
        $this->get('/donate/stop/'.$this->recurringId)->assertOk()->assertSee('The member system is busy. Try again.')->assertSee('Stop donation');
    }

    public function test_a_stop_from_a_page_drawn_before_the_donation_changed_is_refused_in_the_servers_words_and_can_be_pressed_again(): void
    {
        $this->holdToken();
        $this->api->answer('PUT', '/api/v1/recurringItems/'.$this->recurringId.'/ending', 412, A::refusal('changedSinceRead', 'This was changed since you opened it. Check it and try again.'));
        $this->api->answer('GET', '/api/v1/recurringItems/'.$this->recurringId, 200, $this->donation());

        $this->put('/donate/stop/'.$this->recurringId.'/ending', ['etag' => self::TAG])->assertRedirect('/donate/stop/'.$this->recurringId);
        $this->get('/donate/stop/'.$this->recurringId)->assertOk()->assertSee('This was changed since you opened it. Check it and try again.')->assertSee('Stop donation');

        $this->assertNotNull(app(LinkTokens::class)->tokenFor($this->recurringId, 'stopDonation', time()), 'The link still works, so the donor can press Stop again.');
    }

    public function test_a_link_that_does_not_work_says_so_in_words_true_to_a_donation(): void
    {
        $this->api->answer('POST', '/api/v1/linkExchanges', 401, A::refusal('linkRefused', 'This link does not work any more.'));

        $this->get('/donate/stop?secret='.self::LINK_SECRET)->assertRedirect('/donate/stop/notWorking');

        $this->get('/donate/stop/notWorking')->assertOk()->assertSee('This link does not work any more.')->assertSee('the donation may be stopped already')->assertSee('Sign in');
        $this->assertNull(session(LinkTokens::SESSION));
    }

    public function test_a_link_of_another_type_and_a_landing_with_no_secret_lead_to_the_same_page(): void
    {
        $this->api->answer('POST', '/api/v1/linkExchanges', 201, $this->exchanged('payOverdue'));

        $this->get('/donate/stop?secret='.self::LINK_SECRET)->assertRedirect('/donate/stop/notWorking');
        $this->get('/donate/stop')->assertRedirect('/donate/stop/notWorking');

        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/linkExchanges'));
        $this->assertNull(session(LinkTokens::SESSION));
    }

    public function test_a_read_the_api_refuses_leads_to_the_page_that_says_the_link_does_not_work(): void
    {
        $this->holdToken();
        $this->api->answer('GET', '/api/v1/recurringItems/'.$this->recurringId, 404, A::refusal('notFound', 'This link does not work any more.'));

        $this->get('/donate/stop/'.$this->recurringId)->assertRedirect('/donate/stop/notWorking');
        $this->get('/donate/stop/notWorking')->assertSee('This link does not work any more.');
    }

    public function test_with_no_token_held_the_page_says_to_open_the_link_again_and_calls_nothing(): void
    {
        $this->get('/donate/stop/'.$this->recurringId)->assertOk()->assertSee('Open that link again');
        $this->put('/donate/stop/'.$this->recurringId.'/ending', ['etag' => self::TAG])->assertRedirect('/donate/stop/'.$this->recurringId);

        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/recurringItems/'.$this->recurringId));
        $this->assertSame([], $this->api->callsTo('PUT', '/api/v1/recurringItems/'.$this->recurringId.'/ending'));
    }
}
