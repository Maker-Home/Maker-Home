<?php

declare(strict_types=1);

namespace App\Services\Categories;

use App\Contracts\PathRecordResolver;
use App\Models\Categories\Category;

/**
 * Resolves `categoryId` in a path (docs/design.md SEC-10, EVT-29): a category of session by its public
 * id, retired or not, since a retired category is still renamed and retiring it again answers as the
 * first time did. Whether the caller may reach it is the permission function's, asked next.
 */
final readonly class CategoryPathResolver implements PathRecordResolver
{
    /**
     * @param  Categories  $categories  The categories.
     */
    public function __construct(private Categories $categories) {}

    /**
     * The category an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?Category
    {
        return $this->categories->record($value);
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
