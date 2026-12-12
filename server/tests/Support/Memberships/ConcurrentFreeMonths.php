<?php

declare(strict_types=1);

namespace Tests\Support\Memberships;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Models\Memberships\FreeMonthGrant;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Services\Memberships\FreeMonthService;
use App\Support\ActedBy;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Application;
use Tests\Support\FakeActorContext;

/**
 * A process of its own that gives a membership free months or takes a grant back, for the tests of two presses
 * at once: two of these run together against the run's database, each booting the application afresh, so
 * their transactions truly meet. Started as `php -r` with the run's environment; once booted it says `ready`
 * on a line of its own and waits at the gate, a session lock the test holds, then acts and prints the public
 * id of the grant it was answered with and whether it is taken back, or the code of a refusal.
 */
final class ConcurrentFreeMonths
{
    /**
     * The `php -r` code that starts one.
     *
     * @param  string  $gate  The session lock to wait at before acting.
     * @param  string  $act  `give`, with a membership's public id, or `takeBack`, with a grant's.
     * @param  string  $recordId  The public id of the membership or the grant.
     * @param  string  $adminId  The public id of the admin who acts.
     */
    public static function command(string $gate, string $act, string $recordId, string $adminId): string
    {
        return 'require "vendor/autoload.php"; '
            .'\\'.self::class.'::run('.implode(', ', array_map(static fn (string $value): string => var_export($value, true), [$gate, $act, $recordId, $adminId])).');';
    }

    /**
     * Boot the application, wait at the gate and act.
     *
     * @param  string  $gate  The session lock to wait at.
     * @param  string  $act  `give` or `takeBack`.
     * @param  string  $recordId  The public id of the membership or the grant.
     * @param  string  $adminId  The public id of the admin who acts.
     *
     * @throws \RuntimeException When the gate did not open within a minute, or the record or the admin is not there.
     */
    public static function run(string $gate, string $act, string $recordId, string $adminId): void
    {
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(ConsoleKernel::class)->bootstrap();
        $app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::person()));
        $admin = (new Person)->newQuery()->where('public_id', $adminId)->first() ?? throw new \RuntimeException('No such admin.');
        $grant = $act === 'takeBack' ? (new FreeMonthGrant)->newQuery()->where('public_id', $recordId)->first() : null;
        $membership = $act === 'give' ? (new Membership)->newQuery()->where('public_id', $recordId)->first() : null;
        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->acquireForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseForSession($gate);
        $grants = $app->make(FreeMonthService::class);
        if ($membership !== null) {
            $done = $grants->grant($membership, 1, 'Thank you for helping.', ActedBy::person($admin), null);
        } elseif ($grant !== null) {
            $done = $grants->takeBack($grant, ActedBy::person($admin));
        } else {
            throw new \RuntimeException('No such record.');
        }
        fwrite(STDOUT, $done instanceof FreeMonthGrant ? $done->public_id.($done->isTakenBack() ? ' taken back' : '') : $done->code->value);
    }
}
