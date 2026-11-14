<?php

declare(strict_types=1);

namespace Tests\Support\Services;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Services\Services\Services;
use App\Services\Services\ServiceUnits;
use App\Support\Refusal;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Application;
use Tests\Support\FakeActorContext;

/**
 * A process of its own that changes the units of one service at the same moment as others, as two
 * requests sent together do, for the tests of things sent together. Started as `php -r` with the run's
 * environment; once booted it says `ready` on a line of its own and waits at the gate, a session lock the
 * test holds, then adds a unit, renumbers one or retires one, and prints `added`, `renumbered` or
 * `retired`, or the refusal's code. An exception is left to end the process with its message, which the
 * test reads as a failure.
 */
final class ConcurrentServiceUnitChange
{
    /** Add a unit to the service the id names, with the number given. */
    public const string ADD = 'add';

    /** Renumber the unit the id names to the number given. */
    public const string RENUMBER = 'renumber';

    /** Retire the unit the id names; the number is not read. */
    public const string RETIRE = 'retire';

    /**
     * The `php -r` code that starts one.
     *
     * @param  string  $act  One of the constants above.
     * @param  string  $publicId  The service's public id to add to, or the unit's to renumber or retire.
     * @param  string  $number  The number to add or renumber to.
     * @param  string  $gate  The session lock to wait at.
     */
    public static function command(string $act, string $publicId, string $number, string $gate): string
    {
        return 'require "vendor/autoload.php"; '
            .'\\'.self::class.'::run('.implode(', ', array_map(static fn (string $value): string => var_export($value, true), [$act, $publicId, $number, $gate])).');';
    }

    /**
     * Boot the application, wait at the gate and make the change.
     *
     * @param  string  $act  One of the constants above.
     * @param  string  $publicId  The service's or the unit's public id.
     * @param  string  $number  The number to add or renumber to.
     * @param  string  $gate  The session lock to wait at.
     *
     * @throws \RuntimeException When the gate did not open within a minute, or the id names nothing.
     */
    public static function run(string $act, string $publicId, string $number, string $gate): void
    {
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(ConsoleKernel::class)->bootstrap();
        $app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::person()));
        $locks = $app->make(NamedLock::class);
        $units = $app->make(ServiceUnits::class);
        $service = $act === self::ADD ? $app->make(Services::class)->find($publicId) : null;
        $unit = $act === self::ADD ? null : $units->find($publicId);
        if ($service === null && $unit === null) {
            throw new \RuntimeException('The id names nothing.');
        }
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->takeForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseSession($gate);
        [$answer, $done] = match (true) {
            $service !== null => [$units->add($service, $number, 'The sample rack'), 'added'],
            $act === self::RENUMBER => [$units->change($unit, $number, null), 'renumbered'],
            default => [$units->retire($unit), 'retired'],
        };
        fwrite(STDOUT, $answer instanceof Refusal ? $answer->code->value : $done);
    }
}
