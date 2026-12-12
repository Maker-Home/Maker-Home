<?php

declare(strict_types=1);

namespace Tests\Feature\ConfirmLink;

use App\Http\Controllers\ConfirmLink\RequestReauthenticationLink;
use App\Services\Admin\Reauthentications;
use App\Services\ConfirmLink\ReauthenticationLinks;
use App\Services\SignIn\SessionSignInStore;
use App\Support\Api\ShownRefusal;
use Illuminate\Http\Request;
use Illuminate\Session\EncryptedStore;
use Tests\Feature\Portal\PortalTestCase;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * The three pages of a reauthentication given by an emailed link (App\Http\Controllers\ConfirmLink,
 * docs/design.md SEC-59, R91): the dialog's press that asks for the link, the landing that passes the
 * link's secret on and sends the browser on at once, and the page with the press, which sends the kept
 * form's state with the way `emailedLink` to the kept form's own address. The dialog's press sends the
 * reauthentication's id alone; what it is for is derived from the form the dialog keeps for that reauthentication.
 */
final class ReauthenticationLinkPagesTest extends PortalTestCase
{
    /** A link's secret, as it arrives in the landing's query. */
    private const string SECRET = 'aSecretOfTheLinkAsItArrivedInItsQueryField0';

    /** The kept form's own address. */
    private const string FORM_PATH = '/portal/security/personalTokens';

    private string $reauthenticationId;

    public function test_asking_for_a_link_sends_it_and_says_to_open_it_in_this_browser(): void
    {
        $this->signInAsMember();
        $state = $this->formWaits();
        $this->api->respond('POST', $this->linksPath(), 202);

        $response = $this->post('/confirm/linkRequest', $this->dialogPress());

        self::assertPortalPage($response);
        $response->assertSee('data-testid="confirmLinkSent"', false)->assertSee('Open it in this browser');
        $this->assertCount(1, $this->api->callsTo('POST', $this->linksPath()));
        $this->assertNull($this->api->callsTo('POST', $this->linksPath())[0]['body']);
        $response->assertSee('name="'.RequestReauthenticationLink::REAUTHENTICATION_FIELD.'" value="'.$this->reauthenticationId.'"', false);
        $response->assertSee('action="'.route('confirmLink.request').'"', false)->assertSee('Send another link');
        $response->assertDontSee('name="'.Reauthentications::STATE_FIELD.'"', false)->assertDontSee($state);
    }

    public function test_a_link_asked_for_an_admin_form_is_drawn_in_the_admin_screens(): void
    {
        $this->signInHolding([]);
        $this->formWaits('POST', '/admin/people/'.A::id('other').'/suspension');
        $this->api->respond('POST', $this->linksPath(), 202);

        $response = $this->post('/confirm/linkRequest', $this->dialogPress());

        self::assertAdminPage($response);
        $response->assertSee('Back to the admin home');
    }

    public function test_a_reauthentication_that_is_not_the_persons_is_the_apis_not_found_and_nothing_is_kept(): void
    {
        $this->signInAsMember();
        $this->formWaits();
        $this->api->respond('POST', $this->linksPath(), 404, A::refusal('notFound', 'There is no such reauthentication waiting.'));

        $response = $this->post('/confirm/linkRequest', $this->dialogPress());

        self::assertPortalPage($response, 404);
        $response->assertSee('There is no such reauthentication waiting.')->assertDontSee('A developer\'s message the page never shows.');
    }

    public function test_a_wait_before_another_link_is_the_apis_words(): void
    {
        $this->signInAsMember();
        $this->formWaits();
        $this->api->respond('POST', $this->linksPath(), 429, A::refusal('overLimit', 'Wait a few minutes before asking for another link.'));

        $response = $this->post('/confirm/linkRequest', $this->dialogPress());

        self::assertPortalPage($response, 429);
        $response->assertSee('Wait a few minutes before asking for another link.');
    }

