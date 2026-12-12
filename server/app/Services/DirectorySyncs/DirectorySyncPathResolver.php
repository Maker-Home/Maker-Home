<?php

declare(strict_types=1);

namespace App\Services\DirectorySyncs;

use App\Contracts\PathRecordResolver;
use App\Models\DirectorySyncs\DirectorySync;

/**
 * Resolves `directorySyncId` in a path (docs/design.md SEC-10, SLK-4): a directory sync by its
 * public id. Whether the caller may reach it is the permission function's, asked next.
 */
final readonly class DirectorySyncPathResolver implements PathRecordResolver
{
    /**
     * @param  DirectorySyncs  $channels  The channels.
     */
    public function __construct(private DirectorySyncs $channels) {}

    /**
     * The channel an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?DirectorySync
    {
        return $this->channels->find($value);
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
