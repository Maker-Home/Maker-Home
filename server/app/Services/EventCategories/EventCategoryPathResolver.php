<?php

declare(strict_types=1);

namespace App\Services\EventCategories;

use App\Contracts\PathRecordResolver;
use App\Models\EventCategories\EventCategory;

/**
 * Resolves `eventCategoryId` in a path (docs/design.md SEC-10, EVT-29): a category of event by its public
 * id, retired or not, since a retired category is still renamed and retiring it again answers as the
 * first time did. Whether the caller may reach it is the permission function's, asked next.
 */
final readonly class EventCategoryPathResolver implements PathRecordResolver
{
    /**
     * @param  EventCategories  $categories  The categories.
     */
    public function __construct(private EventCategories $categories) {}

    /**
     * The category an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?EventCategory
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
