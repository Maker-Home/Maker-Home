<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Services\Theme\ThemeChoice;
use App\Support\FrontendWiring;
use Illuminate\Cookie\CookieJar;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * The site's theme a person chooses, Light, Dark or Auto (`docs/reference/architecture.md`, API-27), with the
 * client faked: the control is drawn in Preferences with the present choice pressed, the account menu
 * holds none and offers Preferences, and a page for nobody signed in is light with no control, whatever the cookie says;
 * Frontend components shows a signed-in person's theme and account menu; each
 * choice sets the page's theme and the cookie and sends one merge of the frontend's app data naming the
 * theme alone; the first page after a sign-in takes the person's kept choice over the cookie, and no page
 * after it reads the app data again; nobody's choice is
 * dark; and a value that is not one of the three, in the cookie or the app data, is no choice.
 */
final class ThemeTest extends PortalTestCase
{
    /** A public page that asks the API nothing: the visitor's home as the approved sketch draws it. */
    private const string PUBLIC_PAGE = '/components/sketches/visitorHome';

    public function test_a_page_for_nobody_signed_in_is_light_with_no_theme_control_whatever_the_cookie_says(): void
    {
        foreach ([null, 'dark', 'auto', 'blue'] as $cookie) {
            $page = ($cookie === null ? $this : $this->withCookie(ThemeChoice::COOKIE, $cookie))->get(self::PUBLIC_PAGE)->assertOk();

            self::assertShownIn($page, 'light', 'light');
            $page->assertDontSee('data-testid="themeMenu"', false);
            $page->assertDontSee('data-testid="themeChoice"', false);
        }
        $this->assertSame([], $this->api->callsBesideTheOrganization(), 'A visitor\'s page asks the API nothing for the theme.');
    }

    public function test_frontend_components_show_a_signed_in_persons_theme_and_account_menu(): void
    {
        $this->signInAsMember();
        $this->withSession([ThemeChoice::CHECKED => true]);

        $page = $this->withCookie(ThemeChoice::COOKIE, 'dark')->get('/components')->assertOk();

        self::assertShownIn($page, 'dark', 'dark');
        $page->assertSee('data-testid="accountMenu"', false);
    }

    public function test_a_choice_sent_by_nobody_signed_in_is_sent_to_sign_in_and_keeps_nothing(): void
    {
        $refused = $this->from('http://localhost'.self::PUBLIC_PAGE)->post('/theme', ['theme' => 'light']);

        $refused->assertRedirect('/sign-in?returnTo=%2Fcomponents%2Fsketches%2FvisitorHome')->assertCookieMissing(ThemeChoice::COOKIE);
    }

    public function test_a_word_that_is_not_a_theme_is_refused_and_keeps_nothing(): void
    {
        $this->readAppData();
        $this->signInAsMember();

        $refused = $this->from('http://localhost/portal/lists')->post('/theme', ['theme' => 'blue']);

        $refused->assertStatus(422)->assertCookieMissing(ThemeChoice::COOKIE);
    }

    public function test_a_form_sent_from_elsewhere_or_from_no_page_goes_back_to_the_home_page(): void
    {
        $this->readAppData();
        $this->signInAsMember();
        $this->api->respond('PATCH', $this->appData(), 200, $this->appDataResponse(['theme' => 'light']));
        $this->api->respond('PATCH', $this->appData(), 200, $this->appDataResponse(['theme' => 'light']));
        $this->api->respond('PATCH', $this->appData(), 200, $this->appDataResponse(['theme' => 'light']));

        $this->from('https://elsewhere.example/portal/lists')->post('/theme', ['theme' => 'light'])->assertRedirect('/');
        $this->from('http://localhost//elsewhere.example/')->post('/theme', ['theme' => 'light'])->assertRedirect('/');
        $this->post('/theme', ['theme' => 'light'])->assertRedirect('/');
    }

    public function test_the_control_is_in_preferences_with_the_cookies_choice_pressed(): void
    {
        $this->signInAsMember();
        $this->withSession([ThemeChoice::CHECKED => true]);

        $page = $this->withCookie(ThemeChoice::COOKIE, 'light')->get('/preferences');

        self::assertPortalPage($page);
        self::assertShownIn($page, 'light', 'light');
        self::assertPressed($page, 'light');
        $this->assertMatchesRegularExpression('#data-testid="preferencesAppearance".*data-testid="themeChoice"#s', (string) $page->getContent());
    }

    public function test_the_account_menu_of_an_admins_page_holds_no_theme_control_and_offers_preferences(): void
    {
        $this->signInHolding(['system.integrationKey.view']);
        $this->api->respond('GET', '/api/v1/integrationKeys', 200, A::list([]));
        $this->withSession([ThemeChoice::CHECKED => true]);

        $page = $this->withCookie(ThemeChoice::COOKIE, 'auto')->get('/admin/keys');

        self::assertAdminPage($page);
        self::assertShownIn($page, 'dark', 'auto');
        $page->assertDontSee('data-testid="themeChoice"', false);
        $this->assertMatchesRegularExpression('#data-testid="accountMenu".*href="http://localhost/preferences" data-mh-modal data-mh-target="devBar" data-testid="preferencesEntry"#s', (string) $page->getContent());
    }

