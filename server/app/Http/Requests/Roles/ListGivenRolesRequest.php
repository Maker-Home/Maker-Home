<?php

declare(strict_types=1);

namespace App\Http\Requests\Roles;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;

/**
 * The input of listing every holding of a role: only one role's, if wanted, and the page.
 */
#[Describes('Only holdings of this role.', field: 'roleId')]
#[Filter('roleId', reads: 'role')]
final class ListGivenRolesRequest extends ApiRequest
{
    use PagedRequest;

    /**
     * The filter, and the paging fields.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'roleId' => ['sometimes', 'string', 'regex:/^[A-Za-z0-9]{22,64}$/'],
            ...$this->pageRules(),
        ];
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
