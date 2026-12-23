<?php

declare(strict_types=1);

namespace Database\Fixtures;

use App\Enums\Catalogue\Area;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Support\ActedBy;
use App\Support\Permissions\RoleDefinition;
use App\Support\Refusal;

/**
 * Admins of the hardware, for browser specs, built through the production services as an operation
 * would: one who signs in with a password and an authenticator app and holds a role of their own at
 * manage in access and nothing elsewhere, as an area's steward's role does, and one whose role is at view
 * in access, who reads the hardware and changes none. The caller sets who is acting.
 */
final readonly class AdminHardwareScreensFixture
{
    /**
     * @param  SignInPagesFixture  $signIns  Makes a person who signs in with a password.
     * @param  SecondFactorPagesFixture  $secondFactors  Sets their authenticator app up.
     * @param  RoleService  $roles  Makes the admin's role.
     * @param  RoleGrantService  $grants  Gives it.
     */
    public function __construct(
        private SignInPagesFixture $signIns,
        private SecondFactorPagesFixture $secondFactors,
        private RoleService $roles,
        private RoleGrantService $grants,
    ) {}

    /**
     * An admin who keeps the hardware: a role of their own at manage in access.
     *
     * @param  string  $password  Their password, long enough for any account.
     * @return array{person: Person, address: string, role: Role, authenticatorSecret: string, recoveryCodes: list<string>}
     *
     * @throws \LogicException When the role cannot be given.
     */
    public function admin(string $password): array
    {
        return $this->holdingAccessAt(true, $password);
    }

    /**
     * An admin who only reads the hardware: a role of their own at view in access.
     *
     * @param  string  $password  Their password, long enough for any account.
     * @return array{person: Person, address: string, role: Role, authenticatorSecret: string, recoveryCodes: list<string>}
     *
     * @throws \LogicException When the role cannot be given.
     */
    public function viewer(string $password): array
    {
        return $this->holdingAccessAt(false, $password);
    }

    /**
     * A person who signs in with a password and an authenticator app, given a new role at one level in
     * access and at none in every other area.
     *
     * @param  bool  $manage  Whether the role holds every permission of access, or only those that view.
     * @param  string  $password  Their password.
     * @return array{person: Person, address: string, role: Role, authenticatorSecret: string, recoveryCodes: list<string>}
     *
     * @throws \LogicException When the role cannot be given.
     */
    private function holdingAccessAt(bool $manage, string $password): array
    {
        $signIn = $this->signIns->withPassword($password);
        $permissions = $manage ? AreaPermissions::every(Area::Access) : AreaPermissions::viewing(Area::Access);
        $role = $this->roles->create(new RoleDefinition('Hardware screens '.($manage ? 'manage' : 'view').' '.$signIn['person']->public_id, $permissions));
        if ($this->grants->grantRole($signIn['person'], $role, null, ActedBy::system()) instanceof Refusal) {
            throw new \LogicException('A new role is given to a new person.');
        }
        $app = $this->secondFactors->authenticatorFor($signIn['person']);

        return ['person' => $signIn['person'], 'address' => $signIn['address'], 'role' => $role, 'authenticatorSecret' => $app['secret'], 'recoveryCodes' => $app['recoveryCodes']];
    }
}
