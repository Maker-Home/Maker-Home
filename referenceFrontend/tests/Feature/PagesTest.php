<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\ApiClient\ApiTransport;
use App\ApiClient\Refusal;
use App\Http\Middleware\ContentSecurityHeaders;
use App\Services\Api\RefusalsForPeople;
use App\Services\Portal\DeviceId;
use App\Services\SignIn\SessionSignInStore;
use App\Support\Admin\AdminMenu;
use App\Support\Admin\AdminMenuEntry;
use App\Support\Api\ShownRefusal;
use App\Support\SignIn\TokenGrant;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\MemoryLogger;
use Tests\Support\ScriptedApi;
use Tests\TestCase;

/**
 * The pages and the layer every request passes through: the policy, the one cookie, private for a
 * signed-in person, the link to the source, the three faces and the component page.
 */
final class PagesTest extends TestCase
{
    /** The routes whose form always signs this browser out: the sign-out, and signing out everywhere. */
    private const array SIGNS_OUT_EVERY_TIME = ['signOut', 'portal.security.endAll'];

    /** The routes that end one session, which signs this browser out where the session is its own, so its row's form is marked. */
    private const array SIGNS_OUT_ITS_OWN = ['portal.security.end'];

    /**
     * Every page a browser can open now, and whether it needs a person signed in.
     *
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function pages(): array
    {
        return [
            'the public home page' => ['/', false],
            'the component page' => ['/components', false],
            'a group\'s page of the kit' => ['/components/forms', false],
            'the theme\'s page of its base' => ['/components/theme/base', false],
            'the theme\'s page of its layout' => ['/components/theme/layout', false],
            'the theme\'s page of its components' => ['/components/theme/components', false],
            'the theme\'s page of its forms' => ['/components/theme/forms', false],
            'a page that does not exist' => ['/noSuchPage', false],
            'the portal home page' => ['/portal', true],
            'the admin home page' => ['/admin', true],
        ];
    }

    /**
     * @param  string  $path  The page.
     * @param  bool  $signedIn  Whether a person is signed in.
     */
    #[DataProvider('pages')]
    public function test_every_page_carries_the_policy_the_source_link_and_nothing_inline(string $path, bool $signedIn): void
    {
        if ($signedIn) {
            $this->signIn();
        } else {
            $this->organizationAlone();
        }

        $response = $this->get($path);

        $this->assertContains($response->getStatusCode(), [200, 404]);
        $response->assertHeader('Content-Security-Policy', ContentSecurityHeaders::POLICY);
        $html = (string) $response->getContent();
        $this->assertStringContainsString('href="https://source.mh.test/makerhome"', $html);
        $this->assertDoesNotMatchRegularExpression('/<script(?![^>]*\ssrc=)[^>]*>/i', $html, 'No inline script.');
        $this->assertDoesNotMatchRegularExpression('/\sstyle\s*=/i', $html, 'No style attribute.');
        $this->assertDoesNotMatchRegularExpression('/<style\b/i', $html, 'No style element.');
        // A link may lead to another host, as the calendar feed's leads to the server; nothing is loaded from one.
        $this->assertDoesNotMatchRegularExpression('/<(script|link|img|iframe|source|video|audio)\b[^>]*\s(src|href)="(https?:)?\/\/(?!source\.mh\.test\/|localhost[\/"])/i', $html, 'Nothing loaded from another host.');
        $this->assertMatchesRegularExpression('#<link rel="stylesheet" href="/assets/vendor/tabler/tabler\.min\.css\?v=\d+">#', $html);
        $this->assertMatchesRegularExpression('#<script src="/assets/vendor/tabler/tabler\.min\.js\?v=\d+" defer></script>#', $html);
        $this->assertMatchesRegularExpression('#<script src="/assets/sendOnce\.js\?v=\d+" defer></script>#', $html, 'Every form of every page is sent once.');
        $this->assertMatchesRegularExpression('#<script src="/assets/signOut\.js\?v=\d+" defer></script>#', $html, 'Every page forgets what the portal keeps as a sign-out form is sent.');
        $this->assertMatchesRegularExpression('#<link rel="icon" href="/assets/portal/icon\.svg\?v=\d+" type="image/svg\+xml">#', $html, 'Every page names the site\'s own icon, so no browser asks for one that is not there.');
        $this->assertFileExists(public_path('assets/portal/icon.svg'));
        $response->assertHeader('MH-Request-Id');
    }

