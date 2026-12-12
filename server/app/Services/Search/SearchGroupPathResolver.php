<?php

declare(strict_types=1);

namespace App\Services\Search;

use App\Contracts\PathRecordResolver;
use App\Enums\Catalogue\SearchGroup;

/**
 * Resolves `searchGroupKey` in a path (docs/design.md ADM-13): a group of search, by its key. A key the
 * catalogue does not hold is not found. A group is the same for every caller and no record.
 */
final readonly class SearchGroupPathResolver implements PathRecordResolver
{
    /**
     * The group a key names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?SearchGroup
    {
        return SearchGroup::tryFrom($value);
    }

    /**
     * None: its id is judged as a first record.
     */
    #[\Override]
    public function parentParameter(): ?string
    {
        return null;
    }
}
