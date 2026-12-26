<?php

declare(strict_types=1);

namespace App\Http\Requests\Roles;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Permissions\RoleDefinition;

/**
 * The input of creating a role (PRM-1, PRM-3): its name, and the permissions it holds.
 */
#[Describes('The permissions the role holds, the whole list, each for every record. A permission that is built in, which only a relationship or good standing gives, is refused. A role that holds the global admin permission lists beside it only the two marks of a frontend\'s key.', field: 'permissions', checkedBeyondRules: true)]
#[Describes('The ids of the certifications the role needs, set whole: a holding of the role counts only while each counts for its holder. A role that carries the global admin permission keeps working past a lapse. A certification deleted or never made is refused.', field: 'needsCertifications')]
#[Example(['name' => 'Role A', 'permissions' => ['members.person.view', 'members.person.edit', 'members.person.changeSignInAddress']])]
#[Describes('What people call the role.', field: 'name')]
final class CreateRoleRequest extends ApiRequest
{
    use ReadsRole;

    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'min:1', 'max:100'],
            ...self::permissionRules('present'),
            ...self::needsRules('sometimes'),
        ];
    }

    /**
     * The role as sent.
     *
     * @throws \LogicException When it is asked for before the input was checked.
     */
    public function definition(): RoleDefinition
    {
        $name = $this->name();
        $permissions = $this->permissions();
        if ($name === null || $permissions === null) {
            throw new \LogicException('A role is read once the input has been checked.');
        }

        return new RoleDefinition($name, $permissions);
    }
}
