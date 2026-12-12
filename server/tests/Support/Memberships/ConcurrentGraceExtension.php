<?php

declare(strict_types=1);

namespace Tests\Support\Memberships;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Models\Memberships\GraceExtension;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Services\Memberships\GraceExtensionWriter;
use App\Support\ActedBy;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Application;
use Tests\Support\FakeActorContext;

/**
 * A process of its own that extends a membership's grace, for the tests of two presses at once: two of
 * these run together against the run's database, each booting the application afresh, so their
 * transactions truly meet. Started as `php -r` with the run's environment; once booted it says `ready` on
 * a line of its own and waits at the gate, a session lock the test holds, then extends the grace and
 * prints the public id of the extension it was answered with, or the code of a refusal.
 */
final class ConcurrentGraceExtension
{
    /**
     * The `php -r` code that starts one.
     *
     * @param  string  $gate  The session lock to wait at before acting.
     * @param  string  $membershipId  The membership's public id.
     * @param  string  $adminId  The public id of the admin who acts.
     * @param  string  $until  The last day of grace, `Y-m-d`.
     * @param  string  $reason  Why.
     */
    public static function command(string $gate, string $membershipId, string $adminId, string $until, string $reason): string
    {
        return 'require "vendor/autoload.php"; '
            .'\\'.self::class.'::run('.implode(', ', array_map(static fn (string $value): string => var_export($value, true), [$gate, $membershipId, $adminId, $until, $reason])).');';
    }

    /**
     * Boot the application, wait at the gate and extend.
     *
     * @param  string  $gate  The session lock to wait at.
     * @param  string  $membershipId  The membership's public id.
     * @param  string  $adminId  The public id of the admin who acts.
     * @param  string  $until  The last day of grace, `Y-m-d`.
     * @param  string  $reason  Why.
     *
     * @throws \RuntimeException When the gate did not open within a minute, or the membership or the admin is not there.
     */
    public static function run(string $gate, string $membershipId, string $adminId, string $until, string $reason): void
    {
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(ConsoleKernel::class)->bootstrap();
        $app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::person()));
        $membership = (new Membership)->newQuery()->where('public_id', $membershipId)->first() ?? throw new \RuntimeException('No such membership.');
        $admin = (new Person)->newQuery()->where('public_id', $adminId)->first() ?? throw new \RuntimeException('No such admin.');
        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->acquireForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseForSession($gate);
        $extended = $app->make(GraceExtensionWriter::class)->extend($membership, ActedBy::person($admin), $until, $reason);
        fwrite(STDOUT, $extended instanceof GraceExtension ? $extended->public_id : $extended->code->value);
    }
}
