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
use App\Support\SystemRandomSource;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Psr\Clock\ClockInterface;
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
        $entries = $this->app->make(AdminMenu::class)->entries();
        $this->assertSame(['Home', 'People', 'Memberships', 'Plans', 'Roles', 'Integration keys', 'Clients', 'Sign-in sessions', 'Second factor resets', 'Rate limits', 'Settings', 'Jobs', 'Audit trail', 'Log', 'Backups', 'Providers', 'Outgoing webhooks', 'Webhook deliveries', 'Incoming webhooks', 'Notifications', 'Imports'], array_map(static fn (AdminMenuEntry $entry): string => $entry->label, $entries));
        foreach ($entries as $entry) {
            $this->assertTrue($this->app->make('router')->has($entry->routeName), "The menu entry {$entry->label} opens a route.");
        }
    }

    public function test_the_forgery_check_is_laravels_own_set_to_send_no_cookie(): void
    {
        $check = $this->app->make(PreventForgery::class);

        $this->assertInstanceOf(PreventRequestForgery::class, $check);
        $this->assertFalse($check->shouldAddXsrfTokenCookie());
        $this->assertContains(PreventForgery::class, $this->app->make(Kernel::class)->getMiddlewareGroups()['web']);
    }

    public function test_the_frontend_has_no_database_queue_or_mail(): void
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
