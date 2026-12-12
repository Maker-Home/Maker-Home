<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\DirectorySyncs;

use App\Http\Requests\DirectorySyncs\ChangeDirectorySyncRequest;
use App\Http\Resources\DirectorySyncs\DirectorySync;
use App\Models\DirectorySyncs\DirectorySync as DirectorySyncRecord;
use App\Services\DirectorySyncs\DirectorySyncResources;
use App\Services\DirectorySyncs\DirectorySyncs;
use App\Support\Refusal;

/**
 * Change the set of people a directory sync follows (docs/design.md SLK-4): an admin presses Save on the
 * directory sync's page. The channel stays; another channel is another directory sync. The next run, within
 * ten minutes, adds the new set's people and, where the set removes people, removes and tells those in the
 * channel who are not in it, so it asks a recent reauthentication. It answers the directory sync as reading it
 * does, whether it removes people worked out for the new set.
 */
final readonly class ChangeDirectorySync
{
    /**
     * @param  DirectorySyncs  $channels  The channels.
     * @param  DirectorySyncResources  $resources  The answer.
     */
    public function __construct(
        private DirectorySyncs $channels,
        private DirectorySyncResources $resources,
    ) {}

    /**
     * Change it.
     *
     * @param  ChangeDirectorySyncRequest  $request  The set of people.
     * @param  DirectorySyncRecord  $directorySyncId  The directory sync the path named.
     * @return DirectorySync|Refusal A refusal with code `unknownReference` naming `peopleSet` for a set, or a
     *                               record it names, that cannot be chosen.
     */
    public function __invoke(ChangeDirectorySyncRequest $request, DirectorySyncRecord $directorySyncId): DirectorySync|Refusal
    {
        $channel = $this->channels->change($directorySyncId, $request->peopleSet());

        return $channel instanceof Refusal ? $channel : $this->resources->one($channel);
    }
}
