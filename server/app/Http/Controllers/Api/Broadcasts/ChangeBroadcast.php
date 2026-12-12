<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Broadcasts;

use App\Http\Requests\Broadcasts\ChangeBroadcastRequest;
use App\Http\Resources\Broadcasts\Broadcast;
use App\Models\Broadcasts\Broadcast as BroadcastRecord;
use App\Services\Announcements\AnnouncementRepository;
use App\Services\Broadcasts\BroadcastRepository;
use App\Services\Broadcasts\BroadcastResources;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Change a draft broadcast (docs/design.md MSG-4): its name, its versions, its channels, its lists and its
 * shared places, as its page saves them. Once a send is ordered the broadcast is not changed; a send that has
 * not started is canceled first, which makes the broadcast a draft again.
 */
final readonly class ChangeBroadcast
{
    /**
     * @param  BroadcastRepository  $broadcasts  The broadcasts.
     * @param  BroadcastResources  $resources  The answer.
     * @param  AnnouncementRepository  $announcements  Whether the broadcast sends an announcement.
     */
    public function __construct(
        private BroadcastRepository $broadcasts,
        private BroadcastResources $resources,
        private AnnouncementRepository $announcements,
    ) {}

    /**
     * Change it.
     *
     * @param  ChangeBroadcastRequest  $request  What changes.
     * @param  BroadcastRecord  $broadcastId  The broadcast the path names.
     * @return Broadcast|Refusal A refusal with code `broadcastOfAnnouncement` for a broadcast that sends an
     *                           announcement; `alreadySent` once a send of it is ordered;
     *                           `unknownReference` naming the field for a list that is not on record or was
     *                           deleted, or a shared place at no transport that posts to one.
     */
    public function __invoke(ChangeBroadcastRequest $request, BroadcastRecord $broadcastId): Broadcast|Refusal
    {
        if ($this->announcements->holds($broadcastId)) {
            return AnnouncementRepository::broadcastHeld();
        }
        $broadcast = $this->broadcasts->change($broadcastId, $request->change());

        return $broadcast instanceof Refusal ? $broadcast : $this->resources->one($broadcast, Caller::of($request));
    }
}
