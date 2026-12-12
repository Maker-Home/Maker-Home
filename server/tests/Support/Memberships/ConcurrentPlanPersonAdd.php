<?php

declare(strict_types=1);

namespace Tests\Support\Memberships;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Services\Memberships\PlanPeople;
use App\Support\ActedBy;
use App\Support\Memberships\PlanPersonAsk;
use App\Support\Refusal;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Application;
use Tests\Support\FakeActorContext;

/**
 * A process of its own in which the payer adds a child to a plan at the same moment as another, as two presses
 * at once do, for the tests of things sent together (docs/design.md MEM-2, D271): several run together against
 * the run's database, each booting the application afresh, so their writes truly meet. Started as `php -r` with
 * the run's environment; once booted it says `ready` on a line of its own and waits at the gate, a session lock
 * the test holds, then adds and prints `added`, or the refusal's code. An exception is left to end the process
 * with its message, which the test reads as a failure.
 */
final class ConcurrentPlanPersonAdd
{
    /**
     * The `php -r` code that starts one.
     *
     * @param  string  $membershipId  The membership's public id.
     * @param  string  $payerId  The payer's public id, who adds.
     * @param  string  $gate  The session lock to wait at.
     * @param  string  $email  The child's address; none when empty.
     */
    public static function command(string $membershipId, string $payerId, string $gate, string $email = ''): string
    {
        return 'require "vendor/autoload.php"; '
            .'\\'.self::class.'::run('.implode(', ', array_map(static fn (string $value): string => var_export($value, true), [$membershipId, $payerId, $gate, $email])).');';
    }

    /**
     * Boot the application, wait at the gate and add a child.
     *
     * @param  string  $membershipId  The membership's public id.
     * @param  string  $payerId  The payer's public id.
     * @param  string  $gate  The session lock to wait at.
     * @param  string  $email  The child's address; none when empty.
     *
     * @throws \RuntimeException When the gate did not open within a minute, or an id names nothing.
     */
    public static function run(string $membershipId, string $payerId, string $gate, string $email): void
    {
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(ConsoleKernel::class)->bootstrap();
        $app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::person()));
        $membership = (new Membership)->newQuery()->where('public_id', $membershipId)->first() ?? throw new \RuntimeException('No such membership.');
        $payer = (new Person)->newQuery()->where('public_id', $payerId)->first() ?? throw new \RuntimeException('No such person.');
        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->acquireForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseForSession($gate);
        $answer = $app->make(PlanPeople::class)->add($membership, new PlanPersonAsk('Robin Example', $email === '' ? null : $email, 0), ActedBy::person($payer));
        fwrite(STDOUT, $answer instanceof Refusal ? $answer->code->value : 'added');
    }
}
