<?php

declare(strict_types=1);

namespace App\Http\Requests\Roles;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\MinimumFields;
use App\Support\Contract\NamedInput;
use Illuminate\Validation\Rule;

/**
 * The input of changing what a role may do (docs/design.md PRM-3): any of its name, its levels, which
 * are sent whole, and its permissions apart. Only what is sent is changed, and something must be.
 */
#[MinimumFields(1)]
#[Describes('Only the properties sent are changed.')]
#[NamedInput('levels', 'roleLevelsInput')]
#[Describes('The permissions that stand apart from the levels that the role carries by name. A permission that sits at a level is refused here: a role holds it by its level.', field: 'permissionsApart', checkedBeyondRules: true)]
#[Describes('The ids of the certifications the role needs, set whole: a holding of the role counts only while each counts for its holder. A role that carries the global admin permission keeps working past a lapse. A certification deleted or never made is refused.', field: 'needsCertifications')]
final class ChangeRoleRequest extends ApiRequest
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
            'name' => ['sometimes', 'string', 'min:1', 'max:100'],
            'levels' => ['sometimes', 'array', 'min:1'],
            ...self::levelRules('required_with:levels'),
            'permissionsApart' => ['sometimes', 'list', 'max:100'],
            'permissionsApart.*' => [Rule::enum(Permission::class)],
            ...self::needsRules('sometimes'),
        ];
    }
}
