<?php

declare(strict_types=1);

namespace App\Services\Broadcasts;

use App\Contracts\PathRecordResolver;
use App\Models\Broadcasts\Broadcast;

/**
 * Resolves `broadcastId` in a path (docs/design.md SEC-10, MSG-4, MSG-7): a broadcast by its public id, with its
 * lists known, so a holding limited to a mailing list reaches it only where every list of it is under the
 * holding's limits. Whether the caller may reach it is the permission function's, asked next.
 */
final readonly class BroadcastPathResolver implements PathRecordResolver
{
    /**
     * @param  BroadcastRepository  $broadcasts  The broadcasts.
     */
    public function __construct(private BroadcastRepository $broadcasts) {}

    /**
     * The broadcast an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?Broadcast
    {
        return $this->broadcasts->find($value);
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
