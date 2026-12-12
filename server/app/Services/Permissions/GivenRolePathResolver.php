<?php

declare(strict_types=1);

namespace App\Services\Permissions;

use App\Contracts\PathRecordResolver;
use App\Models\People\Person;
use App\Models\Permissions\RoleGrant;

/**
 * Resolves `givenRoleId` in a path (docs/design.md SEC-10): a holding that counts now, of the person the
 * path named before it. A holding that has ended, one of another person, and one that never was are
 * all not found.
 */
final readonly class GivenRolePathResolver implements PathRecordResolver
{
    /**
     * @param  RoleGrantService  $grants  The holdings.
     */
    public function __construct(private RoleGrantService $grants) {}

    /**
     * The holding an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  The person, under `personId`.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?RoleGrant
    {
        $person = $resolvedBefore['personId'] ?? null;

        return $person instanceof Person ? $this->grants->findCurrent($person, $value) : null;
    }

    /**
     * The record it is a part of: it narrows to the `personId` before it, and answers another's as none.
     */
    #[\Override]
    public function parentParameter(): string
    {
        return 'personId';
    }
}
