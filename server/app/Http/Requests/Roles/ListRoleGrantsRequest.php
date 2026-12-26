<?php

declare(strict_types=1);

namespace App\Http\Requests\Roles;

use App\Enums\Permissions\RoleGrantState;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Api\InputIdNames;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use Illuminate\Validation\Rule;

/**
 * The input of listing every holding of a role: only one role's, if wanted, those that count or those a
 * certification their role needs stops, and the page.
 */
#[Describes('Only holdings of this role.', field: 'roleId')]
#[Describes('Only holdings in date that count now, `counting`, the default, or those a certification their role needs stops, `stopped`. A role that carries the global admin permission always counts.', field: 'state')]
#[Filter('roleId', reads: 'role')]
#[Filter('state')]
final class ListRoleGrantsRequest extends ApiRequest
{
    use PagedRequest;

    /**
     * The filter, and the paging fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'roleId' => ['sometimes', 'string', 'regex:'.InputIdNames::ID_PATTERN],
            'state' => ['sometimes', Rule::enum(RoleGrantState::class)],
            ...$this->pageRules(),
        ];
    }

    /**
     * The holdings asked for: those that count, unless the stopped ones are asked.
     */
    public function state(): RoleGrantState
    {
        $status = $this->validated('state');

        return is_string($status) ? RoleGrantState::from($status) : RoleGrantState::Counting;
    }

    /**
     * The role asked for; null for every role.
     */
    public function roleId(): ?string
    {
        $id = $this->validated('roleId');

        return is_string($id) ? $id : null;
    }
}
