<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Broadcasts;

use App\Http\Requests\Broadcasts\SendBroadcastRequest;
use App\Http\Resources\Broadcasts\Broadcast;
use App\Models\Broadcasts\Broadcast as BroadcastRecord;
use App\Services\Announcements\AnnouncementRepository;
use App\Services\Broadcasts\BroadcastResources;
use App\Services\Broadcasts\BroadcastSendOrders;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\KeyColumns;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Set a broadcast's send, now or at a set time, or move it until it starts (docs/design.md MSG-4, MSG-5, MSG-7,
 * API-10): its page's "Send now" and Schedule. The send is carried out afterwards, at the pace the
 * transports allow, and the answer is the broadcast, whose status and results follow it. Who it goes to is
 * worked out once, when it starts. The caller must hold the permission to send for every list of the
 * broadcast, so a holding limited to one list sends to that list alone and posts to no shared place, and must
 * have confirmed it is them a little while ago. Sent again, it sets the same send; once the send started it is refused.
 *
 * An integration key given the permission orders a send as an admin does, and the broadcast records the key as
 * who ordered it (API-22). Until the migration that keeps the key has run, a key is refused as unavailable.
 */
final readonly class SendBroadcast
{
    /**
     * @param  BroadcastSendOrders  $orders  Judges and orders the send.
     * @param  BroadcastResources  $resources  The answer.
     * @param  ActedByCaller  $actors  Who orders it: the caller's person, or an integration key.
     * @param  KeyColumns  $keyColumns  Whether the broadcast keeps the key yet.
     * @param  AnnouncementRepository  $announcements  Whether the broadcast sends an announcement.
     */
    public function __construct(
        private BroadcastSendOrders $orders,
        private BroadcastResources $resources,
        private ActedByCaller $actors,
        private KeyColumns $keyColumns,
        private AnnouncementRepository $announcements,
    ) {}

    /**
     * Set it.
     *
     * @param  SendBroadcastRequest  $request  When.
     * @param  BroadcastRecord  $broadcastId  The broadcast the path names.
     * @return Broadcast|Refusal A refusal with code `broadcastOfAnnouncement` for a broadcast that sends an
     *                           announcement; `alreadySent` once its send started; `permissionMissing`
     *                           where the broadcast was changed, as the send was set, to go beyond what the caller
     *                           may send to; `invalidArgument` for a broadcast with no list or no channel, a channel
     *                           without its version, a post with no place, or a time that has passed;
     *                           `inChargeElsewhere` for a list the import source is still in charge of;
     *                           `settingsNeeded` naming each setting of the system an email needs that is
     *                           empty; `channelUnsupported` for a channel no transport in use carries now;
     *                           `unavailable` for a key while the update that keeps it has not run.
     */
    public function __invoke(SendBroadcastRequest $request, BroadcastRecord $broadcastId): Broadcast|Refusal
    {
        if ($this->announcements->holds($broadcastId)) {
            return AnnouncementRepository::broadcastHeld();
        }
        $caller = Caller::of($request);
        $orderedBy = $this->actors->of($caller);
        if ($orderedBy === null) {
            return StandardRefusals::noCredential();
        }
        $pending = $this->keyColumns->refusal($orderedBy, 'send broadcasts', ['broadcasts.ordered_by_integration_key_id']);
        if ($pending !== null) {
            return $pending;
        }
        $broadcast = $this->orders->order($broadcastId, $request->sendAt(), $caller, $orderedBy);

        return $broadcast instanceof Refusal ? $broadcast : $this->resources->one($broadcast, $caller);
    }
}
