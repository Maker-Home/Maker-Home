<?php

declare(strict_types=1);

namespace App\Services\HardwareReleases;

use App\Contracts\PathRecordResolver;
use App\Models\HardwareReleases\HardwareRelease;
use App\Support\PublicId;

/**
 * Resolves `hardwareReleaseId` in a path (docs/design.md HW-15): a release by its public id. An id that
 * names no release, or is of the wrong shape, is not found.
 */
final readonly class HardwareReleasePathResolver implements PathRecordResolver
{
    /**
     * @param  HardwareReleases  $releases  The releases.
     */
    public function __construct(private HardwareReleases $releases) {}

    /**
     * The release an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?HardwareRelease
    {
        return PublicId::isWellFormed($value) ? $this->releases->find($value) : null;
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
