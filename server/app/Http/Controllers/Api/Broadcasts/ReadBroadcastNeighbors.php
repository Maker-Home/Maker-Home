<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Broadcasts;

use App\Http\Requests\Broadcasts\ReadBroadcastNeighborsRequest;
use App\Http\Resources\Lists\ListNeighbor;
use App\Http\Resources\Lists\ListNeighbors;
use App\Models\Broadcasts\Broadcast;
use App\Services\Broadcasts\BroadcastRepository;

/**
 * Read where a broadcast stands in the list of broadcasts (docs/design.md ADM-1, MSG-4): the broadcasts before
 * and after it under the list's own filter, the newest first, its place and the total, so that a broadcast's
 * page can step through the list. Each neighbor is named by its name, as the list's row names it. The list is
 * worked out afresh and nothing is kept.
 *
 * The list shows every caller who may view broadcasts every broadcast, since that permission is never held
 * under a limit, so the read is read as the list is, under its permission, from the one query both call. One
 * the filter does not keep now holds its place.
 */
final readonly class ReadBroadcastNeighbors
{
    /**
     * @param  BroadcastRepository  $broadcasts  The list.
     */
    public function __construct(private BroadcastRepository $broadcasts) {}

    /**
     * The broadcast's place.
     *
     * @param  ReadBroadcastNeighborsRequest  $request  The list's filter.
     * @param  Broadcast  $broadcastId  The broadcast the path named.
     */
    public function __invoke(ReadBroadcastNeighborsRequest $request, Broadcast $broadcastId): ListNeighbors
    {
        $neighbors = $this->broadcasts->neighbors($broadcastId, $request->status());

        return ListNeighbors::of($neighbors->map(static fn (Broadcast $neighbor): ListNeighbor => new ListNeighbor($neighbor->publicId(), $neighbor->name)));
    }
}
