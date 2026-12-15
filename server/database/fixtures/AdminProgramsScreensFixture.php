<?php

declare(strict_types=1);

namespace Database\Fixtures;

use App\Enums\Catalogue\Area;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Models\Programs\Program;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Support\ActedBy;
use App\Support\Permissions\RoleDefinition;
use App\Support\Refusal;

/**
 * What the browser specs of the admin screens for programs build with (docs/codingStandards.md, Browser
 * tests), through the production services as an operation would: an admin who signs in with a password
 * and an authenticator app and holds a role of their own that manages events, and so programs; one whose
 * role only views events, and so sees programs and changes none; and today's two shapes of program, under
 * placeholder names with a random tail ({@see ProgramFixture}): a class for members with a member's price
 * alone and a few seats, and a class with two prices and a materials fee.
 *
 * The caller sets who is acting, as with {@see PersonFixture}.
 */
final readonly class AdminProgramsScreensFixture
{
    /**
     * @param  SignInPagesFixture  $signIns  Makes a person who signs in with a password.
     * @param  SecondFactorPagesFixture  $secondFactors  Sets their authenticator app up.
     * @param  RoleService  $roles  Makes each admin's role.
     * @param  RoleGrantService  $grants  Gives it.
     * @param  ProgramFixture  $programs  Makes the programs.
     */
    public function __construct(
        private SignInPagesFixture $signIns,
        private SecondFactorPagesFixture $secondFactors,
        private RoleService $roles,
        private RoleGrantService $grants,
        private ProgramFixture $programs,
    ) {}

    /**
     * An admin who manages sessions, programs among them, and nothing else. The app's secret and the recovery
     * codes are answered so a spec can give the second factor.
     *
     * @param  string  $password  Their password, long enough for any account.
     * @return array{person: Person, address: string, role: Role, authenticatorSecret: string, recoveryCodes: list<string>}
     */
    public function admin(string $password): array
    {
        return $this->withEvents($password, true);
    }

    /**
     * An admin who views sessions, programs among them, and may change none.
     *
     * @param  string  $password  Their password, long enough for any account.
     * @return array{person: Person, address: string, role: Role, authenticatorSecret: string, recoveryCodes: list<string>}
     */
    public function viewer(string $password): array
    {
        return $this->withEvents($password, false);
    }

    /**
     * A class for members: a member's price alone, free, and a few seats.
     */
    public function forMembers(): Program
    {
        return $this->programs->forMembers(4);
    }

    /**
     * A class with a member's price, a nonmember's price and a materials fee.
     */
    public function withTwoPrices(): Program
    {
        return $this->programs->withTwoPrices();
    }

    /**
     * A person who signs in with a password and an authenticator app, holding a role of their own at the
     * level given in sessions and at none elsewhere.
     *
     * @param  string  $password  Their password.
     * @param  bool  $manage  Whether they hold every permission of sessions, or only those that view.
     * @return array{person: Person, address: string, role: Role, authenticatorSecret: string, recoveryCodes: list<string>}
     *
     * @throws \LogicException When the role cannot be given, which only a broken install can cause.
     */
    private function withEvents(string $password, bool $manage): array
    {
        $signIn = $this->signIns->withPassword($password);
        $role = $this->roles->create(new RoleDefinition('Program screens '.$signIn['person']->public_id, $manage ? AreaPermissions::every(Area::Events) : AreaPermissions::viewing(Area::Events)));
        if ($this->grants->grantRole($signIn['person'], $role, null, ActedBy::system()) instanceof Refusal) {
            throw new \LogicException('A new role is given to a new person.');
        }
        $app = $this->secondFactors->authenticatorFor($signIn['person']);

        return ['person' => $signIn['person'], 'address' => $signIn['address'], 'role' => $role, 'authenticatorSecret' => $app['secret'], 'recoveryCodes' => $app['recoveryCodes']];
    }
}
