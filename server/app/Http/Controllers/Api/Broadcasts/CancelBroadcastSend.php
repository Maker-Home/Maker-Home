<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Broadcasts;

use App\Http\Resources\Broadcasts\Broadcast;
use App\Models\Broadcasts\Broadcast as BroadcastRecord;
use App\Services\Announcements\AnnouncementRepository;
use App\Services\Broadcasts\BroadcastRepository;
use App\Services\Broadcasts\BroadcastResources;
use App\Support\Api\Caller;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Cancel a broadcast's send (docs/design.md MSG-4): its page's "Cancel send". Before the send starts the broadcast
 * is a draft again, and can be changed; once it started, nothing not handed over yet is sent, and the broadcast
 * reads canceled. Sent again, it changes nothing more.
 */
final readonly class CancelBroadcastSend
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
     * Cancel it.
     *
     * @param  Request  $request  The call, which carries the caller.
     * @param  BroadcastRecord  $broadcastId  The broadcast the path names.
     * @return Broadcast|Refusal A refusal with code `broadcastOfAnnouncement` for a broadcast that sends an
     *                           announcement; `alreadySent` once its send finished.
     */
    public function __invoke(Request $request, BroadcastRecord $broadcastId): Broadcast|Refusal
    {
        if ($this->announcements->holds($broadcastId)) {
            return AnnouncementRepository::broadcastHeld();
        }
        $broadcast = $this->broadcasts->cancelSend($broadcastId);

        return $broadcast instanceof Refusal ? $broadcast : $this->resources->one($broadcast, Caller::of($request));
    }
}
