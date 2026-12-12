<?php

declare(strict_types=1);

namespace Tests\Support\Pricing;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Enums\Ledger\InvoiceLineType;
use App\Services\Pricing\TaxTable;
use App\Support\Refusal;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Application;
use Tests\Support\FakeActorContext;

/**
 * A process of its own that changes the tax table at the same moment as others change the same part of
 * it, for the tests of things sent together: it sets a class by its key, untaxed, or puts a type of line in
 * a class. Started as `php -r` with the run's environment; once booted it says `ready` on a line of its own
 * and waits at the gate, a session lock the test holds, then makes the change and prints `set`, or the
 * refusal's code. An exception is left to end the process with its message, which the test reads as a
 * failure.
 */
final class ConcurrentTaxTableChange
{
    /**
     * The `php -r` code that starts one.
     *
     * @param  string  $type  The type of line to put in the class, as its value; empty to set the class.
     * @param  string  $classKey  The class's key.
     * @param  string  $gate  The session lock to wait at.
     */
    public static function command(string $type, string $classKey, string $gate): string
    {
        return 'require "vendor/autoload.php"; '
            .'\\'.self::class.'::run('.implode(', ', array_map(static fn (string $value): string => var_export($value, true), [$type, $classKey, $gate])).');';
    }

    /**
     * Boot the application, wait at the gate and make the change.
     *
     * @param  string  $type  The type of line to put in the class, as its value; empty to set the class.
     * @param  string  $classKey  The class's key: one that exists, where a type is put in it.
     * @param  string  $gate  The session lock to wait at.
     *
     * @throws \RuntimeException When the gate did not open within a minute, or the class is not there.
     */
    public static function run(string $type, string $classKey, string $gate): void
    {
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(ConsoleKernel::class)->bootstrap();
        $app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::person()));
        $locks = $app->make(NamedLock::class);
        $table = $app->make(TaxTable::class);
        $class = $type === '' ? null : ($table->findClass($classKey) ?? throw new \RuntimeException('The class is not there.'));
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->acquireForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseForSession($gate);
        $result = $class === null
            ? $table->setClass($classKey, 'Sample class', false, null)
            : $table->putTypeInClass(InvoiceLineType::from($type), $class, null);
        fwrite(STDOUT, $result instanceof Refusal ? $result->code->value : 'set');
    }
}
