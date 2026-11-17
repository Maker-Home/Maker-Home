<?php

declare(strict_types=1);

namespace App\Services\Services;

use App\Contracts\PathRecordResolver;
use App\Models\Services\ServiceWaitlistEntry;

/**
 * Resolves `serviceWaitlistEntryId` in a path to its entry on a service's waitlist (docs/design.md SEC-10),
 * whatever it stands at. Whether the caller may reach it is the permission function's, asked next, through
 * its person: one the caller may not reach is then answered as one that names nothing.
 */
final readonly class ServiceWaitlistPathResolver implements PathRecordResolver
{
    /**
     * @param  ServiceWaitlistReader  $reader  The entries.
     */
    public function __construct(private ServiceWaitlistReader $reader) {}

    /**
     * The entry an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?ServiceWaitlistEntry
    {
        return $this->reader->find($value);
    }
}
