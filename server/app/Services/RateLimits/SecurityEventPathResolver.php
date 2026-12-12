<?php

declare(strict_types=1);

namespace App\Services\RateLimits;

use App\Contracts\PathRecordResolver;
use App\Support\PublicId;
use App\Support\RateLimits\SecurityEventFold;

/**
 * Resolves `securityEventId` in a path (docs/design.md SEC-10, SEC-28): the fold of security events an item
 * of the security events list names, as it is read back now. One whose counts are no longer read back,
 * like one that never was, is not found.
 */
final readonly class SecurityEventPathResolver implements PathRecordResolver
{
    /**
     * @param  SecurityAlerts  $alerts  The folds.
     */
    public function __construct(private SecurityAlerts $alerts) {}

    /**
     * The fold an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?SecurityEventFold
    {
        $id = PublicId::fromText($value);

        return $id instanceof PublicId ? $this->alerts->fold($id) : null;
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
