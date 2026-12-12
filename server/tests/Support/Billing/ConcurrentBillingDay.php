<?php

declare(strict_types=1);

namespace Tests\Support\Billing;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Contracts\People\PersonMerger;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Services\Billing\BillingDays;
use App\Support\Audit\RecordGone;
use App\Support\Billing\BillingDay;
use App\Support\Refusal;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Foundation\Application;
use Tests\Support\FakeActorContext;

/**
 * A process of its own that begins one membership's billing day, or merges two people, at the same
 * moment as others, for the tests of things sent together: several run together against the run's
 * database, each booting the application afresh, so their writes truly meet. Started as `php -r` with
 * the run's environment; once booted it says `ready` on a line of its own and waits at the gate, a
 * session lock the test holds, then does its one thing and prints what it was answered: the day, a
 * refusal's code, `recordGone` where the person who pays was merged meanwhile, or `merged`.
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
     * The `php -r` code that starts one that merges a person into another.
     *
     * @param  string  $keptId  The public id of the person kept.
     * @param  string  $mergedId  The public id of the person merged into them.
     * @param  string  $gate  The session lock to wait at.
     */
    public static function mergeCommand(string $keptId, string $mergedId, string $gate): string
    {
        return 'require "vendor/autoload.php"; '
            .'\\'.self::class.'::runMerge('.var_export($keptId, true).', '.var_export($mergedId, true).', '.var_export($gate, true).');';
    }

    /**
     * Boot the application, wait at the gate and merge the two people.
     *
     * @param  string  $keptId  The public id of the person kept.
     * @param  string  $mergedId  The public id of the person merged into them.
     * @param  string  $gate  The session lock to wait at.
     *
     * @throws \RuntimeException When the gate did not open within a minute, or a person is not there.
     */
    public static function runMerge(string $keptId, string $mergedId, string $gate): void
    {
        $app = self::booted();
        $kept = (new Person)->newQuery()->where('public_id', $keptId)->first() ?? throw new \RuntimeException('No such person.');
        $merged = (new Person)->newQuery()->where('public_id', $mergedId)->first() ?? throw new \RuntimeException('No such person.');
        self::waitAt($app, $gate);
        $answer = $app->make(PersonMerger::class)->merge($kept, $merged);
        fwrite(STDOUT, $answer instanceof Refusal ? $answer->code->value : 'merged');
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
        $app = self::booted();
        $membership = (new Membership)->newQuery()->where('public_id', $membershipId)->first() ?? throw new \RuntimeException('No such membership.');
        self::waitAt($app, $gate);
        $billingDays = $app->make(BillingDays::class);
        try {
            $answer = $app->make(ConnectionInterface::class)->transaction(static fn (): BillingDay|Refusal => $billingDays->begin($membership, $day));
        } catch (RecordGone) {
            fwrite(STDOUT, 'recordGone');

            return;
        }
        fwrite(STDOUT, $answer instanceof Refusal ? $answer->code->value : $answer->countedFrom);
    }

    /**
     * The application, booted afresh, with a person acting.
     */
    private static function booted(): Application
    {
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(ConsoleKernel::class)->bootstrap();
        $app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::person()));

        return $app;
    }

    /**
     * Say `ready`, then wait at the gate until the test opens it.
     *
     * @param  Application  $app  The application.
     * @param  string  $gate  The session lock to wait at.
     *
     * @throws \RuntimeException When the gate did not open within a minute.
     */
    private static function waitAt(Application $app, string $gate): void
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
