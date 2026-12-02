<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\DirectorySyncs;

use App\Http\Requests\DirectorySyncs\ReadDirectorySyncNeighborsRequest;
use App\Http\Resources\Lists\ListNeighbor;
use App\Http\Resources\Lists\ListNeighbors;
use App\Models\DirectorySyncs\DirectorySync;
use App\Services\DirectorySyncs\DirectorySyncs;

/**
 * Read where a directory sync stands in the list of directory syncs (docs/design.md ADM-1, SLK-4): the
 * directory syncs before and after it under the list's own filters, by the channel's name, its place and the
 * total, so that a directory sync's page can step through the list. Each neighbor is named by its channel's
 * name, as the list's row names it. The list is worked out afresh and nothing is kept.
 *
 * The list shows every caller who may view directory syncs every one, since that permission is never held
 * under a limit, so the read is read as the list is, under its permission, from the one query both call. One
 * the filters do not keep now holds its place.
 */
final readonly class ReadDirectorySyncNeighbors
{
    /**
     * @param  DirectorySyncs  $channels  The list.
     */
    public function __construct(private DirectorySyncs $channels) {}

    /**
     * The directory sync's place.
     *
     * @param  ReadDirectorySyncNeighborsRequest  $request  The list's filters.
     * @param  DirectorySync  $directorySyncId  The directory sync the path named.
     */
    public function __invoke(ReadDirectorySyncNeighborsRequest $request, DirectorySync $directorySyncId): ListNeighbors
    {
        $neighbors = $this->channels->neighbors($directorySyncId, $request->set(), $request->recordId());

        return ListNeighbors::of($neighbors->map(static fn (DirectorySync $neighbor): ListNeighbor => new ListNeighbor($neighbor->publicId(), $neighbor->channel_name)));
    }
}
