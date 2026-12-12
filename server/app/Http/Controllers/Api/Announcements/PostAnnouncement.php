<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Announcements;

use App\Contracts\Authorizer;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\Announcements\PostAnnouncementRequest;
use App\Http\Resources\Announcements\Announcement;
use App\Models\Broadcasts\Broadcast;
use App\Services\Announcements\AnnouncementRepository;
use App\Services\Announcements\AnnouncementResources;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Post an announcement (docs/design.md MSG-12): the admin's form, New announcement. It shows from its start,
 * the moment of the post where none is given, to its end, on the homes of everyone signed in, and on the
 * visitors' home where it is shown to everyone. Where email, text or a shared place is ticked, it is sent
 * there once, at its start, by one broadcast to the members in good standing and the places ticked, scheduled
 * where the start is to come, which the broadcasts part sends at the pace the transports allow, with the
 * unsubscribes, the do-not-send list and consent to texts it keeps for every broadcast; the answer's `broadcastId`
 * reads where each went. The caller must hold the permission to send a broadcast with no limit to a mailing
 * list, and must have confirmed it is them a little while ago, as a broadcast's send asks. The idempotency key
 * is required: a repeat answers the first announcement and sends nothing again. A post refused makes
 * nothing.
 *
 * An integration key given the permission posts as an admin does, and the announcement and its broadcast record
 * the key as who posted and sent it (API-22).
 */
final readonly class PostAnnouncement
{
    /**
     * @param  AnnouncementRepository  $announcements  The announcements.
     * @param  AnnouncementResources  $resources  The answer.
     * @param  ActedByCaller  $actors  Who posts it: the caller's person, or an integration key.
     * @param  Authorizer  $permissions  Whether the caller may still send the broadcast, asked of it locked.
     */
    public function __construct(
        private AnnouncementRepository $announcements,
        private AnnouncementResources $resources,
        private ActedByCaller $actors,
        private Authorizer $permissions,
    ) {}

    /**
     * Post it.
     *
     * @param  PostAnnouncementRequest  $request  The announcement and its ticks.
     * @return Announcement|Refusal A refusal with code `unknownReference` naming the field for a shared place
     *                              its plugin does not list, or at no plugin that is on and posts to one;
     *                              `unavailable` when a plugin cannot list its places now; `settingsNeeded`
     *                              naming each setting an email needs that is empty; `channelUnsupported` for
     *                              a channel no transport in use carries now; `invalidArgument` naming `startsAt`
     *                              for a start that passed while the post was made.
     */
    public function __invoke(PostAnnouncementRequest $request): Announcement|Refusal
    {
        $caller = Caller::of($request);
        $poster = $this->actors->of($caller);
        if ($poster === null) {
            return StandardRefusals::noCredential();
        }
        $announcement = $this->announcements->post($request->writing(), $poster, function (Broadcast $broadcast) use ($caller): ?Refusal {
            $allowed = $this->permissions->checkAllRecords($caller, Permission::MessagesAnnouncementCreate);

            return $allowed instanceof Refusal ? $allowed : null;
        });

        return $announcement instanceof Refusal ? $announcement : $this->resources->one($announcement, $caller);
    }
}
