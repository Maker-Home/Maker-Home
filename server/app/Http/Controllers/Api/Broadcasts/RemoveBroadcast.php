<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Broadcasts;

use App\Models\Broadcasts\Broadcast;
use App\Services\Announcements\AnnouncementRepository;
use App\Services\Broadcasts\BroadcastRepository;
use App\Services\Broadcasts\BroadcastResults;
use App\Support\Refusal;

/**
 * Remove a broadcast that was never sent (docs/design.md MSG-4, MSG-8): its page offers it before any test. A
 * broadcast with a message on record, a test among them, is kept, so the record of messages always names the
 * broadcast each of its messages was.
 */
final readonly class RemoveBroadcast
{
    /**
     * @param  BroadcastRepository  $broadcasts  The broadcasts.
     * @param  BroadcastResults  $results  Whether a message of it is on record.
     * @param  AnnouncementRepository  $announcements  Whether the broadcast sends an announcement.
     */
    public function __construct(
        private BroadcastRepository $broadcasts,
        private BroadcastResults $results,
        private AnnouncementRepository $announcements,
    ) {}

    /**
     * Remove it.
     *
     * @param  Broadcast  $broadcastId  The broadcast the path names.
     * @return null|Refusal A refusal with code `broadcastOfAnnouncement` for a broadcast that sends an
     *                      announcement, which is kept with it; `alreadySent` once a message of it is on record or its send started.
     */
    public function __invoke(Broadcast $broadcastId): ?Refusal
    {
        if ($this->announcements->holds($broadcastId)) {
            return AnnouncementRepository::broadcastHeld();
        }
        $removed = $this->broadcasts->remove($broadcastId, $this->results->anyMessage($broadcastId));

        return $removed instanceof Refusal ? $removed : null;
    }
}
