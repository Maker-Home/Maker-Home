<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Http\Middleware\ContentSecurityHeaders;
use App\Support\Portal\PortalShell;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * The portal's installable, offline shell (App\Http\Controllers\Portal\Shell; docs/design.md POR-2,
 * POR-3): the manifest, the service worker and the offline page are answered under /portal, to anyone,
 * with the policy headers, and the offline page holds nothing of a person.
 */
final class ShellTest extends PortalTestCase
{
    public function test_the_manifest_names_the_organization_and_installs_the_portal_with_its_icons(): void
    {
        $this->api->answer('GET', '/api/v1/organization', 200, ['etag' => '"r2a55f74afaa1383b4990398875efc2ff"', 'name' => 'Sample Organization', 'timeZone' => 'UTC', 'currency' => 'USD', 'securityContact' => null, 'headline' => '', 'introduction' => '', 'reasonsToJoin' => null, 'aboutTeaching' => null, 'postalAddress' => [], 'ageBands' => [0, 16, 18], 'notSet' => [], 'waitlistMode' => 'everyone', 'calendarFeedAddress' => 'https://server.example.org/api/v1/calendarFeed', 'readsAccessCards' => false, 'checkoutChallengeRequired' => false, 'referralsOn' => false, 'doorUnlockMaxSeconds' => 28800, 'gravatarEnabled' => true, 'feedbackButton' => true, 'adminMessageSender' => 'The admins', 'firstTermStartsWithinDays' => 60, 'adminMessageSentAs' => 'organization']);

        $response = $this->get('/portal/manifest.webmanifest');

        self::assertShellAnswer($response, 'application/manifest+json');
        $manifest = $response->json();
        $this->assertSame('Sample Organization', $manifest['name']);
        $this->assertSame('SO', $manifest['short_name'], 'A name of more than twelve characters is shortened to its words\' first letters.');
        $this->assertSame('Your membership, badge, classes and payments at Sample Organization.', $manifest['description']);
        $this->assertSame(['en', 'ltr'], [$manifest['lang'], $manifest['dir']]);
        $this->assertSame('/portal', $manifest['start_url']);
        $this->assertSame('/portal', $manifest['scope']);
        $this->assertSame('standalone', $manifest['display']);
        $this->assertSame([PortalShell::LIGHT_SURFACE, PortalShell::LIGHT_SURFACE], [$manifest['background_color'], $manifest['theme_color']]);
        $sizes = array_column($manifest['icons'], 'sizes');
        $this->assertContains('192x192', $sizes);
        $this->assertContains('512x512', $sizes);
        foreach ($manifest['icons'] as $icon) {
            $this->assertMatchesRegularExpression('#^/assets/portal/icon[-0-9]*\.(png|svg)\?v=\d+$#', $icon['src']);
            $file = public_path(explode('?', ltrim($icon['src'], '/'))[0]);
            $this->assertFileExists($file);
            if ($icon['type'] === 'image/png') {
                $this->assertSame($icon['sizes'], implode('x', array_slice((array) getimagesize($file), 0, 2)));
            }
        }
        $this->assertSame([['name' => 'Badge', 'url' => '/portal/badge', 'icons' => [$manifest['icons'][0]]]], $manifest['shortcuts']);
        $this->assertSame('192x192', $manifest['icons'][0]['sizes']);
    }

