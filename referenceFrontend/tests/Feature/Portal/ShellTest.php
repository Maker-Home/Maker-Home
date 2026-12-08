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
        $this->assertSame('Sample Organization', $manifest['short_name']);
        $this->assertSame('/portal', $manifest['start_url']);
        $this->assertSame('/portal', $manifest['scope']);
        $this->assertSame('standalone', $manifest['display']);
        $this->assertArrayNotHasKey('theme_color', $manifest);
        $this->assertArrayNotHasKey('background_color', $manifest);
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