    public function test_a_press_for_a_reauthentication_nothing_of_the_persons_waits_for_asks_nothing(): void
    {
        $this->signInAsMember();
        $this->formWaits();

        foreach ([A::id('anotherReauthentication'), '', 'not/an/id'] as $reauthenticationId) {
            $this->post('/confirm/linkRequest', [RequestReauthenticationLink::REAUTHENTICATION_FIELD => $reauthenticationId])->assertNotFound()->assertSee('data-testid="confirmLinkNothing"', false);
        }

        $this->assertSame([], array_values(array_filter($this->api->calls, static fn (array $call): bool => str_contains($call['path'], '/links'))));
    }

    public function test_asking_for_a_link_needs_a_signed_in_browser(): void
    {
        $this->post('/confirm/linkRequest', $this->dialogPress())->assertRedirectContains('/signIn');

        $this->assertSame([], $this->api->callsBesideTheOrganization());
    }

    public function test_an_opened_link_sends_the_browser_on_with_no_secret_and_the_press_goes_to_the_kept_form(): void
    {
        $this->signInAsMember();
        $state = $this->askedForALink();
        $this->api->respond('POST', '/api/v1/frontendReauthentications/openedLinks', 200, $this->openedResponse());

        $landing = $this->get('/confirm/link?secret='.self::SECRET);

        $landing->assertStatus(303)->assertRedirect(route('confirmLink.opened'));
        $this->assertSame('/confirm/linkOpened', $landing->headers->get('Location'), 'A path: no Host reaches it.');
        $this->assertStringNotContainsString(self::SECRET, (string) $landing->headers->get('Location'));
        $this->assertStringNotContainsString(self::SECRET, (string) $landing->getContent());
        $this->assertStringNotContainsString('data-testid', (string) $landing->getContent(), 'No page is drawn at the landing.');
        $this->assertSame(['secret' => self::SECRET], $this->api->callsTo('POST', '/api/v1/frontendReauthentications/openedLinks')[0]['body']);
        $this->assertStringNotContainsString(self::SECRET, $this->storedEntry());

        $page = $this->get('/confirm/linkOpened');

        self::assertPortalPage($page);
        $page->assertSee('<p class="fw-bold" data-testid="reauthentication-action">Create a personal access token named Door script.</p>', false)->assertSee('Door script');
        $html = (string) $page->getContent();
        $this->assertMatchesRegularExpression('#<form method="post" action="'.preg_quote(self::FORM_PATH, '#').'" data-mh-page>#', $html);
        $page->assertSee('name="'.Reauthentications::STATE_FIELD.'" value="'.$state.'"', false)->assertSee('name="way" value="emailedLink"', false);
        $page->assertSee('>Confirm</button>', false)->assertDontSee('name="_method"', false);
        $this->assertStringNotContainsString(self::SECRET, $html);
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/frontendReauthentications/linkPresses'), 'The press gives the reauthentication, never the page.');
    }

    public function test_the_press_for_a_form_of_another_method_names_its_method(): void
    {
        $this->signInAsMember();
        $this->askedForALink('PATCH', '/portal/profile');
        $this->api->respond('POST', '/api/v1/frontendReauthentications/openedLinks', 200, $this->openedResponse());

        $this->get('/confirm/link?secret='.self::SECRET);
        $page = $this->get('/confirm/linkOpened');

        $page->assertOk()->assertSee('action="/portal/profile"', false)->assertSee('name="_method" value="PATCH"', false);
    }

    public function test_the_press_for_a_page_that_only_read_goes_to_the_dialogs_address_for_a_page(): void
    {
        $this->signInHolding([]);
        $this->askedForALink('GET', '/admin/keys');
        $this->api->respond('POST', '/api/v1/frontendReauthentications/openedLinks', 200, $this->openedResponse());

        $this->get('/confirm/link?secret='.self::SECRET);
        $page = $this->get('/confirm/linkOpened');

        self::assertAdminPage($page);
        $page->assertSee('<form method="post" action="/confirm" data-mh-page>', false)->assertDontSee('name="_method"', false);
    }