    public function test_the_manifest_of_an_organization_with_a_logo_names_the_icons_made_from_it(): void
    {
        $this->api->answer('GET', '/api/v1/organization', 200, A::organization('UTC', A::organizationLogo()));

        $manifest = $this->get('/portal/manifest.webmanifest')->assertOk()->json();

        $icons = '/organization/logos/'.A::id('logo').'/icon/';
        $this->assertSame([
            ['src' => $icons.'192.png', 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any'],
            ['src' => $icons.'512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any'],
            ['src' => $icons.'512-maskable.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable'],
        ], $manifest['icons']);
        $this->assertSame([['name' => 'Badge', 'url' => '/portal/badge', 'icons' => [$manifest['icons'][0]]]], $manifest['shortcuts']);
        $this->assertSame('SO', $manifest['short_name'], 'Each word\'s first letter in upper case.');
        $this->assertSame('Your membership, badge, classes and payments at Sample organization.', $manifest['description']);
        $this->assertSame([PortalShell::LIGHT_SURFACE, PortalShell::LIGHT_SURFACE], [$manifest['background_color'], $manifest['theme_color']]);
    }

    public function test_every_pages_head_names_the_touch_icon_and_the_bar_colour_of_each_theme(): void
    {
        $this->signInAsMember([], [self::membershipAnswer('good')]);
        $this->api->answer('GET', '/api/v1/organization', 200, A::organization('UTC', A::organizationLogo()));
        $withoutLogo = (string) $this->get('/portal')->assertOk()->getContent();
        $this->app->forgetScopedInstances();
        $withLogo = (string) $this->get('/portal')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#<link rel="apple-touch-icon" href="/assets/portal/icon-192\.png\?v=\d+">#', $withoutLogo);
        $this->assertStringContainsString('<link rel="apple-touch-icon" href="http://localhost/organization/logos/'.A::id('logo').'/icon/180.png">', $withLogo);
        foreach ([$withoutLogo, $withLogo] as $html) {
            $this->assertMatchesRegularExpression('~<meta name="theme-color" media="\(prefers-color-scheme: light\)" content="'.PortalShell::LIGHT_SURFACE.'">\s*<meta name="theme-color" media="\(prefers-color-scheme: dark\)" content="'.PortalShell::DARK_SURFACE.'">\s*<script src="/assets/theme\.js\?v=\d+"></script>~', $html, 'Both colours stand before the theme\'s script, which sets them to the theme chosen.');
        }
    }

    public function test_the_manifest_takes_the_systems_name_when_the_api_does_not_answer_the_organizations(): void
    {
        $this->api->answer('GET', '/api/v1/organization', 503, A::refusal('unavailable', 'The member system is busy.'));

        $this->assertSame('MakerHome', $this->get('/portal/manifest.webmanifest')->assertOk()->json('name'));
    }

    public function test_the_worker_is_answered_under_the_portal_as_a_script_that_may_govern_it(): void
    {
        $response = $this->get('/portal/serviceWorker.js');

        self::assertShellAnswer($response, 'text/javascript; charset=utf-8');
        $response->assertHeader('Service-Worker-Allowed', '/portal');
        $this->assertSame(file_get_contents(public_path(PortalShell::WORKER)), $response->getContent());
        $this->assertSame([], $this->api->callsBesideTheOrganization());
    }

    public function test_the_shell_opens_no_session_so_its_background_fetches_use_up_nothing_kept_for_the_next_page(): void
    {
        $this->signInAsMember();
        $this->app->make('session.store')->flash('portalShellSample', 'kept for the next page');

        foreach (['/portal/serviceWorker.js', '/portal/manifest.webmanifest', '/portal/offline', '/portal/serviceWorker.js'] as $path) {
            $this->get($path)->assertOk()->assertCookieMissing((string) config('session.cookie'));
        }

        $this->assertSame('kept for the next page', $this->app->make('session.store')->get('portalShellSample'));
    }

    public function test_the_worker_keeps_only_what_it_fetched_itself_with_no_cookie(): void
    {
        $source = (string) file_get_contents(public_path(PortalShell::WORKER));

        $this->assertSame(2, substr_count($source, '.put('), 'The worker stores in two places: the offline page and its files.');
        $this->assertStringContainsString("credentials: 'omit'", $source);
        $this->assertStringContainsString("var OFFLINE = '/portal/offline';", $source);
        $this->assertDoesNotMatchRegularExpression('/(localStorage|sessionStorage|indexedDB)/', $source, 'The worker keeps nothing but its store of the shell.');
    }

    public function test_the_offline_page_is_generic_to_anyone_and_reads_nothing_from_the_api(): void
    {
        $response = $this->get('/portal/offline');

        self::assertShellAnswer($response, 'text/html; charset=utf-8');
        $html = (string) $response->getContent();
        $response->assertSee('data-testid="offlineBanner"', false)->assertSee('data-mh-offline', false);
        $response->assertSee('data-field="name"', false)->assertSee('data-field="standing"', false)->assertSee('data-field="checked"', false);
        $this->assertStringNotContainsString('<form', $html, 'The page the worker keeps carries no form and so no forgery secret.');
        $this->assertStringNotContainsString('name="_token"', $html);
        $this->assertStringNotContainsString('<a class="nav-link"', $html, 'Every menu entry is greyed out.');
        $response->assertSee('<span class="nav-link disabled" aria-disabled="true"><span class="nav-link-title">Home</span></span>', false);
        $this->assertStringNotContainsString('data-testid="accountMenu"', $html, 'The offline page draws no account menu.');
        $this->assertStringNotContainsString('mh-switch', $html, 'The offline page draws no switch.');
        $this->assertStringNotContainsString('Signed in', $html);
        $this->assertSame([], $this->api->callsBesideTheOrganization());
    }

    public function test_the_offline_page_holds_nothing_of_a_signed_in_person(): void
    {
        $this->signInAsMember(['displayName' => 'Ada Sample']);

        $response = $this->get('/portal/offline');

        $response->assertOk()->assertDontSee('Ada Sample')->assertDontSee('member@example.org');
        $this->assertSame([], $this->api->callsBesideTheOrganization());
    }

    public function test_a_portal_page_carries_the_offer_to_install_hidden_with_its_script(): void
    {
        $this->signInAsMember([], [self::membershipAnswer('good')]);

        $html = (string) $this->get('/portal')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#<script src="/assets/portal/install\.js\?v=\d+" defer></script>#', $html);
        $this->assertMatchesRegularExpression('#<div class="alert alert-info" role="status" data-mh-install hidden data-testid="installOffer">\s*<p class="mb-2">Add Sample organization to your home screen for your badge and your membership in one tap\.</p>\s*<p class="mb-2" data-mh-install-steps hidden>Tap Share, then Add to Home Screen\.</p>#', $html);
        $this->assertMatchesRegularExpression('#<button type="button" class="btn btn-primary" data-mh-install-go hidden>Install</button>#', $html);
        $this->assertMatchesRegularExpression('#<button type="button" class="btn btn-outline-primary" data-mh-install-later hidden>Not now</button>#', $html);
        $this->assertMatchesRegularExpression('#<button type="button" class="btn btn-outline-primary" data-mh-install-ok hidden>Got it</button>#', $html);
        $this->assertLessThan(strpos($html, '<h1'), strpos($html, 'data-mh-install'), 'The offer stands above the page\'s header.');
    }

    public function test_the_offline_page_carries_no_offer_to_install(): void
    {
        $html = (string) $this->get('/portal/offline')->assertOk()->getContent();

        $this->assertStringNotContainsString('data-mh-install', $html);
        $this->assertStringNotContainsString(PortalShell::INSTALL_SCRIPT, $html);
    }

    public function test_the_offer_to_install_shows_once_on_a_phone_and_never_in_the_installed_portal(): void
    {
        $script = (string) file_get_contents(public_path(PortalShell::INSTALL_SCRIPT));
        $signOut = (string) file_get_contents(public_path('assets/signOut.js'));

        $this->assertStringContainsString("const MARK = 'mhPortalInstallOffered';", $script);
        $this->assertStringNotContainsString('mhPortalInstallOffered', $signOut, 'A sign-out leaves the mark.');
        $this->assertStringContainsString("const WIDE = '(min-width: 62rem)';", $script, 'The badge button\'s width.');
        $this->assertStringContainsString("window.matchMedia('(display-mode: standalone)').matches || navigator.standalone === true", $script);
        $this->assertStringContainsString("window.addEventListener('beforeinstallprompt', (event) => {", $script);
        $this->assertStringContainsString("window.addEventListener('appinstalled', answered);", $script);
        $this->assertStringContainsString('const OTHER_IOS_BROWSER = /CriOS|FxiOS|EdgiOS|OPiOS/;', $script);
        $this->assertStringNotContainsString('innerHTML', $script);
    }

    public function test_the_page_for_an_old_browser_loads_no_script_of_the_portal(): void
    {
        $response = $this->get('/portal/updateBrowser');

        self::assertShellAnswer($response, 'text/html; charset=utf-8');
        $response->assertSee('Update your browser')->assertSee('data-testid="updateBrowser"', false);
        $response->assertDontSee('assets/portal/portal.js', false);
        $this->assertSame([], $this->api->callsBesideTheOrganization());
    }

    /**
     * Assert that an answer of the shell is given to anyone under the policy headers, as a type.
     *
     * @param  TestResponse<Response>  $response  The answer.
     * @param  string  $type  Its content type.
     */
    private static function assertShellAnswer(TestResponse $response, string $type): void
    {
        $response->assertOk();
        $response->assertHeader('Content-Type', $type);
        $response->assertHeader('Content-Security-Policy', ContentSecurityHeaders::POLICY);
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $html = (string) $response->getContent();
        self::assertDoesNotMatchRegularExpression('/<script(?![^>]*\ssrc=)[^>]*>/i', $html, 'No inline script.');
        self::assertDoesNotMatchRegularExpression('/\sstyle\s*=/i', $html, 'No style attribute.');
    }
}
