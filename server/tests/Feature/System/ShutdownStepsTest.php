<?php

declare(strict_types=1);

namespace Tests\Feature\System;

use App\Contracts\SettingsReader;
use App\Contracts\System\Alerts;
use App\Http\Middleware\SignInPages\StartPagesSession;
use App\Support\SettingDeclarations;
use App\Support\System\AlertHandler;
use App\Support\System\ShutdownSteps;
use App\Support\System\SystemSettings;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Monolog\Level;
use Monolog\LogRecord;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\StaticSettings;
use Tests\Support\System\RecordingAlerts;
use Tests\TestCase;

/**
 * What a process leaves behind when it ends in the middle of its work (docs/design.md LOG-5, SEC-48,
 * R128): an error logged inside the request's transaction is alerted once the step the system part adds
 * rolls that transaction back, and a request on the sign-in pages that is stopped while it holds the lock
 * on its browser's session lets the lock go, so the browser's next request is not kept waiting.
 */
final class ShutdownStepsTest extends TestCase
{
    public function test_an_error_logged_in_a_transaction_still_open_when_the_process_ends_is_alerted(): void
    {
        $values = [];
        foreach ($this->app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $values[$name] = $declaration->default;
        }
        $this->app->instance(SettingsReader::class, new StaticSettings([...$values, SystemSettings::ALERT_TRANSPORT => 'h4Tq9ZsLw2RxK7nVb5McJp', SystemSettings::ALERT_PLACE => 'placeholderAlerts']));
        $alerts = new RecordingAlerts;
        $this->app->instance(Alerts::class, $alerts);
        $this->app->forgetInstance(AlertHandler::class);
        $handler = $this->app->make(AlertHandler::class);
        $database = $this->app->make(ConnectionInterface::class);
        $database->beginTransaction();

        $handler->handle(new LogRecord(new \DateTimeImmutable('now'), 'testing', Level::Error, 'A request stopped at its time limit'));
        $this->assertCount(0, $alerts->posted, 'The post waits for the transaction.');
        $this->app->make(ShutdownSteps::class)->run();

        $this->assertSame(0, $database->transactionLevel());
        $this->assertCount(1, $alerts->posted);
        $this->assertStringContainsString('A request stopped at its time limit', $alerts->posted[0]['text']);
    }

    public function test_a_sign_in_page_stopped_while_it_holds_its_browsers_session_lets_the_lock_go(): void
    {
        $this->app->make('config')->set('session.driver', 'array');
        $request = Request::create('https://server.localhost/signIn/security');
        $route = new Route(['GET'], 'signIn/security', static fn (): string => '');
        $route->bind($request);
        $request->setRouteResolver(static fn (): Route => $route);
        $free = null;

        $this->app->make(StartPagesSession::class)->handle($request, function (Request $request) use (&$free): Response {
            $id = $request->session()->getId();
            // The process ends here, as one PHP stops at its time limit does, before Laravel's own release.
            $this->app->make(ShutdownSteps::class)->run();
            $store = $this->app->make(CacheFactory::class)->store()->getStore();
            $this->assertInstanceOf(LockProvider::class, $store);
            $free = $store->lock('session:'.$id, 5)->get();

            return new Response('');
        });

        $this->assertTrue($free, 'The browser\'s next request takes the lock at once.');
    }
}
