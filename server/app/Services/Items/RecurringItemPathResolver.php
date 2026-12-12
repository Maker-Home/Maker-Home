<?php

declare(strict_types=1);

namespace App\Services\Items;

use App\Contracts\PathRecordResolver;
use App\Models\Items\RecurringItem;

/**
 * Resolves `recurringItemId` in a path (docs/design.md SEC-10): a holding of an extra item, by its
 * public id, whatever it stands at. Whether the caller may reach it is the permission function's, asked
 * next, through its holder.
 */
final readonly class RecurringItemPathResolver implements PathRecordResolver
{
    /**
     * @param  RecurringItemReader  $holdings  The holdings.
     */
    public function __construct(private RecurringItemReader $holdings) {}

    /**
     * The holding an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?RecurringItem
    {
        return $this->holdings->find($value);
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
