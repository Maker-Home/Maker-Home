<?php

declare(strict_types=1);

namespace App\Http\Requests\Roles;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\ApiRequest;
use App\Support\Contract\MinimumFields;
use Illuminate\Validation\Rule;

/**
 * The input of changing what a role may do (docs/design.md PRM-3): any of its name, its levels, which
 * are sent whole, and its permissions apart. Only what is sent is changed, and something must be.
 */
#[MinimumFields(1)]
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
        ];
    }
}
