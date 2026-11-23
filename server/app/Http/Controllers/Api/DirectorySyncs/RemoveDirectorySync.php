<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\DirectorySyncs;

use App\Models\DirectorySyncs\DirectorySync;
use App\Services\DirectorySyncs\DirectorySyncs;

/**
 * Stop a directory sync (docs/design.md SLK-4): an admin presses Stop syncing on the Directory sync page. The
 * channel and the people in it stay at the chat service, and nobody is added or removed any more.
 */
final readonly class RemoveDirectorySync
{
    /**
     * @param  DirectorySyncs  $channels  The channels.
     */
    public function __construct(private DirectorySyncs $channels) {}

    /**
     * Delete it.
     *
     * @param  DirectorySync  $directorySyncId  The channel the path named.
     */
    public function __invoke(DirectorySync $directorySyncId): null
    {
        $this->channels->delete($directorySyncId);

        return null;
    }
}
