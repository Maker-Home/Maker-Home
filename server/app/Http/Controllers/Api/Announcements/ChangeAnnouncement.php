<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Announcements;

use App\Contracts\Authorizer;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\Announcements\ChangeAnnouncementRequest;
use App\Http\Resources\Announcements\Announcement as AnnouncementResource;
use App\Models\Announcements\Announcement;
use App\Models\Broadcasts\Broadcast;
use App\Services\Announcements\AnnouncementRepository;
use App\Services\Announcements\AnnouncementResources;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Change an announcement (docs/design.md MSG-12): its page's Edit. Its title, body, website choice and end
 * change on the homes, and, while it is scheduled and its broadcast has not started, its start. A change while
 * its broadcast's send has not started is carried into the broadcast not yet sent: a new title, body or start
 * rewrites the broadcast and orders its send again for the start, by the caller, who must still hold the
 * permission to send to every list and have confirmed it is them a little while ago, as a broadcast's send
 * asks. What was sent by email, by text or to a shared place stays as it was sent, and nothing is sent again.
 * Where it goes was fixed at posting. An announcement that has ended is changed no more. It takes the version
 * tag the form was drawn from, and answers the announcement with its new tag.
 */
final readonly class ChangeAnnouncement
{
    /**
     * @param  AnnouncementRepository  $announcements  The announcements.
     * @param  AnnouncementResources  $resources  The answer.
     * @param  ActedByCaller  $actors  Who changes it: the caller's person, or an integration key.
     * @param  Authorizer  $permissions  Whether the caller may still send the broadcast, asked of it locked.
     */
    public function __construct(
        private AnnouncementRepository $announcements,
        private AnnouncementResources $resources,
        private ActedByCaller $actors,
        private Authorizer $permissions,
    ) {}

    /**
     * Change it.
     *
     * @param  ChangeAnnouncementRequest  $request  What changes.
     * @param  Announcement  $announcementId  The announcement the path names.
     * @return AnnouncementResource|Refusal A refusal with code `announcementEnded` once it has ended; `invalidArgument`
     *                                      for a start that may not change, an end not after the start or not
     *                                      after now, or a title and body too long for a text the broadcast still
     *                                      carries; and, for a broadcast ordered again, `settingsNeeded` naming each
     *                                      setting an email needs that is empty, `channelUnsupported` for a channel
     *                                      no transport in use carries now, and `permissionMissing` where the
     *                                      caller may no longer send to every list.
     */
    public function __invoke(ChangeAnnouncementRequest $request, Announcement $announcementId): AnnouncementResource|Refusal
    {
        $caller = Caller::of($request);
        $changer = $this->actors->of($caller);
        if ($changer === null) {
            return StandardRefusals::noCredential();
        }
        $changed = $this->announcements->change($announcementId, $request->change(), $changer, function (Broadcast $broadcast) use ($caller): ?Refusal {
            $allowed = $this->permissions->checkAllRecords($caller, Permission::MessagesAnnouncementEdit);

            return $allowed instanceof Refusal ? $allowed : null;
        });

        return $changed instanceof Refusal ? $changed : $this->resources->one($changed, $caller);
    }
}
