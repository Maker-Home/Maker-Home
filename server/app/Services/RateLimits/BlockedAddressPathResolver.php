<?php

declare(strict_types=1);

namespace App\Services\RateLimits;

use App\Contracts\PathRecordResolver;
use App\Models\RateLimits\BlockedAddress;
use App\Support\PublicId;

/**
 * Resolves `blockedAddressId` in a path (docs/design.md SEC-10): a block that holds, by its public id.
 * A block that has ended, like one that never was, is not found.
 */
final readonly class BlockedAddressPathResolver implements PathRecordResolver
{
    /**
     * @param  BlockedAddresses  $blocks  The blocks.
     */
    public function __construct(private BlockedAddresses $blocks) {}

    /**
     * The block an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?BlockedAddress
    {
        if (! PublicId::isWellFormed($value)) {
            return null;
        }

        return $this->blocks->find($value);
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
