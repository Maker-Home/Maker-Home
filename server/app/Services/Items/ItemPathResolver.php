<?php

declare(strict_types=1);

namespace App\Services\Items;

use App\Contracts\PathRecordResolver;
use App\Models\Items\Item;

/**
 * Resolves `itemId` in a path (docs/design.md SEC-10): an extra item, by its public id. Whether the
 * caller may reach it is the permission function's, asked next.
 */
final readonly class ItemPathResolver implements PathRecordResolver
{
    /**
     * @param  Items  $items  The items.
     */
    public function __construct(private Items $items) {}

    /**
     * The item an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?Item
    {
        return $this->items->find($value);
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
