<?php

declare(strict_types=1);

namespace App\Console\Commands\Dev;

use App\Contracts\SignIn\SignInSessionRepository;
use App\Services\SignInPages\SignInAccounts;
use App\Support\Database\RuntimeEnvironment;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * `mh dev lapse-role-powers <address>`: lapses the role powers of a signed-in person in every live
 * browser's sign-in session of theirs, now, as though the time since their second factor was last proven
 * there had run out (docs/design.md SEC-21, R127). Their next call that only a role allows is refused as
 * `secondFactorNeeded`, and giving the second factor again at `/signIn/secondFactor/again` brings the
 * powers back, so the round trip can be walked on a developer's machine or in the browser stage without
 * waiting out the timers.
 *
 * The person is named by the address they sign in with. It goes through the sign-in sessions' own
 * service ({@see SignInSessionRepository::expireRolePowers()}) and changes a working stamp only: no record, no
 * audit entry, no sign-in session ended. It is refused in production, where nothing but time lapses a
 * role's powers.
 *
 *     mh dev lapse-role-powers admin@example.org
 */
#[Signature('mh:dev:lapse-role-powers
    {address : The address the person signs in with}')]
#[Description('Lapse a signed-in person\'s role powers now, as though the time since their second factor expired. Refused in production')]
final class LapseRolePowersCommand extends Command
{
    /**
     * Lapse the person's role powers.
     *
     * @param  RuntimeEnvironment  $environment  Where this runs: a developer's machine or a test run only.
     * @param  SignInAccounts  $accounts  Finds the person the address names.
     * @param  SignInSessionRepository  $sessions  Lapses the powers in their sessions.
     */
    public function handle(RuntimeEnvironment $environment, SignInAccounts $accounts, SignInSessionRepository $sessions): int
    {
        if (! $environment->isDevelopment()) {
            $this->error("mh dev lapse-role-powers is refused outside a developer's machine and the tests ({$environment->name->value}). Nothing was changed.");

            return self::FAILURE;
        }
        $person = $accounts->byAddress($this->argument('address'));
        if ($person === null) {
            $this->error('Nobody signs in with that address. Nothing was changed.');

            return self::FAILURE;
        }
        $lapsed = $sessions->expireRolePowers($person);
        $this->info("Lapsed the role powers in {$lapsed} live sign-in session".($lapsed === 1 ? '' : 's').'.');

        return self::SUCCESS;
    }
}