    /**
     * Every page that draws a way to sign out, in each face.
     *
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function signOutForms(): array
    {
        return [
            'the public layout, signed in' => ['/walk-in', true],
            'the page of the kit\'s forms' => ['/components/forms', false],
            'the portal home page' => ['/portal', true],
            'the admin home page' => ['/admin', true],
        ];
    }

    /**
     * @param  string  $path  The page.
     * @param  bool  $signedIn  Whether a person is signed in.
     */
    #[DataProvider('signOutForms')]
    public function test_every_sign_out_form_is_marked_so_what_the_portal_keeps_is_forgotten(string $path, bool $signedIn): void
    {
        if ($signedIn) {
            $this->signIn();
        } else {
            $this->organizationAlone();
        }

        $html = (string) $this->get($path)->assertOk()->getContent();

        $forms = preg_match_all('#<form\s[^>]*action="http://localhost/sign-out"[^>]*>#', $html, $found);
        $this->assertGreaterThan(0, $forms, 'The page draws a way to sign out.');
        foreach ($found[0] as $form) {
            $this->assertStringContainsString('data-mh-sign-out', $form);
        }
    }

    public function test_every_form_in_every_view_that_signs_this_browser_out_is_marked_so_what_the_portal_keeps_is_forgotten(): void
    {
        $found = [];
        $unmarked = [];
        $views = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(resource_path('views'), \FilesystemIterator::SKIP_DOTS));
        foreach ($views as $file) {
            if (! $file instanceof \SplFileInfo || ! str_ends_with($file->getFilename(), '.blade.php')) {
                continue;
            }
            // Comments are dropped, and PHP's arrows, so a tag is read to its own end.
            $source = str_replace(['->', '=>'], ['-.', '=.'], (string) preg_replace('/\{\{--.*?--\}\}/s', '', (string) file_get_contents($file->getPathname())));
            $view = substr($file->getPathname(), strlen(resource_path('views')) + 1);
            preg_match_all('/<(?:form|x-confirm-action)\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*>/', $source, $tags);
            foreach (self::SIGNS_OUT_EVERY_TIME as $route) {
                foreach ($tags[0] as $tag) {
                    if (str_contains($tag, "route('".$route."'")) {
                        $found[] = $view.' '.$route;
                        if (preg_match('/\sdata-mh-sign-out\b|\s:?sign-out\b/', $tag) !== 1) {
                            $unmarked[] = $view.': '.$tag;
                        }
                    }
                }
            }
            foreach (self::SIGNS_OUT_ITS_OWN as $route) {
                $forms = array_filter($tags[0], static fn (string $tag): bool => str_contains($tag, "route('".$route."'"));
                if ($forms === []) {
                    continue;
                }
                $found[] = $view.' '.$route;
                if (array_filter($forms, static fn (string $tag): bool => str_contains($tag, 'data-mh-sign-out')) === []) {
                    $unmarked[] = $view.': no form of '.$route.' is marked for the session of this browser';
                }
            }
        }

