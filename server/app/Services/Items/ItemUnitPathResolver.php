<?php

declare(strict_types=1);

namespace App\Services\Items;

use App\Contracts\PathRecordResolver;
use App\Models\Items\ItemUnit;

/**
 * Resolves `itemUnitId` in a path (docs/design.md SEC-10): a unit of an extra item, by its public
 * id, retired or not. Whether the caller may reach it is the permission function's, asked next.
 */
final readonly class ItemUnitPathResolver implements PathRecordResolver
{
    /**
     * @param  ItemUnits  $units  The units.
     */
    public function __construct(private ItemUnits $units) {}

    /**
     * The unit an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?ItemUnit
    {
        return $this->units->find($value);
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
