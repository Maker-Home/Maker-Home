<?php

declare(strict_types=1);

namespace Tests\Feature\SignIn;

use App\ApiClient\ApiTransport;
use App\Services\Admin\AdminFeedback;
use App\Services\Api\BrowserHandle;
use App\Services\SignIn\SessionSignInStore;
use App\Support\SignIn\TokenGrant;
use Dom\HTMLDocument;
use Illuminate\Session\EncryptedStore;
use Illuminate\Support\Facades\Http;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\ScriptedApi;
use Tests\TestCase;

/**
 * The registration panel (<x-feature::sessions.register>, <x-feature::sessions.register.side>, <x-feature::sessions.register.sign-in>), as its sample page
 * draws it with sample words, and its member's side, which is the frontend's own sign-in coming back to
 * the page the panel is on (docs/design.md API-13, D199): two sides with the line between them, the
 * member's side alone for a person signed in, a sign-in that comes back to the page, through the second
 * factor's step too, and a refusal that comes back to the page with the server's words above an empty
 * form, nothing typed kept.
 */
final class RegisterPanelTest extends TestCase
{
    private const string TOKEN_URL = 'https://api.mh.test/oauth/token';

    private const string PASSWORDS = '/api/v1/frontendSignIns/passwords';

    private const string CODES = '/api/v1/frontendSignIns/codes';

    private const string ORGANIZATION = '/api/v1/organization';

    private const string PASSWORD = 'thePanelPasswordNeverKept';

    private const string ADDRESS = 'panel.person@example.org';

    /** The browser handle the server answers a password with, which a sign-in it made is held by. */
    private const string NEW_HANDLE = 'aNewBrowserHandleOfFortyLettersAndDig456';

    /** The page the sample page's panel comes back to. */
    private const string BACK = '/components/register#registerSample';

    private ScriptedApi $api;

    public function test_the_component_page_draws_the_panel_with_both_sides_the_line_and_a_sign_in_that_comes_back_here(): void
    {
        $page = $this->get('/components/register')->assertOk();
        $html = (string) $page->getContent();

        $page->assertSee('data-testid="registerPanel"', false)->assertSee('data-testid="registerFacts"', false);
        $page->assertSeeInOrder(['data-testid="registerSampleJump"', 'I am a member: sign in', 'data-testid="registerSampleNonmember"', 'Not a member? Register here', 'No account is created.', '$40', 'Continue to payment', 'data-testid="registerSampleRule"', 'or', 'id="registerSampleMember"', 'I am a member', 'Free', 'for members', 'Email address', 'Password', 'Sign in', 'Send me a sign-in link', 'Forgot your password?'], false);
        $this->assertStringContainsString('href="#registerSampleMember"', $html);
        $this->assertMatchesRegularExpression('#<form method="post" action="http://localhost/sign-in/password" data-testid="registerSampleSignIn">\s*<input type="hidden" name="_token" value="[^"]+"[^>]*>\s*<input type="hidden" name="returnTo" value="/components/register\#registerSample">#', $html);
        $this->assertStringContainsString('type="password" class="form-control" id="registerSampleSignInPassword" name="password" value=""', $html);
        $this->assertStringContainsString('id="registerSampleSignInAddress" name="address" value=""', $html);
        $this->assertStringContainsString('href="/sign-in/link-request?returnTo=%2Fcomponents%2Fregister%23registerSample"', $html);
        $this->assertStringContainsString('href="/sign-in/reset"', $html);
        $this->assertStringNotContainsString('data-testid="signInError"', $html);
        $this->assertSame([], array_values(array_filter($this->api->calls, static fn (array $call): bool => $call['path'] !== self::ORGANIZATION)), 'The panel reads nothing from the API; the page reads the organization\'s time for its calendar.');
    }

    public function test_the_panel_comes_back_to_the_face_it_is_drawn_in(): void
    {
        foreach (['/components/register/portal', '/components/register/admin'] as $path) {
            $this->get($path)->assertOk()->assertSee('name="returnTo" value="'.$path.'#registerSample"', false);
        }
    }

