<?php

declare(strict_types=1);

namespace Tests\Support\Billing;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Models\Memberships\Membership;
use App\Services\Billing\BillingDays;
use App\Support\Billing\BillingDay;
use App\Support\Refusal;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Foundation\Application;
use Tests\Support\FakeActorContext;

/**
 * A process of its own that begins one membership's billing day at the same moment as others, for the
 * tests of things sent together: several run together against the run's database, each booting the
 * application afresh, so their writes truly meet. Started as `php -r` with the run's environment; once
 * booted it says `ready` on a line of its own and waits at the gate, a session lock the test holds, then
 * begins the day in a transaction of its own and prints the day it was answered, or the refusal's code.
 */
final class ConcurrentBillingDay
{
    /**
     * The `php -r` code that starts one.
     *
     * @param  string  $membershipId  The membership's public id.
     * @param  string  $day  The day to begin from, `Y-m-d`.
     * @param  string  $gate  The session lock to wait at.
     */
    public static function command(string $membershipId, string $day, string $gate): string
    {
        return 'require "vendor/autoload.php"; '
            .'\\'.self::class.'::run('.var_export($membershipId, true).', '.var_export($day, true).', '.var_export($gate, true).');';
    }

    /**
     * Boot the application, wait at the gate and begin the day.
     *
     * @param  string  $membershipId  The membership's public id.
     * @param  string  $day  The day to begin from, `Y-m-d`.
     * @param  string  $gate  The session lock to wait at.
     *
     * @throws \RuntimeException When the gate did not open within a minute, or the membership is not there.
     */
    public static function run(string $membershipId, string $day, string $gate): void
    {
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(ConsoleKernel::class)->bootstrap();
        $app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::person()));
        $membership = (new Membership)->newQuery()->where('public_id', $membershipId)->first() ?? throw new \RuntimeException('No such membership.');
        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->takeForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseSession($gate);
        $billingDays = $app->make(BillingDays::class);
        $answer = $app->make(ConnectionInterface::class)->transaction(static fn (): BillingDay|Refusal => $billingDays->begin($membership, $day));
        fwrite(STDOUT, $answer instanceof Refusal ? $answer->code->value : $answer->countedFrom);
    }
}
