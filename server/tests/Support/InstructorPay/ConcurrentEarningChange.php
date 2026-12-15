<?php

declare(strict_types=1);

namespace Tests\Support\InstructorPay;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Contracts\People\PersonRepository;
use App\Contracts\SettingsReader;
use App\Services\InstructorPay\PersonEarningReader;
use App\Services\InstructorPay\PersonEarnings;
use App\Support\ActedBy;
use App\Support\Memberships\Money;
use App\Support\SettingDeclarations;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Application;
use Tests\Support\FakeActorContext;
use Tests\Support\StaticSettings;

/**
 * A process of its own that changes what an instructor earned at the same moment as another, for the
 * tests of things sent together: the treasurer setting a figure for a line's instructor and class, or the
 * job working a class out again. Started as `php -r` with the run's environment; once booted it says
 * `ready` on a line of its own and waits at the gate, a session lock the test holds, then does its act and
 * prints `done`. An exception is left to end the process with its message, which the test reads as a
 * failure.
 */
final class ConcurrentEarningChange
{
    /**
     * The `php -r` code that sets a figure for a line's instructor and class.
     *
     * @param  string  $earningId  The public id of the line.
     * @param  string  $personId  The public id of who sets it.
     * @param  int  $figure  The figure, in minor units of the line's currency.
     * @param  string  $gate  The session lock to wait at.
     */
    public static function setting(string $earningId, string $personId, int $figure, string $gate): string
    {
        return 'require "vendor/autoload.php"; '
            .'\\'.self::class.'::run('.var_export($gate, true).', '.var_export($earningId, true).', '.var_export($personId, true).', '.$figure.');';
    }

    /**
     * The `php -r` code that works a class out again, as the job does.
     *
     * @param  string  $sessionId  The session's public id.
     * @param  string  $gate  The session lock to wait at.
     */
    public static function workingOut(string $sessionId, string $gate): string
    {
        return 'require "vendor/autoload.php"; '
            .'\\'.self::class.'::run('.var_export($gate, true).', null, null, null, '.var_export($sessionId, true).');';
    }

    /**
     * Boot the application, wait at the gate and do the act.
     *
     * @param  string  $gate  The session lock to wait at.
     * @param  ?string  $earningId  The line's public id, to set a figure.
     * @param  ?string  $personId  The public id of who sets it.
     * @param  ?int  $figure  The figure.
     * @param  ?string  $sessionId  The session's public id, to work it out again.
     *
     * @throws \RuntimeException When the gate did not open within a minute, or an id names nothing.
     */
    public static function run(string $gate, ?string $earningId, ?string $personId, ?int $figure, ?string $sessionId = null): void
    {
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(ConsoleKernel::class)->bootstrap();
        $settings = [];
        foreach ($app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $settings[$name] = $declaration->default;
        }
        $app->instance(SettingsReader::class, new StaticSettings($settings));
        $app->instance(ActorContext::class, new FakeActorContext($sessionId === null ? FakeActorContext::person() : FakeActorContext::job('queuedJob:instructorPay')));
        $earnings = $app->make(PersonEarnings::class);
        $act = null;
        if ($sessionId !== null) {
            $act = static fn (): int => $earnings->workOutAgain($sessionId);
        } else {
            $earning = $app->make(PersonEarningReader::class)->find((string) $earningId) ?? throw new \RuntimeException('No such line.');
            $by = $app->make(PersonRepository::class)->find((string) $personId) ?? throw new \RuntimeException('No such person.');
            $act = static fn (): object => $earnings->correct($earning, new Money((int) $figure, $earning->currency), 'Set at the same moment.', ActedBy::person($by));
        }
        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->acquireForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseForSession($gate);
        $act();
        fwrite(STDOUT, 'done');
    }
}
