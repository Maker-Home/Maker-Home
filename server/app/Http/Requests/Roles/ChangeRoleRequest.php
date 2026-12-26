<?php

declare(strict_types=1);

namespace App\Http\Requests\Roles;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\MinimumFields;

/**
 * The input of changing what a role may do (PRM-1, PRM-3): any of its name and its
 * permissions, which are sent whole. Only what is sent is changed, and something must be.
 */
#[Example(['name' => 'Shop steward', 'permissions' => ['access.tool.view', 'access.tool.edit'], 'needsCertifications' => ['Fy7nG3wR']])]
#[MinimumFields(1)]
#[Describes('Only the properties sent are changed.')]
#[Describes('The permissions the role holds, the whole list, each for every record. A permission that is built in, which only a relationship or good standing gives, is refused. A role that holds the global admin permission lists beside it only the two marks of a frontend\'s key.', field: 'permissions', checkedBeyondRules: true)]
#[Describes('The ids of the certifications the role needs, set whole: a holding of the role counts only while each counts for its holder. A role that carries the global admin permission keeps working past a lapse. A certification deleted or never made is refused.', field: 'needsCertifications')]
#[Describes('What people call the role.', field: 'name')]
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
            ...self::permissionRules('sometimes'),
            ...self::needsRules('sometimes'),
        ];
    }
}
