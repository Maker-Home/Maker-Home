<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\ApiClient\ApiTransport;
use App\Contracts\AccessTokens;
use App\Contracts\AuthorizationServer;
use App\Contracts\RandomSource;
use App\Contracts\SignInStore;
use App\Http\Middleware\PreventForgery;
use App\Services\Api\CallerAddress;
use App\Services\Api\HttpApiTransport;
use App\Services\SignIn\OAuthAuthorizationServer;
use App\Services\SignIn\SessionSignInStore;
use App\Services\SignIn\SignedInSession;
use App\Support\Admin\AdminMenu;
use App\Support\Admin\AdminMenuEntry;
use App\Support\CarbonClock;
use App\Support\Portal\PortalMenu;
use App\Support\Portal\PortalMenuEntry;
use App\Support\SystemRandomSource;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Psr\Clock\ClockInterface;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\ScriptedApi;
use Tests\TestCase;

/**
 * What the service providers bind, and the framework's parts the frontend leaves out.
 */
final class WiringTest extends TestCase
{
    public function test_each_contract_is_bound_to_the_frontends_own_implementation(): void
    {
        $this->assertInstanceOf(CarbonClock::class, $this->app->make(ClockInterface::class));
        $this->assertInstanceOf(SystemRandomSource::class, $this->app->make(RandomSource::class));
        $this->assertInstanceOf(HttpApiTransport::class, $this->app->make(ApiTransport::class));
        $this->assertInstanceOf(SessionSignInStore::class, $this->app->make(SignInStore::class));
        $this->assertInstanceOf(OAuthAuthorizationServer::class, $this->app->make(AuthorizationServer::class));
        $this->assertInstanceOf(SignedInSession::class, $this->app->make(AccessTokens::class));
        $this->assertInstanceOf(CallerAddress::class, $this->app->make(CallerAddress::class));
        $this->assertSame($this->app->make(AdminMenu::class), $this->app->make(AdminMenu::class));
        $this->assertSame($this->app->make(PortalMenu::class), $this->app->make(PortalMenu::class));
    }

    public function test_every_menu_entry_opens_a_route(): void
    {
        $entries = [
            ...array_map(static fn (AdminMenuEntry $entry): array => [$entry->label, $entry->routeName], $this->app->make(AdminMenu::class)->entries()),
            ...array_map(static fn (PortalMenuEntry $entry): array => [$entry->label, $entry->routeName], $this->app->make(PortalMenu::class)->entries()),
        ];

        $this->assertNotEmpty($entries);
        foreach ($entries as [$label, $routeName]) {
            $this->assertTrue($this->app->make('router')->has($routeName), "The menu entry {$label} opens a route.");
        }
    }

    public function test_the_forgery_check_is_laravels_own_set_to_send_no_cookie(): void
    {
        $check = $this->app->make(PreventForgery::class);

        $this->assertInstanceOf(PreventRequestForgery::class, $check);
        $this->assertFalse($check->shouldAddXsrfTokenCookie());
        $this->assertContains(PreventForgery::class, $this->app->make(Kernel::class)->getMiddlewareGroups()['web']);
    }

    public function test_a_form_from_another_origin_without_the_secret_is_refused_and_reaches_no_call(): void
    {
        // Laravel leaves the check out where the application's environment is testing; this test runs the
        // frontend's own check as a host runs it, by naming another for the length of the test.
        $this->app['env'] = 'production';
        $this->assertFalse($this->app->runningUnitTests());
        $api = (new ScriptedApi)->always('GET', '/api/v1/organization', 200, A::organization());
        $this->app->instance(ApiTransport::class, $api);
        $api->always('POST', '/api/v1/frontendSignIns/passwords', 422, ['error' => ['code' => 'signInRefused', 'message' => 'That address and password do not go together.', 'devMessage' => 'Refused.', 'fields' => new \stdClass]]);
        $api->always('POST', '/api/v1/frontendSignIns/passkeyChallenges', 200, A::passkeySignInChallenge());
        $this->get('/sign-in')->assertOk();
        $session = $this->app->make('session.store');
        $sessionId = $session->getId();
        $secret = $session->token();
        $this->assertIsString($secret);
        $form = ['address' => 'someone@example.org', 'password' => 'a password typed here'];

        foreach (['same-site', 'cross-site', 'none', null] as $site) {
            $headers = $site === null ? [] : ['Sec-Fetch-Site' => $site];
            $this->withCookie((string) config('session.cookie'), $sessionId)->post('/sign-in/password', $form, $headers)
                ->assertStatus(419)->assertSee('data-testid="errorPage"', false);
            $this->assertSame([], $api->callsTo('POST', '/api/v1/frontendSignIns/passwords'), 'Refused before any call, marked '.($site ?? 'nothing').'.');
        }

        $this->withCookie((string) config('session.cookie'), $sessionId)->post('/sign-in/password', [...$form, '_token' => $secret], ['Sec-Fetch-Site' => 'same-site'])->assertStatus(422);
        $this->assertCount(1, $api->callsTo('POST', '/api/v1/frontendSignIns/passwords'), 'The secret of the browser\'s session passes it.');
        $this->withCookie((string) config('session.cookie'), $sessionId)->post('/sign-in/password', $form, ['Sec-Fetch-Site' => 'same-origin'])->assertStatus(422);
        $this->assertCount(2, $api->callsTo('POST', '/api/v1/frontendSignIns/passwords'), 'A post the browser marks as from the same origin passes it.');
    }

    public function test_the_frontend_has_no_job_queue_or_mail(): void
    {
        $this->assertFalse($this->app->bound('db'));
        $this->assertFalse($this->app->bound('queue'));
        $this->assertFalse($this->app->bound('mailer'));
    }

    public function test_the_session_is_the_encrypted_file_store_under_the_host_prefix(): void
    {
        $this->assertSame('file', config('session.driver'));
        $this->assertTrue(config('session.encrypt'));
        $this->assertSame('__Host-mhSession', config('session.cookie'));
        $this->assertSame(hex2bin((string) getenv('MH_SESSION_STORE_KEY')), base64_decode(substr((string) config('app.key'), 7), true));
    }
}
