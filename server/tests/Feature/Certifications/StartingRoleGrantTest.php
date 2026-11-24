<?php

declare(strict_types=1);

namespace Tests\Feature\Certifications;

use App\Enums\IdentityChecks\IdentityDocumentType;
use App\Models\Certifications\CertificationHolding;
use App\Models\IdentityChecks\IdentityCheck;
use App\Models\People\Person;
use App\Models\Permissions\RoleGrant;
use App\Services\IdentityChecks\IdentityChecks;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Support\ActedBy;
use App\Support\Permissions\RoleDefinition;
use App\Support\Permissions\StartingRoles;

/**
 * Who of the starting roles grants a certification by hand (docs/design.md PRM-3, MEM-22, CERT-4,
 * CERT-15, SEC-59): a holder of the membership role grants one behind a recent reauthentication, and is
 * refused without one; one that requires an ID check is still refused for a person whose check is not on
 * record; and a holder of the employee's role is refused the grant. Each holder is given a role made as
 * the starting table defines it, so the run's own starting roles are left as they are.
 */
final class StartingRoleGrantTest extends CertificationsTestCase
{
    public function test_a_membership_holder_grants_behind_a_recent_reauthentication_and_is_refused_without_one(): void
    {
        $id = $this->certification($this->keeper()['headers']);
        $holder = $this->holderOf(StartingRoles::MEMBERSHIP);
        $person = $this->people->person();
        $this->reauthentications->given = false;
        $this->grant($holder['headers'], $person, $id)->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->assertSame(0, $this->stored(CertificationHolding::class)->where('person_id', $person->id)->count());
        $this->reauthentications->given = true;

        $this->grant($holder['headers'], $person, $id)->assertStatus(200)->assertJsonPath('certification.id', $id)->assertJsonPath('lastGrant.grantedBy.id', $holder['person']->public_id);
    }

    public function test_a_membership_holder_is_refused_a_certification_whose_requirements_a_person_does_not_meet(): void
    {
        $keeper = $this->keeper();
        $id = $this->certification($keeper['headers'], ['requirements' => [['type' => 'identityCheck']]]);
        $holder = $this->holderOf(StartingRoles::MEMBERSHIP);
        $person = $this->people->person();

        $this->grant($holder['headers'], $person, $id)->assertStatus(422)->assertJsonPath('error.code', 'requirementsNotMet');

        $this->assertSame(0, $this->stored(CertificationHolding::class)->where('person_id', $person->id)->count(), 'Nothing is granted.');
        $this->assertInstanceOf(IdentityCheck::class, $this->app->make(IdentityChecks::class)->record($person, IdentityDocumentType::DrivingLicense, ActedBy::person($keeper['person'])));
        $this->grant($holder['headers'], $person, $id)->assertStatus(200);
    }

    public function test_an_employee_holder_is_refused_the_grant(): void
    {
        $id = $this->certification($this->keeper()['headers']);
        $holder = $this->holderOf('Employee');
        $person = $this->people->person();

        $this->grant($holder['headers'], $person, $id)->assertStatus(403)->assertJsonPath('error.permission', 'certifications.certificationHolding.create');

        $this->assertSame(0, $this->stored(CertificationHolding::class)->where('person_id', $person->id)->count());
    }

    /**
     * A person signed in who holds a role made as the starting table defines one.
     *
     * @param  string  $name  The starting role's name.
     * @return array{person: Person, headers: array<string, string>}
     */
    private function holderOf(string $name): array
    {
        $definition = null;
        foreach (StartingRoles::all() as $role) {
            if ($role->name === $name) {
                $definition = $role;
            }
        }
        $this->assertInstanceOf(RoleDefinition::class, $definition, $name);
        $signedIn = $this->callers->admin();
        $role = $this->app->make(RoleService::class)->create(new RoleDefinition($name.' '.$this->ids->next()->value, $definition->levels, $definition->permissionsApart));
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->give($signedIn['person'], $role, null, ActedBy::system()));

        return ['person' => $signedIn['person'], 'headers' => $signedIn['headers']];
    }
}
