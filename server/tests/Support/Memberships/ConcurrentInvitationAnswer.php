<?php

declare(strict_types=1);

namespace Tests\Support\Memberships;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Enums\Memberships\MembershipInvitationResponse;
use App\Models\Memberships\MembershipInvitation;
use App\Services\Memberships\MembershipInvitations;
use App\Support\Refusal;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Application;
use Tests\Support\FakeActorContext;

/**
 * A process of its own that accepts an invitation to take a place on a plan at the same moment as another, as
 * two presses at once do, for the tests of things sent together (docs/design.md MEM-2, D271): several run
 * together against the run's database, each booting the application afresh, so their writes truly meet. Started
 * as `php -r` with the run's environment; once booted it says `ready` on a line of its own and waits at the gate,
 * a session lock the test holds, then accepts and prints `accepted`, or the refusal's code. An exception is left
 * to end the process with its message, which the test reads as a failure.
 */
final class ConcurrentInvitationAnswer
{
    /**
     * The `php -r` code that starts one.
     *
     * @param  string  $invitationId  The invitation's public id.
     * @param  string  $dateOfBirth  The date of birth given, `Y-m-d`.
     * @param  string  $gate  The session lock to wait at.
     */
    public static function command(string $invitationId, string $dateOfBirth, string $gate): string
    {
        return 'require "vendor/autoload.php"; '
            .'\\'.self::class.'::run('.implode(', ', array_map(static fn (string $value): string => var_export($value, true), [$invitationId, $dateOfBirth, $gate])).');';
    }

    /**
     * Boot the application, wait at the gate and accept.
     *
     * @param  string  $invitationId  The invitation's public id.
     * @param  string  $dateOfBirth  The date of birth given.
     * @param  string  $gate  The session lock to wait at.
     *
     * @throws \RuntimeException When the gate did not open within a minute, or the id names nothing.
     */
    public static function run(string $invitationId, string $dateOfBirth, string $gate): void
    {
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(ConsoleKernel::class)->bootstrap();
        $app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::person()));
        $invitation = (new MembershipInvitation)->newQuery()->where('public_id', $invitationId)->first() ?? throw new \RuntimeException('No such invitation.');
        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->takeForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseSession($gate);
        $answer = $app->make(MembershipInvitations::class)->respond($invitation, MembershipInvitationResponse::Accepted, $dateOfBirth);
        fwrite(STDOUT, $answer instanceof Refusal ? $answer->code->value : 'accepted');
    }
}