    public function test_a_link_opened_where_nobody_is_signed_in_says_to_open_it_where_they_are_and_asks_nothing(): void
    {
        $this->get('/confirm/link?secret='.self::SECRET)->assertStatus(303)->assertRedirect(route('confirmLink.opened'));
        $page = $this->get('/confirm/linkOpened');

        $page->assertStatus(409)->assertSee('data-testid="confirmLinkElsewhere"', false)->assertDontSee('>Confirm</button>', false);
        $this->assertSame([], $this->api->callsBesideTheOrganization());
        $this->assertStringNotContainsString(self::SECRET, $this->storedEntry());
    }

    public function test_a_link_opened_in_a_browser_signed_in_to_another_session_says_so_and_keeps_the_sign_in(): void
    {
        $this->signInAsMember();
        $this->api->respond('POST', '/api/v1/frontendReauthentications/openedLinks', 401, A::refusal('signInNeeded', 'Open the link in the browser that asked for it.'));

        $this->get('/confirm/link?secret='.self::SECRET);
        $page = $this->get('/confirm/linkOpened');

        $page->assertStatus(409)->assertSee('data-testid="confirmLinkElsewhere"', false)->assertSee('Open the link in the browser where you are signed in');
        $this->assertNotNull(session(SessionSignInStore::GRANT));
    }

    public function test_a_used_link_says_it_does_not_work(): void
    {
        $this->signInAsMember();
        $this->api->respond('POST', '/api/v1/frontendReauthentications/openedLinks', 422, A::refusal('linkNotWorking', 'This link does not work.'));

        $this->get('/confirm/link?secret='.self::SECRET);

        $this->get('/confirm/linkOpened')->assertStatus(422)->assertSee('data-testid="confirmLinkNotWorking"', false)->assertDontSee('>Confirm</button>', false);
    }

    public function test_a_landing_with_no_secret_or_one_too_long_asks_nothing_and_does_not_work(): void
    {
        $this->signInAsMember();

        foreach (['/confirm/link', '/confirm/link?secret=', '/confirm/link?secret='.str_repeat('a', 201), '/confirm/link?secret[]=a'] as $url) {
            $this->get($url)->assertStatus(303);
            $this->get('/confirm/linkOpened')->assertStatus(422)->assertSee('data-testid="confirmLinkNotWorking"', false);
        }

        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/frontendReauthentications/openedLinks'));
    }

    public function test_another_refusal_to_open_is_the_apis_words(): void
    {
        $this->signInAsMember();
        $this->api->respond('POST', '/api/v1/frontendReauthentications/openedLinks', 429, A::refusal('overLimit', 'Too many tries just now. Wait and try again.'));

        $this->get('/confirm/link?secret='.self::SECRET);

        $this->get('/confirm/linkOpened')->assertStatus(429)->assertSee('Too many tries just now. Wait and try again.')->assertDontSee('A developer\'s message the page never shows.');
    }

    public function test_an_opened_link_with_no_form_waiting_in_this_browser_offers_nothing(): void
    {
        $this->signInAsMember();
        $this->api->respond('POST', '/api/v1/frontendReauthentications/openedLinks', 200, $this->openedResponse());

        $this->get('/confirm/link?secret='.self::SECRET);

        $this->get('/confirm/linkOpened')->assertNotFound()->assertSee('data-testid="confirmLinkNothing"', false)->assertDontSee('>Confirm</button>', false);
    }

    public function test_a_form_kept_for_another_reauthentication_is_not_offered_for_this_one(): void
    {
        $this->signInAsMember();
        $state = $this->askedForALink();
        $this->api->respond('POST', '/api/v1/frontendReauthentications/openedLinks', 200, ['reauthenticationId' => A::id('anotherReauthentication'), 'action' => 'Something else.', 'records' => []]);

        $this->get('/confirm/link?secret='.self::SECRET);

        $this->get('/confirm/linkOpened')->assertNotFound()->assertDontSee($state);
    }

