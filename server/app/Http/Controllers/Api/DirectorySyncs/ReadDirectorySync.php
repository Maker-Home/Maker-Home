<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\DirectorySyncs;

use App\Http\Resources\DirectorySyncs\DirectorySync;
use App\Models\DirectorySyncs\DirectorySync as DirectorySyncRecord;
use App\Services\DirectorySyncs\DirectorySyncResources;

/**
 * Read a directory sync (docs/design.md SLK-4): the channel at its chat plugin, the set of people it
 * follows, whether leaving the set removes a person, and how its last run went. A page that shows one
 * channel reads it when it opens.
 */
final readonly class ReadDirectorySync
{
    /**
     * @param  DirectorySyncResources  $resources  The answer.
     */
    public function __construct(private DirectorySyncResources $resources) {}

    /**
     * The channel.
     *
     * @param  DirectorySyncRecord  $directorySyncId  The channel the path named.
     */
    public function __invoke(DirectorySyncRecord $directorySyncId): DirectorySync
    {
        return $this->resources->one($directorySyncId);
    }
}
