<?php

declare(strict_types=1);

namespace Tests\Support\Memberships;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Enums\Memberships\MembershipWriter;
use App\Models\Memberships\Membership;
use App\Services\Memberships\FirstTermStarts;
use App\Support\Refusal;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Application;
use Tests\Support\FakeActorContext;

/**
 * A process of its own that starts one membership's first term at the same moment as another, for the tests
 * of two starts sent together (docs/design.md MEM-24): the listener of a program's completion and the daily
 * job. Several run together against the run's database, each booting the application afresh, so their writes
 * truly meet. Started as `php -r` with the run's environment; once booted it says `ready` on a line of its own
 * and waits at the gate, a session lock the test holds, then starts the term and prints what it was answered:
 * `started`, `waitedNot` where the term had started already, or a refusal's code.
 */
final class ConcurrentFirstTermStart
{
    /**
     * The `php -r` code that starts one.
     *
     * @param  string  $membershipId  The membership's public id.
     * @param  string  $day  The day to start it on, `Y-m-d`.
     * @param  MembershipWriter  $writer  What starts it.
     * @param  string  $gate  The session lock to wait at.
     */
    public static function command(string $membershipId, string $day, MembershipWriter $writer, string $gate): string
    {
        return 'require "vendor/autoload.php"; '
            .'\\'.self::class.'::run('.var_export($membershipId, true).', '.var_export($day, true).', '.var_export($writer->value, true).', '.var_export($gate, true).');';
    }

    /**
     * Boot the application, wait at the gate and start the term.
     *
     * @param  string  $membershipId  The membership's public id.
     * @param  string  $day  The day to start it on, `Y-m-d`.
     * @param  string  $writer  What starts it, a value of {@see MembershipWriter}.
     * @param  string  $gate  The session lock to wait at.
     *
     * @throws \RuntimeException When the gate did not open within a minute, or the membership is not there.
     */
    public static function run(string $membershipId, string $day, string $writer, string $gate): void
    {
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(ConsoleKernel::class)->bootstrap();
        $app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::job('firstTermStart')));
        $membership = (new Membership)->newQuery()->where('public_id', $membershipId)->first() ?? throw new \RuntimeException('No such membership.');
        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->acquireForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseForSession($gate);
        $result = $app->make(FirstTermStarts::class)->start($membership, $day, MembershipWriter::from($writer));
        fwrite(STDOUT, $result instanceof Refusal ? $result->code->value : ($result ? 'started' : 'waitedNot'));
    }
}
