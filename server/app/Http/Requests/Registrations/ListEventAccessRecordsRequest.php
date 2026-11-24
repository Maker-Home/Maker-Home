<?php

declare(strict_types=1);

namespace App\Http\Requests\Registrations;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use App\Support\Contract\QueryBoolean;
use App\Support\Contract\ShownWith;

/**
 * The input of listing an event's access record (docs/design.md EVT-37): only the checks that allowed, or
 * only those that refused, if wanted, and the page.
 */
#[Describes('Only the checks that allowed, or only those that refused. It asks the permission to view people for everyone, since a check of a person whose name the caller may not see is left out.', field: 'allowed')]
#[Filter('allowed', shownWith: new ShownWith(Permission::MembersPersonView))]
final class ListEventAccessRecordsRequest extends ApiRequest
{
    use PagedRequest;

    /**
     * The filter, then the page.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'allowed' => ['sometimes', new QueryBoolean],
            ...$this->pageRules(),
        ];
    }

    /**
     * Only checks that allowed, only those that refused, or null for both.
     */
    public function allowed(): ?bool
    {
        $value = $this->validated('allowed');

        return match (true) {
            $value === true || $value === 'true' => true,
            $value === false || $value === 'false' => false,
            default => null,
        };
    }
}