    public function test_each_choice_of_a_person_signed_in_sends_one_merge_naming_the_theme_alone_and_sets_the_cookie(): void
    {
        $this->readAppData();
        $this->signInAsMember();
        $this->api->respond('PATCH', $this->appData(), 200, $this->appDataResponse(['theme' => 'light']));
        $this->api->respond('PATCH', $this->appData(), 200, $this->appDataResponse(['theme' => 'dark']));
        $this->api->respond('PATCH', $this->appData(), 200, $this->appDataResponse(['theme' => 'auto']));

        foreach (['light', 'dark', 'auto'] as $theme) {
            $this->from('http://localhost/portal/lists')->post('/theme', ['theme' => $theme])->assertRedirect('/portal/lists')->assertCookie(ThemeChoice::COOKIE, $theme);
        }

        $this->assertSame(
            ['{"data":{"theme":"light"}}', '{"data":{"theme":"dark"}}', '{"data":{"theme":"auto"}}'],
            array_map(static fn (array $call): string => json_encode($call['body'], JSON_THROW_ON_ERROR), $this->api->callsTo('PATCH', $this->appData())),
        );
    }

    public function test_a_choice_the_member_system_does_not_keep_is_still_kept_in_the_cookie(): void
    {
        $this->readAppData();
        $this->signInAsMember();
        $this->api->respond('PATCH', $this->appData(), 503, A::refusal('unavailable', 'Later.'));

        $this->from('http://localhost/portal/lists')->post('/theme', ['theme' => 'light'])->assertRedirect('/portal/lists')->assertCookie(ThemeChoice::COOKIE, 'light');
    }

    public function test_the_first_page_after_a_sign_in_takes_the_persons_kept_choice_over_the_cookie_and_no_later_page_reads_it_again(): void
    {
        $this->readAppData();
        $this->signInAsMember();
        $this->givenNoLists();
        $this->api->respond('GET', $this->appData(), 200, $this->appDataResponse(['tours' => (object) ['listBar' => 1], 'theme' => 'light']));

        $first = $this->withCookie(ThemeChoice::COOKIE, 'dark')->get('/portal/lists');

        self::assertShownIn($first, 'light', 'light');
        $first->assertCookie(ThemeChoice::COOKIE, 'light');

        $this->drawAfresh();
        $this->app->make(CookieJar::class)->flushQueuedCookies();
        $this->signInAsMember();
        $this->givenNoLists();
        $next = $this->withCookie(ThemeChoice::COOKIE, 'light')->get('/portal/lists');

        self::assertShownIn($next, 'light', 'light');
        $next->assertCookieMissing(ThemeChoice::COOKIE);
        $this->assertSame([], $this->api->callsTo('GET', $this->appData()), 'The app data comes with the read of who is calling, and is never read alone.');
        $this->assertSame('appData', $this->api->callsTo('GET', '/api/v1/tokens/current')[0]['query']['include'] ?? null);
    }

    public function test_a_person_with_no_kept_choice_keeps_the_cookies_and_a_kept_word_that_is_not_a_theme_is_no_choice(): void
    {
        $this->readAppData();
        $this->signInAsMember();
        $this->givenNoLists();
        $this->api->respond('GET', $this->appData(), 200, $this->appDataResponse(['theme' => 'blue']));

        $page = $this->get('/portal/lists');

        self::assertShownIn($page, 'dark', 'dark');
        $page->assertCookieMissing(ThemeChoice::COOKIE);
    }

    /**
     * Give the member's lists page its one read: no list.
     */
    private function givenNoLists(): void
    {
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/listSubscriptions', 200, ['etag' => '"r37507e93f681f608cf3b401173701ab4"', 'addressKnown' => true, 'unsubscribedFromEveryList' => false, 'lists' => []]);
    }

    /**
     * The path of the frontend's app data for the signed-in person.
     */
    private function appData(): string
    {
        return '/api/v1/people/'.$this->personId.'/appData/'.$this->app->make(FrontendWiring::class)->clientId();
    }

    /**
     * The frontend's app data for the signed-in person, as the API answers it.
     *
     * @param  array<string, mixed>  $data  What it holds.
     * @return array<string, mixed>
     */
    private function appDataResponse(array $data): array
    {
        $clientId = $this->app->make(FrontendWiring::class)->clientId();

        return ['etag' => '"r5d1c0a4e3b2f19087a6c5d4e3f2a1b0c"', 'personId' => $this->personId, 'client' => ['etag' => '"r0b1a2c3d4e5f60718293a4b5c6d7e8f9"', 'id' => $clientId, 'name' => 'Reference frontend'], 'data' => (object) $data];
    }

    /**
     * Assert the kit's theme the page is drawn in and the choice written beside it.
     *
     * @param  TestResponse<Response>  $page  The page.
     * @param  string  $drawn  The kit's theme on the root element.
     * @param  string  $choice  The choice beside it.
     */
    private static function assertShownIn(TestResponse $page, string $drawn, string $choice): void
    {
        self::assertStringContainsString('<html lang="en" data-bs-theme="'.$drawn.'" data-mh-theme="'.$choice.'">', (string) $page->getContent());
    }

    /**
     * Assert that the one button pressed on each theme control of the page is that theme's.
     *
     * @param  TestResponse<Response>  $page  The page.
     * @param  string  $theme  The theme.
     */
    private static function assertPressed(TestResponse $page, string $theme): void
    {
        $html = (string) $page->getContent();
        preg_match_all('#value="(light|dark|auto)" aria-pressed="(true|false)"#', $html, $buttons, PREG_SET_ORDER);
        self::assertNotSame([], $buttons, 'The page draws the theme\'s control.');
        foreach ($buttons as [, $value, $pressed]) {
            self::assertSame($value === $theme ? 'true' : 'false', $pressed, "{$value} is pressed only where it is the choice.");
        }
    }
}
