<?php

declare(strict_types=1);

namespace App\Http\Requests\Search;

use App\Enums\Catalogue\SearchGroup;
use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;

/**
 * The input of ordering the search copy rebuilt (docs/design.md R602): one group, or nothing for every
 * group.
 */
#[Describes('The group to rebuild, by its key. Left out for every group.', field: 'group')]
final class StartSearchRebuildRequest extends ApiRequest
{
    /**
     * The field.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'group' => ['sometimes', 'string', 'in:'.implode(',', array_map(static fn (SearchGroup $group): string => $group->value, SearchGroup::cases()))],
        ];
    }

    /**
     * The group asked for; null for every group.
     */
    public function group(): ?SearchGroup
    {
        $group = $this->validated('group');

        return is_string($group) ? SearchGroup::tryFrom($group) : null;
    }
}
