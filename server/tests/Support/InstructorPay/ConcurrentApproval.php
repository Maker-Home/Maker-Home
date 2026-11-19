<?php

declare(strict_types=1);

namespace Tests\Support\InstructorPay;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Contracts\People\PersonRecords;
use App\Contracts\SettingsReader;
use App\Services\InstructorPay\InstructorEarningReader;
use App\Services\InstructorPay\InstructorEarnings;
use App\Support\ActedBy;
use App\Support\SettingDeclarations;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Application;
use Tests\Support\FakeActorContext;
use Tests\Support\StaticSettings;

/**
 * A process of its own in which the treasurer approves a line of what an instructor earned at the same
 * moment as another, for the tests of things sent together. Started as `php -r` with the run's
 * environment; once booted it says `ready` on a line of its own and waits at the gate, a session lock the
 * test holds, then approves the line and prints `approved`. An exception is left to end the process with
 * its message, which the test reads as a failure.
 */
final class ConcurrentApproval
{
    /**
     * The `php -r` code that starts one.
     *
     * @param  string  $earningId  The public id of the line.
     * @param  string  $personId  The public id of who approves it.
     * @param  string  $gate  The session lock to wait at.
     */
    public static function command(string $earningId, string $personId, string $gate): string
    {
        return 'require "vendor/autoload.php"; '
            .'\\'.self::class.'::run('.var_export($earningId, true).', '.var_export($personId, true).', '.var_export($gate, true).');';
    }

    /**
     * Boot the application, wait at the gate and approve it.
     *
     * @param  string  $earningId  The line's public id.
     * @param  string  $personId  The public id of who approves it.
     * @param  string  $gate  The session lock to wait at.
     *
     * @throws \RuntimeException When the gate did not open within a minute, or an id names nothing.
     */
    public static function run(string $earningId, string $personId, string $gate): void
    {
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(ConsoleKernel::class)->bootstrap();
        $settings = [];
        foreach ($app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $settings[$name] = $declaration->default;
        }
        $app->instance(SettingsReader::class, new StaticSettings($settings));
        $app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::person()));
        $earning = $app->make(InstructorEarningReader::class)->find($earningId) ?? throw new \RuntimeException('No such line.');
        $by = $app->make(PersonRecords::class)->find($personId) ?? throw new \RuntimeException('No such person.');
        $earnings = $app->make(InstructorEarnings::class);
        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->takeForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseSession($gate);
        $earnings->approve($earning, ActedBy::person($by));
        fwrite(STDOUT, 'approved');
    }
}
