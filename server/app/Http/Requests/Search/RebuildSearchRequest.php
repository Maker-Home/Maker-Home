<?php

declare(strict_types=1);

namespace App\Http\Requests\Search;

use App\Enums\Catalogue\SearchGroup;
use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use Illuminate\Validation\Rule;

/**
 * The input of ordering the search copy rebuilt (ADM-15): one group, or nothing for every
 * group.
 */
#[Example(['group' => 'people'])]
#[Describes('The group to rebuild, by its key. Left out for every group.', field: 'group')]
final class RebuildSearchRequest extends ApiRequest
{
    /**
     * The field.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'group' => ['sometimes', 'string', Rule::enum(SearchGroup::class)],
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
