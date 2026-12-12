<?php

declare(strict_types=1);

namespace App\Services\Items;

use App\Contracts\PathRecordResolver;
use App\Models\Items\ItemWaitlistEntry;

/**
 * Resolves `itemWaitlistEntryId` in a path to its entry on an item's waitlist (docs/design.md SEC-10),
 * whatever it stands at. Whether the caller may reach it is the permission function's, asked next, through
 * its person: one the caller may not reach is then answered as one that names nothing.
 */
final readonly class ItemWaitlistPathResolver implements PathRecordResolver
{
    /**
     * @param  ItemWaitlistReader  $reader  The entries.
     */
    public function __construct(private ItemWaitlistReader $reader) {}

    /**
     * The entry an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?ItemWaitlistEntry
    {
        return $this->reader->find($value);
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
