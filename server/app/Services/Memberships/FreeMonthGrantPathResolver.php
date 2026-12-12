<?php

declare(strict_types=1);

namespace App\Services\Memberships;

use App\Contracts\PathRecordResolver;
use App\Models\Memberships\FreeMonthGrant;

/**
 * Resolves `freeMonthGrantId` in a path (docs/design.md SEC-10, PAY-73): a grant of free months, by its
 * public id. Whether the caller may reach it is the permission function's, asked next.
 */
final readonly class FreeMonthGrantPathResolver implements PathRecordResolver
{
    /**
     * The grant an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  The records before it, which do not narrow one.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?FreeMonthGrant
    {
        return FreeMonthGrant::query()->where('public_id', $value)->first();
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
