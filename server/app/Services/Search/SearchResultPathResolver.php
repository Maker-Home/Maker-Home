<?php

declare(strict_types=1);

namespace App\Services\Search;

use App\Contracts\PathRecordResolver;
use App\Support\PublicId;
use App\Support\Refusal;
use App\Support\Search\SearchResultId;

/**
 * Resolves `resultId` in a path (docs/design.md ADM-1, ADM-14): the public id of a record a search found,
 * which the group named before it in the path reads. A result is no record of the search part's own, so
 * the path gives only its id: the operation reads the record through the group's source, for its caller,
 * and answers not found where the caller may not be given it. An id not of the shape of a public id is
 * not found.
 */
final readonly class SearchResultPathResolver implements PathRecordResolver
{
    /**
     * The result's id a path segment holds.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  The group of search before it.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?SearchResultId
    {
        $id = PublicId::fromText($value);

        return $id instanceof Refusal ? null : new SearchResultId($id);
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
