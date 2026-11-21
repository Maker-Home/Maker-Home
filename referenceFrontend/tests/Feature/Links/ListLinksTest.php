<?php

declare(strict_types=1);

namespace Tests\Feature\Links;

use App\Http\Controllers\Public\Lists\ShowAddressSubscriptions;
use App\Http\Middleware\AnswerModal;
use App\Services\Links\LinkTokens;
use Illuminate\Contracts\Session\Session;
use Tests\Feature\Admin\AdminScreenTestCase;
use Tests\Feature\Portal\MailingListsTest;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * The pages a mailing list's emails lead to (docs/design.md MSG-5, SEC-32, SEC-14), with the client faked
 * and nobody signed in: each landing exchanges the secret and sends the browser on to an address with
 * none, keeping the token on the frontend's server; a link that does not work, or has run out, says so;
 * the sign-up's page confirms it with one press and the link's token; the address's page shows its lists
 * and saves the boxes ticked, or leaves every list with one press, each redrawing the card in place with
 * what was done as the notice and a refusal inside the card; and a page opened with no token, or one that
 * ran out, says to open the link again.
 */
final class ListLinksTest extends AdminScreenTestCase
{
    /** The version tag a form sends back, as the record's read answers it. */
    private const string TAG = '"r0000000000000000000000000000a5a5"';

    private const string LINK_SECRET = 'aListLinkSecretOfAtLeastOneHundredTwentyEightBits0123';

    private const string LINK_TOKEN = 'theListLinksOwnTokenGivenOnce';

    private string $requestId;

