<?php

declare(strict_types=1);

namespace App\Http\Requests\Roles;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\NamedInput;
use App\Support\Permissions\RoleDefinition;
use Illuminate\Validation\Rule;

/**
 * The input of creating a role (docs/design.md PRM-3): its name, its level in every area, and the
 * permissions apart it carries.
 */
#[NamedInput('levels', 'roleLevelsInput')]
#[Describes('The permissions that stand apart from the levels that the role carries by name. A permission that sits at a level is refused here: a role holds it by its level.', field: 'permissionsApart', checkedBeyondRules: true)]
#[Describes('The ids of the certifications the role needs, set whole: a holding of the role counts only while each counts for its holder. A role that carries the global admin permission keeps working past a lapse. A certification deleted or never made is refused.', field: 'needsCertifications')]
#[Example(['name' => 'Role A', 'levels' => ['members' => 'manage', 'money' => 'edit', 'events' => 'view', 'certifications' => 'view', 'access' => 'view', 'messages' => 'edit', 'reports' => 'view', 'system' => 'none'], 'permissionsApart' => ['members.signInAddress.changeForAnother']])]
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
            'levels' => ['required', 'array'],
            ...self::levelRules('required'),
            'permissionsApart' => ['present', 'list', 'max:100'],
            'permissionsApart.*' => [Rule::enum(Permission::class)],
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
        $levels = $this->levels();
        $apart = $this->permissionsApart();
        if ($name === null || $levels === null || $apart === null) {
            throw new \LogicException('A role is read once the input has been checked.');
        }

        return new RoleDefinition($name, $levels, $apart);
    }
}
