<?php

declare(strict_types=1);

namespace App\Support\HardwareReleases;

use App\Contracts\ReadByOperationInPath;
use App\Http\Middleware\CheckRecordPermission;

/**
 * A release's version as a path names it (docs/design.md HW-15): numbers with dots, as
 * {@see ReleaseVersion::numbered()} holds it, kept exactly as sent. It names no record by itself: an upload
 * puts a release at it, and a piece's own read finds through it the release it is ordered to run, which
 * the operation's own code answers as not found where the order does not stand. So the step for the
 * records of a path does not ask the permission function about it ({@see CheckRecordPermission}).
 */
final readonly class ReleaseVersionInPath implements ReadByOperationInPath
{
    /**
     * @param  string  $version  The version, numbered, as sent.
     *
     * @throws \InvalidArgumentException When it is not numbered.
     */
    public function __construct(public string $version)
    {
        if (! ReleaseVersion::numbered($version)) {
            throw new \InvalidArgumentException('A release\'s version in a path is numbered.');
        }
    }
}
