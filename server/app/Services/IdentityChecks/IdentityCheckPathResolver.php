<?php

declare(strict_types=1);

namespace App\Services\IdentityChecks;

use App\Contracts\PathRecordResolver;
use App\Models\IdentityChecks\IdentityCheck;

/**
 * Resolves `identityCheckId` in a path (docs/design.md SEC-10, MEM-18): an identity check, by its public
 * id. Whether the caller may reach it, as the person whose document it was or by a role, is the
 * permission function's, asked next.
 */
final readonly class IdentityCheckPathResolver implements PathRecordResolver
{
    /**
     * The check an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?IdentityCheck
    {
        return preg_match('/^[0-9A-Za-z]{22}$/', $value) === 1 ? IdentityCheck::query()->where('public_id', $value)->first() : null;
    }
}
