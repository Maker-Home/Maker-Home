<?php

declare(strict_types=1);

namespace Tests\Support\CheckoutGuard;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Contracts\Payments\CheckoutAttempt;
use App\Contracts\Payments\CheckoutGuard;
use App\Contracts\SettingsReader;
use App\Contracts\System\Alerts;
use App\Models\CheckoutGuard\CheckoutPause;
use App\Services\CheckoutGuard\CheckoutPauses;
use App\Services\Integrations\PluginFolders;
use App\Support\SettingDeclarations;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Psr\Log\LoggerInterface;
use Tests\Support\FakeActorContext;
use Tests\Support\StaticSettings;
use Tests\Support\System\RecordingAlerts;

/**
 * A process of its own that does one piece of the checkout guard's work, for the tests of two requests at
 * once: several of these run together against the run's database, each booting the application afresh,
 * so their writes truly meet. Started as `php -r` with the run's environment, at the test's moment and
 * with its settings and its challenge plugin's folder; once booted it says `ready` on a line of its own
 * and waits at the gate, a session lock the test holds.
 *
 * A decline notes one public decline and prints, as JSON, the alerts it posted. A pause by hand pauses
 * public checkout as an admin; once its read has found no pause holding, and before it saves, it says
 * `read` on a line of its own and waits at a second gate, so two such pauses have both read before
 * either saves. It prints the id of the pause it answered, or `databaseError` where the database refused
 * the write and the error came out.
 */
final class ConcurrentCheckoutGuardWork
{
    /**
     * The `php -r` code that starts one decline.
     *
     * @param  string  $gate  The session lock to wait at before noting it.
     * @param  string  $moment  The moment it is noted at, in ISO 8601.
     * @param  string  $pluginFolders  The folder the test's challenge plugin is placed in.
     * @param  array<string, string|int>  $settings  The settings that differ from their defaults.
     * @param  string  $attemptId  The attempt's id.
     * @param  string  $address  The address it came from.
     *
     * @throws \JsonException When the settings cannot be written.
     */
    public static function decline(string $gate, string $moment, string $pluginFolders, array $settings, string $attemptId, string $address): string
    {
        return self::command('runDecline', [$gate, $moment, $pluginFolders, json_encode($settings, JSON_THROW_ON_ERROR), $attemptId, $address]);
    }

    /**
     * The `php -r` code that starts one pause by hand.
     *
     * @param  string  $gate  The session lock to wait at before pausing.
     * @param  string  $readGate  The session lock to wait at once the pause has read and before it saves.
     * @param  string  $moment  The moment it pauses at, in ISO 8601.
     * @param  string  $reason  Why, as an admin writes it.
     */
    public static function pauseByHand(string $gate, string $readGate, string $moment, string $reason): string
    {
        return self::command('runPauseByHand', [$gate, $readGate, $moment, $reason]);
    }

    /**
     * Boot, wait at the gate and note one public decline.
     *
     * @param  string  $gate  The session lock to wait at.
     * @param  string  $moment  The moment, in ISO 8601.
     * @param  string  $pluginFolders  The folder the test's challenge plugin is placed in.
     * @param  string  $settings  The settings that differ from their defaults, as JSON.
     * @param  string  $attemptId  The attempt's id.
     * @param  string  $address  The address it came from.
     *
     * @throws \RuntimeException When the gate did not open within a minute.
     * @throws \JsonException When the settings cannot be read or the alerts written.
     */
    public static function runDecline(string $gate, string $moment, string $pluginFolders, string $settings, string $attemptId, string $address): void
    {
        $app = self::boot($moment);
        $values = [];
        foreach ($app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $values[$name] = $declaration->default;
        }
        /** @var array<string, string|int> $changed */
        $changed = json_decode($settings, true, 4, JSON_THROW_ON_ERROR);
        $app->instance(SettingsReader::class, new StaticSettings([...$values, ...$changed]));
        $alerts = new RecordingAlerts;
        $app->instance(Alerts::class, $alerts);
        $app->instance(PluginFolders::class, new PluginFolders([$pluginFolders], $app->make(LoggerInterface::class)));
        $guard = $app->make(CheckoutGuard::class);
        self::await($app, $gate);
        $guard->recordResult($attemptId, new CheckoutAttempt($address), null, false);
        fwrite(STDOUT, json_encode(array_column($alerts->posted, 'text'), JSON_THROW_ON_ERROR));
    }

    /**
     * Boot, wait at the gate and pause public checkout as an admin, waiting at the second gate between
     * the read and the save.
     *
     * @param  string  $gate  The session lock to wait at.
     * @param  string  $readGate  The session lock to wait at once read.
     * @param  string  $moment  The moment, in ISO 8601.
     * @param  string  $reason  Why.
     *
     * @throws \RuntimeException When a gate did not open within a minute.
     */
    public static function runPauseByHand(string $gate, string $readGate, string $moment, string $reason): void
    {
        $app = self::boot($moment);
        $locks = $app->make(NamedLock::class);
        $app->make(Dispatcher::class)->listen('eloquent.creating: '.CheckoutPause::class, static function () use ($locks, $readGate): void {
            fwrite(STDOUT, "read\n");
            fflush(STDOUT);
            if (! $locks->acquireForSession($readGate, 60.0)) {
                throw new \RuntimeException('The second gate did not open.');
            }
            $locks->releaseForSession($readGate);
        });
        $pauses = $app->make(CheckoutPauses::class);
        $database = $app->make(ConnectionInterface::class);
        self::await($app, $gate);
        try {
            $pause = $app->make(ActorContext::class)->actingAs(
                FakeActorContext::person(),
                static fn (): CheckoutPause => $database->transaction(static fn (): CheckoutPause => $pauses->pauseByHand($reason)),
            );
        } catch (QueryException) {
            fwrite(STDOUT, 'databaseError');

            return;
        }
        fwrite(STDOUT, $pause->public_id);
    }

    /**
     * The `php -r` code that calls one of the runs with its arguments.
     *
     * @param  string  $run  The run's method.
     * @param  list<string>  $arguments  Its arguments.
     */
    private static function command(string $run, array $arguments): string
    {
        return 'require "vendor/autoload.php"; \\'.self::class.'::'.$run.'('
            .implode(', ', array_map(static fn (string $argument): string => var_export($argument, true), $arguments)).');';
    }

    /**
     * Boot the application at a moment.
     *
     * @param  string  $moment  The moment, in ISO 8601.
     */
    private static function boot(string $moment): Application
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse($moment));
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();

        return $app;
    }

    /**
     * Say `ready`, and wait at the gate until the test opens it.
     *
     * @param  Application  $app  The application.
     * @param  string  $gate  The session lock.
     *
     * @throws \RuntimeException When the gate did not open within a minute.
     */
    private static function await(Application $app, string $gate): void
    {
        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->acquireForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseForSession($gate);
    }
}
