<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Announcements;

use App\Http\Resources\Announcements\Announcement as AnnouncementResource;
use App\Models\Announcements\Announcement;
use App\Services\Announcements\AnnouncementRepository;
use App\Services\Announcements\AnnouncementResources;
use App\Support\Api\Caller;
use Illuminate\Http\Request;

/**
 * Retire an announcement (docs/design.md MSG-12): its page's Retire. It ends at once, off the homes and the
 * website, and stays on record with its broadcast, so what was sent is kept. A send of its broadcast that has not
 * started, even where the start has come, is canceled, and the broadcast is a draft again. It takes the
 * version tag the page was drawn from, and answers the announcement, ended, with its new tag. One ended
 * already is answered as it is.
 */
final readonly class RetireAnnouncement
{
    /**
     * @param  AnnouncementRepository  $announcements  The announcements.
     * @param  AnnouncementResources  $resources  The answer.
     */
    public function __construct(
        private AnnouncementRepository $announcements,
        private AnnouncementResources $resources,
    ) {}

    /**
     * Retire it.
     *
     * @param  Request  $request  The request, which names the caller.
     * @param  Announcement  $announcementId  The announcement the path names.
     */
    public function __invoke(Request $request, Announcement $announcementId): AnnouncementResource
    {
        return $this->resources->one($this->announcements->retire($announcementId), Caller::of($request));
    }
}