        foreach (['features/shell/account-menu.blade.php signOut', 'portal/security/show.blade.php portal.security.endAll', 'portal/security/show.blade.php portal.security.end'] as $expected) {
            $this->assertContains($expected, $found, 'The walk finds '.$expected.'.');
        }
        $this->assertSame([], $unmarked, 'Every form that signs this browser out is marked data-mh-sign-out (a box by `sign-out`).');
    }

    public function test_the_frontend_sets_exactly_one_cookie_the_session_under_the_host_prefix(): void
    {
        $cookies = $this->get('/')->headers->getCookies();

        $this->assertCount(1, $cookies);
        $cookie = $cookies[0];
        $this->assertSame('__Host-mhSession', $cookie->getName());
        $this->assertTrue($cookie->isSecure());
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertSame('/', $cookie->getPath());
        $this->assertNull($cookie->getDomain());
        $this->assertSame(Cookie::SAMESITE_LAX, $cookie->getSameSite());
    }

    public function test_a_form_post_sets_only_the_session_cookie_too(): void
    {
        $this->signIn();
        $this->fakeRevocation();

        $names = array_map(static fn (Cookie $cookie): string => $cookie->getName(), $this->post('/sign-out')->headers->getCookies());

        $this->assertSame(['__Host-mhSession'], $names);
    }

    public function test_the_session_cookie_names_an_entry_and_holds_no_token(): void
    {
        $this->signIn('theAccessToken');

        $response = $this->get('/portal');

        $this->assertStringNotContainsString('theAccessToken', (string) $response->getContent());
        $this->assertSame([DeviceId::COOKIE, '__Host-mhSession'], array_map(static fn (Cookie $cookie): string => $cookie->getName(), $response->headers->getCookies()), 'A page of the portal sets the device id beside the session.');
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{40}$/', (string) $response->getCookie('__Host-mhSession')?->getValue());
        $this->assertStringNotContainsString('theAccessToken', (string) $response->getCookie(DeviceId::COOKIE)?->getValue());
    }

    public function test_a_signed_in_persons_pages_are_theirs_alone_and_a_visitors_are_as_made(): void
    {
        $this->organizationAlone();
        $this->get('/')->assertHeader('Cache-Control', 'max-age=60, private');

        $this->signIn();

        $this->get('/')->assertHeader('Cache-Control', 'no-cache, private');
        $this->get('/portal')->assertHeader('Cache-Control', 'no-cache, private');
    }

    public function test_a_419_answered_to_a_signed_in_person_is_theirs_alone(): void
    {
        $this->signIn();
        $this->fakeRevocation();
        // The forgery check lets every request through in the testing environment; outside it, it checks.
        $this->app->instance('env', 'local');

        $response = $this->post('/sign-out');

        $response->assertStatus(419)->assertSee('data-testid="errorPage"', false);
        $response->assertHeader('Cache-Control', 'no-cache, private');
        Http::assertNothingSent();
    }

    public function test_a_404_answered_to_a_signed_in_person_is_theirs_alone_and_shows_them_signed_in(): void
    {
        $this->signIn();

        $response = $this->get('/noSuchPage/at/all');

        $response->assertNotFound()->assertSee('Page not found')->assertSee('data-testid="signedIn"', false)->assertSee('Your home');
        $response->assertHeader('Cache-Control', 'no-cache, private');
    }

    /**
     * Every status Laravel ships a page of its own for, and others.
     *
     * @return array<string, array{0: int}>
     */
    public static function errorStatuses(): array
    {
        return array_combine(
            array_map(static fn (int $status): string => 'status '.$status, [400, 401, 402, 403, 404, 405, 419, 422, 429, 500, 502, 503]),
            array_map(static fn (int $status): array => [$status], [400, 401, 402, 403, 404, 405, 419, 422, 429, 500, 502, 503]),
        );
    }

    /**
     * @param  int  $status  The status the page answers.
     */
    #[DataProvider('errorStatuses')]
    public function test_every_error_status_is_the_frontends_own_page_in_its_layout_with_nothing_inline(int $status): void
    {
        Route::middleware('web')->get('/answerWith/{status}', static function (string $status): never {
            throw new HttpException((int) $status);
        });

        self::assertTheFrontendsErrorPage($this->get('/answerWith/'.$status), $status);
    }

    public function test_an_unexpected_failure_is_the_frontends_500_page(): void
    {
        Route::middleware('web')->get('/failsUnexpectedly', static fn (): never => throw new \RuntimeException('Something the page did not expect.'));

        self::assertTheFrontendsErrorPage($this->get('/failsUnexpectedly'), 500);
    }

    public function test_every_error_page_laravel_ships_has_the_frontends_in_front_of_it(): void
    {
        $shipped = glob($this->app->basePath('vendor/laravel/framework/src/Illuminate/Foundation/Exceptions/views/[0-9]*.blade.php')) ?: [];

        $this->assertNotEmpty($shipped);
        foreach ($shipped as $page) {
            $this->assertFileExists(resource_path('views/errors/'.basename($page)));
        }
    }

    public function test_the_portal_and_the_admin_screens_send_nobody_signed_in_to_sign_in_and_back(): void
    {
        $this->get('/portal')->assertRedirect('http://localhost/sign-in?returnTo=%2Fportal');
        $this->get('/admin')->assertRedirect('http://localhost/sign-in?returnTo=%2Fadmin');
    }

    public function test_a_form_sent_with_nobody_signed_in_comes_back_from_signing_in_to_the_page_it_was_sent_from(): void
    {
        $this->post('/admin/people', ['name' => 'A'], ['Referer' => 'http://localhost/admin/people/new?cursor=c1'])
            ->assertRedirect('http://localhost/sign-in?returnTo=%2Fadmin%2Fpeople%2Fnew');
        $this->delete('/portal/security/sessions', [], ['Referer' => 'http://localhost/portal/security'])
            ->assertRedirect('http://localhost/sign-in?returnTo=%2Fportal%2Fsecurity');
    }

    public function test_a_form_sent_with_nobody_signed_in_and_no_page_it_came_from_comes_back_to_its_faces_home(): void
    {
        $this->post('/admin/people', ['name' => 'A'])->assertRedirect('http://localhost/sign-in?returnTo=%2Fadmin');
        $this->post('/admin/people', ['name' => 'A'], ['Referer' => 'not an address'])->assertRedirect('http://localhost/sign-in?returnTo=%2Fadmin');
        $this->delete('/portal/security/sessions', [], ['Referer' => 'http://localhost//elsewhere.example/'])->assertRedirect('http://localhost/sign-in?returnTo=%2Fportal');
    }

    public function test_each_face_has_its_own_layout_and_navigation(): void
    {
        $this->organizationAlone();
        $this->get('/')->assertOk()->assertSee('data-testid="publicNavigation"', false)->assertSee('Sign in');

        $this->signIn();

        $this->get('/')->assertRedirect('http://localhost/portal');
        $this->asANewRequest();
        $this->get('/portal')->assertOk()->assertSee('data-testid="portalNavigation"', false)->assertSee('Sign out');
        $this->asANewRequest();
        $this->get('/admin')->assertOk()->assertSee('data-testid="adminNavigation"', false)->assertSee('aria-current="page"', false);
    }

    public function test_the_admin_menu_shows_what_service_providers_added_in_their_order(): void
    {
        $this->app->afterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add(new AdminMenuEntry('Sample form', 'kit.modal'));
        });
        $this->signIn();

        $html = (string) $this->get('/admin')->getContent();

        $this->assertMatchesRegularExpression('#<span class="nav-link-title">Home</span>.*<span class="nav-link-title">Sample form</span>#s', $html);
        $this->assertStringContainsString('href="http://localhost/components/modal"', $html);
    }

    public function test_the_component_page_shows_each_component_in_the_reference_layout(): void
    {
        $this->organizationAlone();
        foreach (['forms' => ['referenceNavigation', 'buttons', 'form', 'modal', 'refusal'], 'telling' => ['referenceNavigation', 'alerts'], 'lists' => ['referenceNavigation', 'x-table']] as $group => $testIds) {
            $response = $this->get('/components/'.$group)->assertOk();
            foreach ($testIds as $testId) {
                $response->assertSee('data-testid="'.$testId.'"', false);
            }
        }
        $this->get('/components/other')->assertNotFound();
    }

    public function test_a_refusal_shows_the_persons_sentences_escaped(): void
    {
        $view = $this->blade('<x-refusal :refusal="$refusal" />', [
            'refusal' => new ShownRefusal('invalidArgument', 'Try <script>x</script> again.', ['email' => 'Not <b>an</b> address.']),
        ]);

        $view->assertSee('Try &lt;script&gt;x&lt;/script&gt; again.', false);
        $view->assertSee('Not &lt;b&gt;an&lt;/b&gt; address.', false);
        $view->assertDontSee('<script>', false);
        $view->assertDontSee('<b>', false);
    }

    public function test_a_refusal_made_for_a_person_never_shows_the_developers_message(): void
    {
        $refusal = Refusal::fromArray(['error' => [
            'code' => 'conflict',
            'message' => 'Someone changed this first. Reload it and try again.',
            'devMessage' => 'The row version 7 is older than the stored version 9.',
            'fields' => ['name' => 'This name was changed.'],
        ]]);

        $view = $this->blade('<x-refusal :refusal="$refusal" />', ['refusal' => (new RefusalsForPeople(new MemoryLogger))->forPerson($refusal, 'changeThing')]);

        $view->assertSee('Someone changed this first. Reload it and try again.');
        $view->assertSee('This name was changed.');
        $view->assertDontSee('row version');
    }

    public function test_a_front_header_that_is_not_an_address_is_refused_before_any_page(): void
    {
        config(['frontend.front_address_header' => 'CF-Connecting-IP']);

        $response = $this->call('GET', '/', server: ['REMOTE_ADDR' => '127.0.0.1', 'MH_LISTENER' => 'connector', 'HTTP_X_FORWARDED_PROTO' => 'https', 'HTTP_CF_CONNECTING_IP' => '203.0.113.9, 198.51.100.7']);

        $this->assertSame(400, $response->getStatusCode());
        $response->assertSee('data-testid="errorPage"', false);
        $response->assertHeader('Content-Security-Policy', ContentSecurityHeaders::POLICY);
    }

    public function test_a_page_that_does_not_exist_is_the_404_page(): void
    {
        $this->get('/noSuchPage')->assertNotFound()->assertSee('Page not found');
    }

    /**
     * The answer is the frontend's own error page for the status: in the public layout, with the link to
     * the source, and nothing inline.
     *
     * @param  TestResponse<Response>  $response  The answer.
     * @param  int  $status  The status it should have.
     */
    private static function assertTheFrontendsErrorPage(TestResponse $response, int $status): void
    {
        $response->assertStatus($status);
        $response->assertSee('data-testid="errorPage"', false);
        $response->assertSee('data-testid="publicNavigation"', false);
        $html = (string) $response->getContent();
        self::assertStringContainsString('href="https://source.mh.test/makerhome"', $html);
        self::assertDoesNotMatchRegularExpression('/<style\b/i', $html, 'No style element.');
        self::assertDoesNotMatchRegularExpression('/\sstyle\s*=/i', $html, 'No style attribute.');
        self::assertDoesNotMatchRegularExpression('/<script(?![^>]*\ssrc=)[^>]*>/i', $html, 'No inline script.');
    }

    /**
     * Sign a person in, as the return from the server leaves the session. The admin screens ask the API
     * who the person is and what they may do: it answers that it will not say, so nothing past the home
     * is offered and no call leaves the test. The calendar the member's pages draw has nothing on it.
     *
     * @param  string  $accessToken  Their token.
     */
    private function signIn(string $accessToken = 'access'): void
    {
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant($accessToken, 'refresh', time() + 600))->toArray()]);
        $api = (new ScriptedApi)
            ->always('GET', '/api/v1/tokens/current', 403, ['error' => ['code' => 'permissionMissing', 'message' => 'You may not do that.', 'devMessage' => 'Not held.', 'fields' => new \stdClass]])
            ->always('DELETE', '/api/v1/tokens/current', 204)
            ->always('POST', '/api/v1/frontendSignIns/signOuts', 204)
            ->always('GET', '/api/v1/organization', 200, ['etag' => '"r519909771fa60d0fdfbbf38874885cb5"', 'name' => 'Sample organization', 'timeZone' => 'UTC', 'currency' => 'USD', 'securityContact' => null, 'headline' => '', 'introduction' => '', 'reasonsToJoin' => null, 'aboutTeaching' => null, 'aboutMembership' => null, 'postalAddress' => [], 'ageBands' => [0, 16, 18], 'notSet' => [], 'waitlistMode' => 'everyone', 'calendarFeedUrl' => 'https://server.example.org/api/v1/calendarFeed', 'readsAccessCards' => false, 'challengeRequired' => false, 'referralsOn' => false, 'doorUnlockMaxSeconds' => 28800, 'gravatarEnabled' => true, 'feedbackButton' => true, 'adminMessageSender' => 'The admins', 'sessionTerms' => ['registrationClosesHoursBefore' => 0, 'pricingLevelChangeAllowed' => false, 'cancelHoursBefore' => 24, 'cancellationFeePercent' => 100, 'keepsMaterialsFee' => false, 'reviewsAsked' => true], 'firstTermStartsWithinDays' => 60, 'adminMessageSentAs' => 'organization'])
            ->always('GET', '/api/v1/taskLists', 403, ['error' => ['code' => 'permissionMissing', 'message' => 'You may not do that.', 'devMessage' => 'Not held.', 'fields' => new \stdClass]])
            ->always('GET', '/api/v1/categories', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null])
            ->always('GET', '/api/v1/announcements', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null])
            ->always('GET', '/api/v1/sessions', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null])
            ->always('GET', '/api/v1/areaBusyTimes', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);
        $this->app->instance(ApiTransport::class, $api);
    }

    /**
     * Answer what a visitor's page reads: the organization, which every page's shell reads for its name
     * and the kit's samples for their currency, and the home's empty lists; nothing else.
     */
    private function organizationAlone(): void
    {
        $this->app->instance(ApiTransport::class, (new ScriptedApi)
            ->always('GET', '/api/v1/organization', 200, A::organization())
            ->always('GET', '/api/v1/categories', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null])
            ->always('GET', '/api/v1/announcements', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null])
            ->always('GET', '/api/v1/sessions', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null])
            ->always('GET', '/api/v1/areaBusyTimes', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null])
            ->always('GET', '/api/v1/mailingLists', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]));
    }

    /**
     * Answer the revocation at sign-out.
     */
    private function fakeRevocation(): void
    {
        Http::fake(['*/api/v1/tokens/current' => Http::response('', 204)]);
    }
}
