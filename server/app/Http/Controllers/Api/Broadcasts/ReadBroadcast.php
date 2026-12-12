<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Broadcasts;

use App\Http\Resources\Broadcasts\Broadcast;
use App\Models\Broadcasts\Broadcast as BroadcastRecord;
use App\Services\Broadcasts\BroadcastResources;
use App\Support\Api\Caller;
use Illuminate\Http\Request;

/**
 * Read one broadcast, whole (docs/design.md MSG-4): its page draws its words, its lists, its shared places, its
 * send and what came of it.
 */
final readonly class ReadBroadcast
{
    /**
     * @param  BroadcastResources  $resources  The answer.
     */
    public function __construct(private BroadcastResources $resources) {}

    /**
     * Read it.
     *
     * @param  Request  $request  The call, which carries the caller.
     * @param  BroadcastRecord  $broadcastId  The broadcast the path names.
     */
    public function __invoke(Request $request, BroadcastRecord $broadcastId): Broadcast
    {
        return $this->resources->one($broadcastId, Caller::of($request));
    }
}
