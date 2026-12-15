<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\PathRecordResolver;
use App\Models\Registrations\SessionWaitlistEntry;

/**
 * Resolves `sessionWaitlistEntryId` in a path to its place on a waitlist (docs/design.md SEC-10): one the
 * caller may not reach is then answered as one that names nothing.
 */
final readonly class WaitlistPathResolver implements PathRecordResolver
{
    /**
     * @param  WaitlistReader  $reader  The places.
     */
    public function __construct(private WaitlistReader $reader) {}

    /**
     * The place an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?SessionWaitlistEntry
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
