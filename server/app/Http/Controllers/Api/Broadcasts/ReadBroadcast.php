<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Broadcasts;

use App\Http\Requests\Broadcasts\ReadBroadcastRequest;
use App\Http\Resources\Broadcasts\Broadcast;
use App\Models\Broadcasts\Broadcast as BroadcastRecord;
use App\Services\Broadcasts\BroadcastResources;
use App\Services\Includes\IncludeReader;
use App\Support\Api\Caller;

/**
 * Read one broadcast, whole (MSG-4): its words, its destinations, its send and what came of it.
 *
 * A caller names in `include` what to give beside it (API-25): the mailing lists it goes to, the first page of
 * listBroadcastMailingLists. The answer then carries `included`, `includable` and `includeWaiting`; without
 * `include` the broadcast alone is answered.
 */
final readonly class ReadBroadcast
{
    /**
     * @param  BroadcastResources  $resources  The answer.
     * @param  IncludeReader  $includes  Gives the includes named.
     */
    public function __construct(
        private BroadcastResources $resources,
        private IncludeReader $includes,
    ) {}

    /**
     * Read it.
     *
     * @param  ReadBroadcastRequest  $request  The includes named, and the caller.
     * @param  BroadcastRecord  $broadcastId  The broadcast the path names.
     */
    public function __invoke(ReadBroadcastRequest $request, BroadcastRecord $broadcastId): Broadcast
    {
        $caller = Caller::of($request);
        $answer = $this->resources->one($broadcastId, $caller);

        return $request->sentInclude() ? $answer->withIncluded($this->includes->read($caller, $broadcastId, $broadcastId->publicId(), $request->includes())) : $answer;
    }
}
