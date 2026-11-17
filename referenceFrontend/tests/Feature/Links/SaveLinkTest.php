<?php

declare(strict_types=1);

namespace Tests\Feature\Links;

use App\Services\Checkout\CheckoutSessions;
use App\Services\Links\LinkTokens;
use Illuminate\Contracts\Session\Session;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Checkout\CheckoutTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CheckoutWayBack;

/**
 * The pages a link that saves a card opens (docs/design.md PAY-49, SEC-32, D130, D227), with the client
 * faked: the landing exchanges the secret and goes on to an address with none; the page names nobody and
 * says what saving a card agrees to; paused, asking a check, or with no plugin that saves a card it draws
 * no button; with no token it says to open the link again; the press starts the checkout that saves a card
 * with the link's token; a link that no longer works leads to the page that says so; and the checkout page
 * says, state by state, that nothing is charged, then forgets the link's token once the card is saved.
 */
final class SaveLinkTest extends CheckoutTestCase
{
    private const string LINK_SECRET = 'aSaveLinkSecretOfAtLeastOneHundredTwentyEightBits0123';

    private const string LINK_TOKEN = 'theSaveLinksOwnTokenGivenOnce';

    private string $requestId;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->requestId = A::id('methodRequest');
    }

    public function test_the_landing_exchanges_the_secret_and_goes_on_to_an_address_without_it(): void
    {
        $this->api->answer('POST', '/api/v1/linkExchanges', 201, $this->exchanged());

        $this->get('/saveCard?link='.self::LINK_SECRET)->assertStatus(303)->assertRedirect('/saveCard/'.$this->requestId)->assertHeader('Referrer-Policy', 'no-referrer');

        $this->assertSame(['secret' => self::LINK_SECRET], $this->api->callsTo('POST', '/api/v1/linkExchanges')[0]['body']);
        $session = (string) json_encode($this->app->make(Session::class)->all());
        $this->assertStringContainsString(self::LINK_TOKEN, $session);
        $this->assertStringNotContainsString(self::LINK_SECRET, $session, 'The secret is kept nowhere.');
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/methodRequests/current/checkouts'), 'Opening the link does nothing more.');
    }

    public function test_a_link_refused_or_of_another_type_leads_to_the_page_that_says_it_no_longer_works_which_calls_nothing(): void
    {
        $this->api->answer('POST', '/api/v1/linkExchanges', 401, A::refusal('linkRefused', 'This link does not work any more.'));
        $this->get('/saveCard?link='.self::LINK_SECRET)->assertRedirect('/saveCard/notWorking');
        $this->api->answer('POST', '/api/v1/linkExchanges', 201, $this->exchanged('payOverdue'));
        $this->get('/saveCard?link='.self::LINK_SECRET)->assertRedirect('/saveCard/notWorking');
        $this->get('/saveCard')->assertRedirect('/saveCard/notWorking');
        $calls = count($this->api->callsBesideTheOrganization());

        $this->get('/saveCard/notWorking')->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertSee('This link no longer works. If you have already saved a card, there is nothing more to do.')->assertSee('Sign in');

        $this->assertCount($calls, $this->api->callsBesideTheOrganization(), 'The page calls nothing.');
        $this->assertNull(session(LinkTokens::SESSION));
    }

    public function test_the_page_names_nobody_says_what_saving_agrees_to_and_draws_one_button(): void
    {
        $this->holdToken();
        $this->api->answer('GET', '/api/v1/checkoutState', 200, self::guard());
        $this->api->answer('GET', '/api/v1/paymentPlugins', 200, $this->plugins());

        $page = $this->get('/saveCard/'.$this->requestId);

        $page->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertHeader('Referrer-Policy', 'no-referrer');
        $page->assertSee('asks for a card to charge membership dues to. Nothing is charged now.')
            ->assertSee('charges it for the dues of the member this link was sent to')
            ->assertSee('You type the card on the next page, in the payment company', false)
            ->assertSee('action="/saveCard/'.$this->requestId.'/checkouts"', false)->assertSee('data-testid="saveLinkSave"', false);
        foreach ($this->api->calls as $call) {
            $this->assertStringNotContainsString('/people/', $call['path'], 'Nothing of a person is read.');
        }
    }

    /**
     * @return array<string, array{0: string, 1: bool, 2: string}>
     */
    public static function stopped(): array
    {
        return [
            'paused' => ['paused', true, 'Cards cannot be saved here just now. Please try again later.'],
            'asking a check' => ['challenged', true, 'Cards cannot be saved here just now. Please try again later.'],
            'no plugin that saves a card' => ['open', false, 'No way to save a card is set up here yet. Please ask an admin.'],
        ];
    }

    #[DataProvider('stopped')]
    public function test_while_a_card_cannot_be_saved_the_page_says_so_and_draws_no_button(string $state, bool $saves, string $words): void
    {
        $this->holdToken();
        $this->api->answer('GET', '/api/v1/checkoutState', 200, self::guard($state));
        $this->api->answer('GET', '/api/v1/paymentPlugins', 200, $this->plugins('fields', $saves));

        $this->get('/saveCard/'.$this->requestId)->assertOk()->assertSee($words)->assertDontSee('data-testid="saveLinkSave"', false);
    }

    public function test_with_no_token_held_the_page_says_to_open_the_link_again_and_calls_nothing(): void
    {
        $this->get('/saveCard/'.$this->requestId)->assertOk()->assertSee('This page needs the link from your message. Open that link again.')->assertDontSee('data-testid="saveLinkSave"', false);
        $this->post('/saveCard/'.$this->requestId.'/checkouts')->assertRedirect('/saveCard/'.$this->requestId);

        foreach ($this->api->calls as $call) {
            $this->assertStringNotContainsString('/methodRequests', $call['path']);
            $this->assertStringNotContainsString('/paymentPlugins', $call['path']);
            $this->assertStringNotContainsString('/checkoutState', $call['path']);
        }
    }

    public function test_the_press_starts_the_checkout_that_saves_a_card_with_the_link_s_token(): void
    {
        $this->holdToken();
        $this->api->answer('GET', '/api/v1/paymentPlugins', 200, $this->plugins());
        $this->api->answer('POST', '/api/v1/methodRequests/current/checkouts', 201, $this->started(true, 0));

        $this->post('/saveCard/'.$this->requestId.'/checkouts', ['idempotencyKey' => str_repeat('0b', 16)])->assertStatus(303)->assertRedirect('/checkout/'.$this->checkoutId);

        $call = $this->api->callsTo('POST', '/api/v1/methodRequests/current/checkouts')[0];
        $this->assertSame(['pluginId' => $this->pluginId], CheckoutWayBack::without($call['body']));
        $this->assertSame(str_repeat('0b', 16), $call['headers']['Idempotency-Key']);
        $kept = session(CheckoutSessions::SESSION);
        $this->assertIsArray($kept);
        $this->assertSame([$this->requestId, 'saveMethod', '/'], [$kept[$this->checkoutId]['linkRecordId'] ?? null, $kept[$this->checkoutId]['linkType'] ?? null, $kept[$this->checkoutId]['backTo'] ?? null]);
    }

    public function test_the_checkout_page_the_link_that_saves_a_card_leads_to_allows_the_hosts_its_plugin_names(): void
    {
        $this->holdToken();
        $this->api->answer('GET', '/api/v1/paymentPlugins', 200, $this->plugins());
        $this->api->answer('POST', '/api/v1/methodRequests/current/checkouts', 201, $this->started(true, 0, self::fieldsWithHosts()));

        $this->post('/saveCard/'.$this->requestId.'/checkouts', ['idempotencyKey' => str_repeat('0b', 16)])->assertRedirect('/checkout/'.$this->checkoutId);

        $this->assertTheCheckoutPageAllowsItsPluginsHosts($this->checkout('open', null, self::fieldsWithHosts(), true, 0));
    }

    public function test_a_press_refused_as_a_card_on_file_leads_to_the_page_that_says_the_link_no_longer_works(): void
    {
        $this->holdToken();
        $this->api->answer('GET', '/api/v1/paymentPlugins', 200, $this->plugins());
        $this->api->answer('POST', '/api/v1/methodRequests/current/checkouts', 409, A::refusal('methodAlreadySaved', 'A payment method is saved already.'));

        $this->post('/saveCard/'.$this->requestId.'/checkouts')->assertRedirect('/saveCard/notWorking');

        $this->assertSame([], session(LinkTokens::SESSION));
    }

    public function test_a_press_refused_over_its_limit_goes_back_to_the_page_with_the_server_s_sentence(): void
    {
        $this->holdToken();
        $this->api->answer('GET', '/api/v1/paymentPlugins', 200, $this->plugins());
        $this->api->answer('POST', '/api/v1/methodRequests/current/checkouts', 429, A::refusal('overLimit', 'Too many cards have been tried from here just now.'));

        $this->post('/saveCard/'.$this->requestId.'/checkouts')->assertRedirect('/saveCard/'.$this->requestId);
        $this->api->answer('GET', '/api/v1/checkoutState', 200, self::guard());

        $this->get('/saveCard/'.$this->requestId)->assertSee('Too many cards have been tried from here just now.');
    }

    /**
     * @return array<string, array{0: string, 1: ?string, 2: string}>
     */
    public static function checkoutStates(): array
    {
        return [
            'waiting' => ['pending', null, 'Your card is being saved. This page checks again by itself in a moment.'],
            'declined' => ['failed', 'neverWorks', 'Nothing was charged. Use another card. Nothing was saved.'],
            'ran out' => ['expired', null, 'This expired before it was finished, and nothing was saved. Open the link from your message again.'],
        ];
    }

    #[DataProvider('checkoutStates')]
    public function test_the_checkout_page_says_what_came_of_saving_the_card(string $state, ?string $reason, string $words): void
    {
        $this->holdToken();
        $this->keepCheckout(self::fields(), null, $this->requestId, 'saveMethod');
        $this->api->answer('GET', '/api/v1/checkouts/'.$this->checkoutId, 200, $this->checkout($state, $reason, null, true, 0));

        $this->get('/checkout/'.$this->checkoutId)->assertOk()->assertSee($words);
    }

    public function test_once_the_card_is_saved_the_page_says_nothing_was_charged_and_the_link_s_token_is_forgotten(): void
    {
        $this->withSession([
            LinkTokens::SESSION => ['saveMethod '.$this->requestId => ['token' => self::LINK_TOKEN, 'type' => 'saveMethod', 'recordId' => $this->requestId, 'expiresAt' => time() + 900]],
        ]);
        $this->keepCheckout(self::fields(), null, $this->requestId, 'saveMethod');
        $this->api->answer('GET', '/api/v1/checkouts/'.$this->checkoutId, 200, $this->checkout('succeeded', null, null, true, 0));
        $this->api->answer('DELETE', '/api/v1/linkSessions/current', 204, null);

        $this->get('/checkout/'.$this->checkoutId)->assertOk()->assertSee('Your card is saved. Nothing was charged. Your renewals are charged to it from now on.');

        $this->assertCount(1, $this->api->callsTo('DELETE', '/api/v1/linkSessions/current'));
        $this->assertSame([], session(LinkTokens::SESSION));
    }

    /**
     * What the exchange of the link answers.
     *
     * @param  string  $type  The link's type.
     * @return array<string, mixed>
     */
    private function exchanged(string $type = 'saveMethod'): array
    {
        return ['token' => self::LINK_TOKEN, 'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 900), 'type' => $type, 'recordId' => $this->requestId];
    }

    /**
     * How public checkout stands.
     *
     * @param  string  $state  Open, challenged or paused.
     * @return array<string, mixed>
     */
    private static function guard(string $state = 'open'): array
    {
        return ['state' => $state, 'challenge' => $state === 'challenged' ? ['challengeId' => 'challengeOne', 'parameters' => ['siteKey' => 'sample']] : null,
            'pausedAt' => $state === 'paused' ? A::MOMENT : null, 'pauseCause' => $state === 'paused' ? 'byHand' : null];
    }

    /**
     * Keep the link's token in this browser's session, as the landing keeps it.
     */
    private function holdToken(): void
    {
        $this->withSession([LinkTokens::SESSION => ['saveMethod '.$this->requestId => ['token' => self::LINK_TOKEN, 'type' => 'saveMethod', 'recordId' => $this->requestId, 'expiresAt' => time() + 900]]]);
    }
}