    public function test_the_page_after_a_link_was_opened_by_someone_else_in_this_browser_offers_nothing(): void
    {
        $this->signInAsMember();
        $state = $this->askedForALink();
        $this->api->respond('POST', '/api/v1/frontendReauthentications/openedLinks', 200, $this->openedResponse());
        $this->get('/confirm/link?secret='.self::SECRET);
        $landing = session(ReauthenticationLinks::LANDING_KEY);
        $this->assertIsArray($landing);
        $this->withSession([ReauthenticationLinks::LANDING_KEY => ['personId' => A::id('someoneElse')] + $landing]);

        $this->get('/confirm/linkOpened')->assertStatus(409)->assertSee('data-testid="confirmLinkElsewhere"', false)->assertDontSee($state);
    }

    public function test_nothing_landed_is_nothing_to_confirm(): void
    {
        $this->get('/confirm/linkOpened')->assertNotFound()->assertSee('data-testid="confirmLinkNothing"', false);
    }

    /**
     * The dialog's press of "Email me a link": the reauthentication's id alone.
     *
     * @return array<string, string>
     */
    private function dialogPress(): array
    {
        return [RequestReauthenticationLink::REAUTHENTICATION_FIELD => $this->reauthenticationId];
    }

    /**
     * A form, or a page, kept by the dialog for the reauthentication, as a refusal that asks a reauthentication keeps it.
     *
     * @param  string  $method  The form's method, or GET for a page.
     * @param  string  $path  Its address on the frontend.
     * @return string The state it waits under.
     */
    private function formWaits(string $method = 'POST', string $path = self::FORM_PATH): string
    {
        $this->api->respond('POST', '/api/v1/frontendReauthentications', 200, ['id' => $this->reauthenticationId, 'etag' => '"r9075cd390d65cda2999ac4a37366cba4"', 'action' => 'Create a personal access token named Door script.', 'records' => [], 'ways' => ['emailedLink'], 'passwordInUse' => false, 'passkeyOptions' => null, 'elsewhere' => false, 'expiresAt' => A::MOMENT]);
        $request = Request::create($path, $method, $method === 'GET' ? [] : ['name' => 'Door script']);
        $request->setLaravelSession($this->app->make('session.store'));
        app(Reauthentications::class)->roundTrip(new ShownRefusal('reauthenticationNeeded', 'Prove it.'), 'makePersonalToken', ['personId' => $this->personId], $request);
        $found = app(Reauthentications::class)->waitingForReauthentication($this->reauthenticationId);
        $this->assertNotNull($found, 'The dialog keeps it for the reauthentication.');

        return $found[0];
    }

    /**
     * Ask for a link from the dialog, as the person signed in, for a form kept for the reauthentication.
     *
     * @param  string  $method  The form's method, or GET for a page.
     * @param  string  $path  Its address on the frontend.
     * @return string The state the form waits under.
     */
    private function askedForALink(string $method = 'POST', string $path = self::FORM_PATH): string
    {
        $state = $this->formWaits($method, $path);
        $this->api->respond('POST', $this->linksPath(), 202);
        $this->post('/confirm/linkRequest', $this->dialogPress())->assertOk();

        return $state;
    }

    /**
     * The API's answer to opening the link.
     *
     * @return array<string, mixed>
     */
    private function openedResponse(): array
    {
        return ['reauthenticationId' => $this->reauthenticationId, 'action' => 'Create a personal access token named Door script.', 'records' => ['Door script']];
    }

    /**
     * The address the link for the reauthentication is asked at.
     */
    private function linksPath(): string
    {
        return '/api/v1/frontendReauthentications/'.$this->reauthenticationId.'/links';
    }

    /**
     * The browser's session's entry as it was written to the session store, decrypted.
     */
    private function storedEntry(): string
    {
        $session = $this->app->make('session.store');
        $this->assertInstanceOf(EncryptedStore::class, $session);
        $entry = $session->getEncrypter()->decrypt((string) $session->getHandler()->read($session->getId()));
        $this->assertIsString($entry);

        return $entry;
    }

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->reauthenticationId = A::id('theReauthentication');
    }
}