    public function test_the_member_side_alone_is_drawn_for_a_member_and_never_holds_a_sign_in_form(): void
    {
        $page = $this->get('/components/register')->assertOk();
        $alone = self::part((string) $page->getContent(), 'registerAlone');

        $this->assertStringNotContainsString('registerAloneGuest', $alone);
        $this->assertStringNotContainsString('mh-register__rule', $alone);
        $this->assertStringNotContainsString('I am a member: sign in', $alone);
        $this->assertStringNotContainsString('type="password"', $alone);
        $this->assertStringContainsString('As Sample Person', $alone);
        $this->assertStringContainsString('Card ending 4242', $alone);
        $this->assertStringContainsString('Register and pay $160', $alone);
    }

    public function test_a_person_signed_in_sees_the_member_side_alone_in_the_panel(): void
    {
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant('personToken', 'renewal', time() + 600))->toArray()]);

        $html = (string) $this->get('/components/register')->assertOk()->getContent();
        $panel = self::part($html, 'registerSample');

        $this->assertStringNotContainsString('data-testid="registerSampleNonmember"', $panel);
        $this->assertStringNotContainsString('Not a member? Register here', $panel);
        $this->assertStringNotContainsString('mh-register__rule', $panel);
        $this->assertStringNotContainsString('type="password"', $panel);
        $this->assertStringNotContainsString('/sign-in/password', $panel);
        $this->assertStringContainsString('Register and pay $160', $panel);
    }

    public function test_a_sign_in_from_the_panel_comes_back_to_the_page_it_was_on(): void
    {
        $this->fakeTokenUrl();
        $this->api->respondWithHeaders('POST', self::PASSWORDS, 200, ['state' => 'signedIn'], ['MH-Browser-Session' => self::NEW_HANDLE]);
        $this->api->respond('POST', self::CODES, 200, ['code' => 'theCode', 'secondFactorSetUpDue' => false]);

        $signedIn = $this->post('/sign-in/password', ['address' => self::ADDRESS, 'password' => self::PASSWORD, 'returnTo' => self::BACK]);

        $signedIn->assertStatus(303)->assertRedirect(self::BACK);
        $this->assertSame('personToken', $this->app->make(SessionSignInStore::class)->grant()?->accessToken);
        $this->assertSame(['address' => self::ADDRESS, 'password' => self::PASSWORD], $this->api->callsTo('POST', self::PASSWORDS)[0]['body'], 'Only what the person typed is passed on.');
        $this->assertNull(session('signIn.returnTo'), 'The page to come back to is used once.');
    }

    public function test_a_sign_in_from_the_panel_with_a_second_factor_comes_back_to_the_page_after_its_step(): void
    {
        $this->fakeTokenUrl();
        $this->api->respondWithHeaders('POST', self::PASSWORDS, 200, ['state' => 'secondFactorNeeded'], ['MH-Browser-Session' => self::NEW_HANDLE]);
        $this->api->respond('POST', self::CODES, 200, ['code' => 'theCode', 'secondFactorSetUpDue' => false]);

        $this->post('/sign-in/password', ['address' => self::ADDRESS, 'password' => self::PASSWORD, 'returnTo' => self::BACK])
            ->assertStatus(303)->assertRedirect('/sign-in/second-factor?step=signIn');
        $this->assertSame(self::BACK, session('signIn.returnTo'));

        $this->withCookie(BrowserHandle::COOKIE, self::NEW_HANDLE)->get('/sign-in/finish')->assertStatus(303)->assertRedirect(self::BACK);
    }

    public function test_a_refusal_comes_back_to_the_page_with_the_servers_words_above_an_empty_form_and_nothing_typed_kept(): void
    {
        $this->api->respond('POST', self::PASSWORDS, 422, ['error' => ['code' => 'signInRefused', 'message' => 'That address and password do not go together.', 'devMessage' => 'Refused.', 'fields' => new \stdClass]]);

        $refused = $this->withCookie(BrowserHandle::COOKIE, 'aBrowserHandleOfFortyLettersAndDigits123')
            ->post('/sign-in/password', ['address' => self::ADDRESS, 'password' => self::PASSWORD, 'returnTo' => self::BACK]);

        $refused->assertStatus(303)->assertRedirect(self::BACK);
        $this->assertNull(session(SessionSignInStore::GRANT));
        $this->assertKeptNowhere();

        $page = $this->get('/components/register')->assertOk();
        $panel = self::part((string) $page->getContent(), 'registerSample');
        $this->assertMatchesRegularExpression('#data-testid="signInError" data-code="signInRefused">\s*<h5 class="alert-title h4">That address and password do not go together.</h5>#', $panel);
        $this->assertStringContainsString('id="registerSampleSignInAddress" name="address" value=""', $panel);
        $this->assertStringContainsString('id="registerSampleSignInPassword" name="password" value=""', $panel);
        $this->assertStringNotContainsString(self::ADDRESS, (string) $page->getContent());
        $this->assertStringNotContainsString(self::PASSWORD, (string) $page->getContent());
        $this->assertSame(1, substr_count((string) $page->getContent(), 'data-testid="signInError"'), 'The words are shown beside the panel\'s form alone.');

        $this->get('/components/register')->assertOk()->assertDontSee('data-testid="signInError"', false);
    }

    public function test_a_refusal_of_another_form_is_not_drawn_in_the_panel(): void
    {
        $this->withSession([AdminFeedback::REFUSAL => ['code' => 'invalidArgument', 'message' => 'Another form was refused.', 'fields' => []]]);

        $this->get('/components/register')->assertOk()->assertDontSee('data-testid="signInError"', false);
    }

    public function test_a_page_to_come_back_to_that_is_not_a_path_here_is_not_used(): void
    {
        $this->api->respond('POST', self::PASSWORDS, 422, ['error' => ['code' => 'signInRefused', 'message' => 'That address and password do not go together.', 'devMessage' => 'Refused.', 'fields' => new \stdClass]]);
        $this->fakeTokenUrl();
        $this->api->respondWithHeaders('POST', self::PASSWORDS, 200, ['state' => 'signedIn'], ['MH-Browser-Session' => self::NEW_HANDLE]);
        $this->api->respond('POST', self::CODES, 200, ['code' => 'theCode', 'secondFactorSetUpDue' => false]);

        $this->api->respond('POST', '/api/v1/frontendSignIns/passkeyChallenges', 200, A::passkeySignInChallenge());
        $refused = $this->post('/sign-in/password', ['address' => self::ADDRESS, 'password' => 'wrong', 'returnTo' => '//elsewhere.example/aPage']);
        $refused->assertStatus(422)->assertSee('data-testid="signInForm"', false)->assertSee('data-code="signInRefused"', false);
        $this->assertNull(session('signIn.returnTo'));
        $this->assertNull(session(AdminFeedback::REFUSAL));

        $this->post('/sign-in/password', ['address' => self::ADDRESS, 'password' => self::PASSWORD, 'returnTo' => 'https://elsewhere.example/'])
            ->assertStatus(303)->assertRedirect('/portal');
    }

    public function test_the_sign_in_page_draws_the_same_form_with_no_page_to_come_back_to_of_its_own(): void
    {
        $this->api->respond('POST', '/api/v1/frontendSignIns/passkeyChallenges', 200, A::passkeySignInChallenge());
        $html = (string) $this->get('/sign-in')->assertOk()->getContent();

        $this->assertStringNotContainsString('name="returnTo"', $html);
        $this->assertStringContainsString('href="/sign-in/link-request"', $html);
        $this->assertStringContainsString('id="linkUrl"', (string) $this->get('/sign-in/link-request')->assertOk()->getContent(), 'The panel\'s link to a sign-in link lands on its form.');
    }

    public function test_the_panel_stands_two_sides_with_the_line_or_one_side_for_a_member(): void
    {
        $two = $this->blade('<x-feature::sessions.register id="aPanel" label="Register" :signed-in="false"><x-slot:nonmember><p>The nonmember side</p></x-slot:nonmember><x-slot:member><p>The member side</p></x-slot:member></x-feature::sessions.register>');
        $two->assertSeeInOrder(['role="group" aria-label="Register" data-testid="register"', 'href="#aPanelMember"', 'data-testid="registerNonmember"', 'The nonmember side', 'data-testid="registerRule"', '<span class="mh-register__or">or</span>', 'id="aPanelMember" data-testid="registerMember"', 'The member side'], false);
        $this->assertStringNotContainsString('mh-register--one', (string) $two);

        $one = (string) $this->blade('<x-feature::sessions.register id="aPanel" label="Register" :signed-in="true"><x-slot:nonmember><p>The nonmember side</p></x-slot:nonmember><x-slot:member><p>The member side</p></x-slot:member></x-feature::sessions.register>');
        $this->assertStringContainsString('mh-register--one', $one);
        $this->assertStringNotContainsString('The nonmember side', $one);
        $this->assertStringNotContainsString('mh-register__rule', $one);
        $this->assertStringNotContainsString('#aPanelMember', $one);
        $this->assertStringContainsString('The member side', $one);

        $noGuest = (string) $this->blade('<x-feature::sessions.register id="aPanel" label="Register" :signed-in="false"><x-slot:member><p>The member side</p></x-slot:member></x-feature::sessions.register>');
        $this->assertStringNotContainsString('mh-register__rule', $noGuest);
    }

    public function test_a_side_says_its_title_its_line_and_its_price(): void
    {
        $view = $this->blade('<x-feature::sessions.register.side id="aSide" title="I am a member" line="Sign in to register." price="$35" price-note="member price" level="4"><p>Inside</p></x-feature::sessions.register.side>');

        $view->assertSeeInOrder(['aria-labelledby="aSide"', '<h4 class="mh-register__title" id="aSide">I am a member</h4>', 'Sign in to register.', '$35', 'member price', 'Inside'], false);
        $bare = (string) $this->blade('<x-feature::sessions.register.side id="aSide" title="Register"><p>Inside</p></x-feature::sessions.register.side>');
        $this->assertStringNotContainsString('data-testid="price"', $bare);
        $this->assertStringNotContainsString('mh-register__line', $bare);
    }

    public function test_the_panels_sign_in_never_sends_an_address_that_is_not_a_path_here(): void
    {
        $html = (string) $this->blade('<x-feature::sessions.register.sign-in id="aSignIn" return-to="//elsewhere.example" />');

        $this->assertStringNotContainsString('name="returnTo"', $html);
        $this->assertStringNotContainsString('elsewhere.example', $html);
    }

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->api = new ScriptedApi;
        $this->api->always('GET', self::ORGANIZATION, 200, ['etag' => '"r92b6d4791991d663e3bd42bcb180b319"', 'name' => 'Sample organization', 'timeZone' => 'UTC', 'currency' => 'USD', 'securityContact' => null, 'headline' => '', 'introduction' => '', 'reasonsToJoin' => null, 'aboutTeaching' => null, 'aboutMembership' => null, 'postalAddress' => [], 'ageBands' => [0, 16, 18], 'notSet' => [], 'waitlistMode' => 'everyone', 'calendarFeedUrl' => 'https://server.example.org/api/v1/calendarFeed', 'readsAccessCards' => false, 'challengeRequired' => false, 'referralsOn' => false, 'doorUnlockMaxSeconds' => 28800, 'gravatarEnabled' => true, 'feedbackButton' => true, 'adminMessageSender' => 'The admins', 'sessionTerms' => ['registrationClosesHoursBefore' => 0, 'pricingLevelChangeAllowed' => false, 'cancelHoursBefore' => 24, 'cancellationFeePercent' => 100, 'keepsMaterialsFee' => false, 'reviewsAsked' => true], 'firstTermStartsWithinDays' => 60, 'adminMessageSentAs' => 'organization']);
        $this->app->instance(ApiTransport::class, $this->api);
        Http::preventStrayRequests();
    }

    /**
     * Answer an exchange at the token address with a token.
     */
    private function fakeTokenUrl(): void
    {
        Http::fake([self::TOKEN_URL => Http::response(['token_type' => 'Bearer', 'expires_in' => 600, 'access_token' => 'personToken', 'refresh_token' => 'renewalValue'])]);
    }

    /**
     * Neither the address nor the password typed is in the session's stored entry.
     */
    private function assertKeptNowhere(): void
    {
        $session = $this->app->make('session.store');
        $this->assertInstanceOf(EncryptedStore::class, $session);
        $entry = $session->getEncrypter()->decrypt((string) $session->getHandler()->read($session->getId()));
        $this->assertIsString($entry);
        $this->assertStringNotContainsString(self::PASSWORD, $entry);
        $this->assertStringNotContainsString(self::ADDRESS, $entry);
    }

    /**
     * The panel whose id is given, as the page draws it.
     *
     * @param  string  $html  The page.
     * @param  string  $id  The panel's id.
     */
    private static function part(string $html, string $id): string
    {
        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $panel = $document->getElementById($id);
        self::assertNotNull($panel, 'The panel '.$id.' is drawn.');

        return $document->saveHtml($panel);
    }
}
