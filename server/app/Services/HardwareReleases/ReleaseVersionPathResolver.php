<?php

declare(strict_types=1);

namespace App\Services\HardwareReleases;

use App\Contracts\PathRecordResolver;
use App\Support\HardwareReleases\ReleaseVersion;
use App\Support\HardwareReleases\ReleaseVersionInPath;

/**
 * Resolves `releaseVersion` in a path (docs/design.md HW-15): a release's version, numbers with dots, which
 * need not name a release yet, since an upload puts one there. One that is not numbered is not found.
 */
final readonly class ReleaseVersionPathResolver implements PathRecordResolver
{
    /**
     * The version a segment holds.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Not read.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?ReleaseVersionInPath
    {
        return ReleaseVersion::numbered($value) ? new ReleaseVersionInPath($value) : null;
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