    private string $addressId;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->requestId = A::id('signUp');
        $this->addressId = A::id('address');
    }

    /**
     * What the exchange of a link answers.
     *
     * @param  string  $type  The link's type.
     * @param  string  $recordId  The record it is for.
     * @return array<string, mixed>
     */
    private static function exchanged(string $type, string $recordId): array
    {
        return ['token' => self::LINK_TOKEN, 'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 900), 'type' => $type, 'recordId' => $recordId];
    }

    /**
     * Keep a link's token in this browser's session, as the landing keeps it.
     *
     * @param  string  $recordId  The record.
     * @param  string  $type  The link's type.
     * @param  int  $expiresIn  How many seconds from now it ends; below zero for one that ran out.
     */
    private function holdToken(string $recordId, string $type, int $expiresIn = 900): void
    {
        $this->withSession([LinkTokens::SESSION => [$type.' '.$recordId => ['token' => self::LINK_TOKEN, 'type' => $type, 'recordId' => $recordId, 'expiresAt' => time() + $expiresIn]]]);
    }

    /**
     * What an address gets.
     *
     * @return array<string, mixed>
     */
    private static function addressLists(): array
    {
        return ['etag' => '"r22344530271854d9e79be55caa618ee1"', 'address' => 'someone@example.org', 'unsubscribedFromEveryList' => false, 'lists' => [
            MailingListsTest::option('news', 'Sample news', true),
            MailingListsTest::option('classes', 'Sample classes', false),
        ]];
    }

    public function test_the_confirming_landing_exchanges_the_secret_and_goes_on_to_an_address_without_it(): void
    {
        $this->api->answer('POST', '/api/v1/linkExchanges', 201, self::exchanged('confirmSubscription', $this->requestId));

        $landed = $this->get('/lists/confirm?secret='.self::LINK_SECRET);

        $landed->assertStatus(303)->assertRedirect('/lists/confirmations/'.$this->requestId)->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertSame(['secret' => self::LINK_SECRET], $this->api->callsTo('POST', '/api/v1/linkExchanges')[0]['body']);
        $session = (string) json_encode($this->app->make(Session::class)->all());
        $this->assertStringContainsString(self::LINK_TOKEN, $session, 'The token is kept, on the frontend\'s server.');
        $this->assertStringNotContainsString(self::LINK_SECRET, $session, 'The secret is kept nowhere.');
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/listSubscriptionConfirmations'), 'Opening the link changes nothing.');
    }

    public function test_the_managing_landing_goes_on_to_the_addresss_page(): void
    {
        $this->api->answer('POST', '/api/v1/linkExchanges', 201, self::exchanged('manageSubscriptions', $this->addressId));

        $this->get('/lists/manage?secret='.self::LINK_SECRET)->assertRedirect('/lists/addresses/'.$this->addressId);
    }

    public function test_a_link_that_has_run_out_says_so_in_the_servers_words(): void
    {
        $this->api->answer('POST', '/api/v1/linkExchanges', 401, A::refusal('linkRefused', 'This link does not work any more.'));

        $this->get('/lists/confirm?secret='.self::LINK_SECRET)->assertRedirect('/lists/notWorking');

        $this->get('/lists/notWorking')->assertOk()->assertSeeText('This link does not work any more.')->assertSee('Sign in');
        $this->assertNull(session(LinkTokens::SESSION));
    }

    public function test_a_link_of_the_other_type_and_a_landing_with_no_secret_lead_to_the_same_page(): void
    {
        $this->api->answer('POST', '/api/v1/linkExchanges', 201, self::exchanged('manageSubscriptions', $this->addressId));

        $this->get('/lists/confirm?secret='.self::LINK_SECRET)->assertRedirect('/lists/notWorking');
        $this->get('/lists/manage')->assertRedirect('/lists/notWorking');
        $this->assertNull(session(LinkTokens::SESSION));
    }

    public function test_the_sign_ups_page_confirms_it_with_one_press_and_the_links_token(): void
    {
        $this->holdToken($this->requestId, 'confirmSubscription');

        $this->get('/lists/confirmations/'.$this->requestId)->assertOk()->assertSee('Confirm my sign-up')->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/listSubscriptionConfirmations'), 'The page asks nothing before the press.');

        $this->api->answer('POST', '/api/v1/listSubscriptionConfirmations', 200, ['mailingListId' => A::id('news'), 'name' => 'Sample news', 'subscribedAt' => A::MOMENT]);
        $this->post('/lists/confirmations/'.$this->requestId)->assertRedirect('/lists/confirmations/'.$this->requestId);

        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/listSubscriptionConfirmations'));
        $this->get('/lists/confirmations/'.$this->requestId)->assertSeeText('You are subscribed to Sample news. Thank you.')->assertDontSee('Confirm my sign-up');
        $this->assertSame([], (array) session(LinkTokens::SESSION), 'The link\'s work is done, so its token is dropped.');
    }

    public function test_a_press_the_server_refuses_shows_its_words(): void
    {
        $this->holdToken($this->requestId, 'confirmSubscription');
        $this->api->answer('POST', '/api/v1/listSubscriptionConfirmations', 401, A::refusal('noCredential', 'This link has run out. Sign up again for a new one.'));

        $this->post('/lists/confirmations/'.$this->requestId)->assertRedirect('/lists/confirmations/'.$this->requestId);

        $this->get('/lists/confirmations/'.$this->requestId)->assertSeeText('This link has run out. Sign up again for a new one.')
            ->assertSee('data-testid="listConfirmOpenAgain"', false);
    }

    public function test_a_page_opened_with_no_token_or_one_that_ran_out_says_to_open_the_link_again(): void
    {
        $this->get('/lists/confirmations/'.$this->requestId)->assertOk()->assertSee('data-testid="listConfirmOpenAgain"', false)->assertDontSee('Confirm my sign-up');

        $this->holdToken($this->addressId, 'manageSubscriptions', -1);
        $this->get('/lists/addresses/'.$this->addressId)->assertOk()->assertSee('data-testid="addressListsOpenAgain"', false);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/addressSubscriptions'), 'A token that ran out is not sent.');
    }

    public function test_the_addresss_page_shows_its_lists_from_one_call_and_nothing_of_any_person(): void
    {
        $this->holdToken($this->addressId, 'manageSubscriptions');
        $this->api->answer('GET', '/api/v1/addressSubscriptions', 200, self::addressLists());

        $page = $this->get('/lists/addresses/'.$this->addressId);

        $page->assertOk()->assertSeeText('For someone@example.org.')->assertSeeText('Sample news')->assertSee('Leave every list');
        $this->assertMatchesRegularExpression('#value="'.A::id('news').'"\s+checked#', (string) $page->getContent());
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/addressSubscriptions'));
    }

    public function test_saving_the_choices_sends_the_boxes_ticked(): void
    {
        $this->holdToken($this->addressId, 'manageSubscriptions');
        $this->api->answer('PUT', '/api/v1/addressSubscriptions', 200, self::addressLists());

        $this->put('/lists/addresses/'.$this->addressId, ['etag' => self::TAG, 'lists' => [A::id('classes'), 'not an id']])->assertRedirect('/lists/addresses/'.$this->addressId);

        $this->assertSame(['subscribed' => [A::id('classes')]], $this->api->callsTo('PUT', '/api/v1/addressSubscriptions')[0]['body']);
    }

    public function test_leaving_every_list_is_one_press(): void
    {
        $this->holdToken($this->addressId, 'manageSubscriptions');
        $this->api->answer('PUT', '/api/v1/addressSubscriptions', 200, ['etag' => '"r22344530271854d9e79be55caa618ee1"', 'address' => 'someone@example.org', 'unsubscribedFromEveryList' => true, 'lists' => []]);

        $this->put('/lists/addresses/'.$this->addressId, ['etag' => self::TAG, 'leaveAll' => '1'])->assertRedirect('/lists/addresses/'.$this->addressId);

        $this->assertSame(['subscribed' => [], 'unsubscribedFromEveryList' => true], $this->api->callsTo('PUT', '/api/v1/addressSubscriptions')[0]['body']);
        $this->api->answer('GET', '/api/v1/addressSubscriptions', 200, ['etag' => '"r22344530271854d9e79be55caa618ee1"', 'address' => 'someone@example.org', 'unsubscribedFromEveryList' => true, 'lists' => []]);
        $this->get('/lists/addresses/'.$this->addressId)->assertSeeText('someone@example.org left every list.');
    }

    public function test_saving_the_choices_in_place_redraws_the_card_and_says_so(): void
    {
        $this->holdToken($this->addressId, 'manageSubscriptions');
        $page = url('/lists/addresses/'.$this->addressId);
        $this->api->answer('PUT', '/api/v1/addressSubscriptions', 200, self::addressLists());

        $this->call('PUT', '/lists/addresses/'.$this->addressId, ['etag' => self::TAG, 'lists' => [A::id('news'), A::id('classes')]], [], [], InPlace::pressed(ShowAddressSubscriptions::PART, $page))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, '/lists/addresses/'.$this->addressId);
        $this->api->answer('GET', '/api/v1/addressSubscriptions', 200, ['etag' => '"r22344530271854d9e79be55caa618ee1"', 'address' => 'someone@example.org', 'unsubscribedFromEveryList' => false, 'lists' => [
            MailingListsTest::option('news', 'Sample news', true),
            MailingListsTest::option('classes', 'Sample classes', true),
        ]]);
        $html = (string) $this->get('/lists/addresses/'.$this->addressId, InPlace::read(ShowAddressSubscriptions::PART))->assertOk()->getContent();

        $card = InPlace::part($html, ShowAddressSubscriptions::PART);
        $this->assertMatchesRegularExpression('#value="'.A::id('classes').'"\s+checked#', $card);
        $this->assertStringContainsString('data-mh-target="'.ShowAddressSubscriptions::PART.'" data-testid="addressListsForm"', $card, 'The form is drawn again in the card, naming it.');
        $this->assertStringContainsString('data-mh-notice data-testid="done">Your choices were saved.</div>', $html);
        $this->assertStringNotContainsString('data-mh-notice', $card, 'What was done is the notice, outside the card.');
    }

    public function test_a_refusal_of_leaving_every_list_in_place_is_drawn_inside_the_card(): void
    {
        $this->holdToken($this->addressId, 'manageSubscriptions');
        $this->api->answer('PUT', '/api/v1/addressSubscriptions', 503, A::refusal('unavailable', 'Your lists could not be changed. Try again in a minute.'));

        $this->call('PUT', '/lists/addresses/'.$this->addressId, ['etag' => self::TAG, 'leaveAll' => '1'], [], [], InPlace::pressed(ShowAddressSubscriptions::PART, url('/lists/addresses/'.$this->addressId)))
            ->assertRedirect('/lists/addresses/'.$this->addressId);
        $this->api->answer('GET', '/api/v1/addressSubscriptions', 200, self::addressLists());
        $html = (string) $this->get('/lists/addresses/'.$this->addressId, InPlace::read(ShowAddressSubscriptions::PART))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#data-testid="addressListsRefused">.*Your lists could not be changed\. Try again in a minute\..*data-testid="addressListsForm"#s', InPlace::part($html, ShowAddressSubscriptions::PART));
    }

    public function test_saving_goes_with_the_tag_the_page_was_drawn_with_and_a_change_since_is_drawn_in_place_keeping_that_tag(): void
    {
        $drawn = '"r22344530271854d9e79be55caa618ee1"';
        $page = url('/lists/addresses/'.$this->addressId);
        $this->holdToken($this->addressId, 'manageSubscriptions');
        $this->api->answer('GET', '/api/v1/addressSubscriptions', 200, self::addressLists());
        $this->api->answer('PUT', '/api/v1/addressSubscriptions', 412, A::refusal('changedSinceRead', 'Someone changed this since you opened it. Open it again and make your change there.'));
        $this->api->answer('GET', '/api/v1/addressSubscriptions', 200, ['etag' => '"r0000000000000000000000000000beef"'] + self::addressLists());

        $first = InPlace::part((string) $this->get($page)->assertOk()->getContent(), ShowAddressSubscriptions::PART);
        $this->call('PUT', '/lists/addresses/'.$this->addressId, ['etag' => $drawn, 'lists' => [A::id('news')]], [], [], InPlace::pressed(ShowAddressSubscriptions::PART, $page))->assertRedirect('/lists/addresses/'.$this->addressId);
        $card = InPlace::part((string) $this->get($page, InPlace::read(ShowAddressSubscriptions::PART))->assertOk()->getContent(), ShowAddressSubscriptions::PART);

        $this->assertSame(2, substr_count($first, '<input type="hidden" name="etag" value="'.e($drawn).'">'), 'Both presses carry the tag the page was drawn with.');
        $this->assertSame($drawn, $this->api->callsTo('PUT', '/api/v1/addressSubscriptions')[0]['headers']['If-Match'] ?? null);
        $this->assertStringContainsString('Someone changed this since you opened it. Open it again and make your change there.', $card);
        $this->assertSame(2, substr_count($card, '<input type="hidden" name="etag" value="'.e($drawn).'">'), 'After the refusal both keep the tag that was sent.');
    }

    public function test_a_press_with_no_token_sends_nothing(): void
    {
        $this->put('/lists/addresses/'.$this->addressId, ['etag' => self::TAG, 'leaveAll' => '1'])->assertRedirect('/lists/addresses/'.$this->addressId);
        $this->post('/lists/confirmations/'.$this->requestId)->assertRedirect('/lists/confirmations/'.$this->requestId);

        $this->assertSame([], $this->api->callsTo('PUT', '/api/v1/addressSubscriptions'));
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/listSubscriptionConfirmations'));
    }
}
