<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Broadcasts;

use App\Http\Requests\Broadcasts\PreviewBroadcastRequest;
use App\Http\Resources\Broadcasts\BroadcastPreview;
use App\Models\Broadcasts\Broadcast;
use App\Services\Broadcasts\BroadcastPreviews;

/**
 * Preview a broadcast as its recipients will get it (docs/design.md MSG-4, MSG-5, D201): its page shows each
 * channel's message, from the saved versions or from versions not yet saved, and how many it would go to
 * now, before it is sent. Nothing is sent and nothing is stored.
 */
final readonly class PreviewBroadcast
{
    /**
     * @param  BroadcastPreviews  $previews  Makes the preview.
     */
    public function __construct(private BroadcastPreviews $previews) {}

    /**
     * The preview.
     *
     * @param  PreviewBroadcastRequest  $request  The versions not yet saved, if any.
     * @param  Broadcast  $broadcastId  The broadcast the path names.
     */
    public function __invoke(PreviewBroadcastRequest $request, Broadcast $broadcastId): BroadcastPreview
    {
        return $this->previews->of($broadcastId, $request->longVersion(), $request->shortBody());
    }
}
