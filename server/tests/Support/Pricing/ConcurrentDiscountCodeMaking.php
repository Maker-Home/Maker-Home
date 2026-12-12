<?php

declare(strict_types=1);

namespace Tests\Support\Pricing;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Services\Pricing\DiscountCodes;
use App\Support\Pricing\NewDiscountCode;
use App\Support\Refusal;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Application;
use Tests\Support\FakeActorContext;

/**
 * A process of its own that makes a discount code at the same moment as others make the same code, as a
 * double press sends two requests, for the tests of things sent together. Started as `php -r` with the
 * run's environment; once booted it says `ready` on a line of its own and waits at the gate, a session
 * lock the test holds, then makes the code and prints `made`, or the refusal's code. An exception is left
 * to end the process with its message, which the test reads as a failure.
 */
final class ConcurrentDiscountCodeMaking
{
    /**
     * The `php -r` code that starts one.
     *
     * @param  string  $code  The code to make.
     * @param  string  $gate  The session lock to wait at.
     */
    public static function command(string $code, string $gate): string
    {
        return 'require "vendor/autoload.php"; '
            .'\\'.self::class.'::run('.implode(', ', array_map(static fn (string $value): string => var_export($value, true), [$code, $gate])).');';
    }

    /**
     * Boot the application, wait at the gate and make the code.
     *
     * @param  string  $code  The code to make.
     * @param  string  $gate  The session lock to wait at.
     *
     * @throws \RuntimeException When the gate did not open within a minute.
     */
    public static function run(string $code, string $gate): void
    {
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(ConsoleKernel::class)->bootstrap();
        $app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::person()));
        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->acquireForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseForSession($gate);
        $answer = $app->make(DiscountCodes::class)->create(new NewDiscountCode($code, 'A sample discount', null, null, 250000));
        fwrite(STDOUT, $answer instanceof Refusal ? $answer->code->value : 'made');
    }
}
