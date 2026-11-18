<?php

declare(strict_types=1);

namespace Tests\Support\EventChangeRequests;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Contracts\People\PersonRecords;
use App\Contracts\SettingsReader;
use App\Services\EventChangeRequests\EventChangeRequestReader;
use App\Services\EventChangeRequests\EventChangeRequests;
use App\Support\Refusal;
use App\Support\SettingDeclarations;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Application;
use Tests\Support\FakeActorContext;
use Tests\Support\StaticSettings;

/**
 * A process of its own in which an admin approves a request to change a class at the same moment as
 * another, for the tests of things sent together. Started as `php -r` with the run's environment; once
 * booted it says `ready` on a line of its own and waits at the gate, a session lock the test holds, then
 * approves and prints `approved`, or the refusal's code. An exception is left to end the process with its
 * message, which the test reads as a failure.
 */
final class ConcurrentChangeRequestApproval
{
    /**
     * The `php -r` code that starts one.
     *
     * @param  string  $requestId  The public id of the request.
     * @param  string  $adminId  The public id of the admin who approves it.
     * @param  string  $gate  The session lock to wait at.
     */
    public static function command(string $requestId, string $adminId, string $gate): string
    {
        return 'require "vendor/autoload.php"; '
            .'\\'.self::class.'::run('.implode(', ', array_map(static fn (string $value): string => var_export($value, true), [$requestId, $adminId, $gate])).');';
    }

    /**
     * Boot the application, wait at the gate and approve.
     *
     * @param  string  $requestId  The request's public id.
     * @param  string  $adminId  The admin's public id.
     * @param  string  $gate  The session lock to wait at.
     *
     * @throws \RuntimeException When the gate did not open within a minute, or an id names nothing.
     */
    public static function run(string $requestId, string $adminId, string $gate): void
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
        $admin = $app->make(PersonRecords::class)->find($adminId) ?? throw new \RuntimeException('No such person.');
        $request = $app->make(EventChangeRequestReader::class)->find($requestId) ?? throw new \RuntimeException('No such request.');
        $requests = $app->make(EventChangeRequests::class);
        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->takeForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseSession($gate);
        $answer = $requests->approve($request, $admin, false);
        fwrite(STDOUT, $answer instanceof Refusal ? $answer->code->value : 'approved');
    }
}
