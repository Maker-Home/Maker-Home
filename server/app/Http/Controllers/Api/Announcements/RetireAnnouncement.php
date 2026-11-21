<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Announcements;

use App\Http\Resources\Announcements\Announcement as AnnouncementAnswer;
use App\Models\Announcements\Announcement;
use App\Services\Announcements\AnnouncementAnswers;
use App\Services\Announcements\AnnouncementBook;
use App\Support\Api\Caller;
use Illuminate\Http\Request;

/**
 * Retire an announcement (docs/design.md MSG-12): its page's Retire. It comes off the homes and the website,
 * and stays on record with its blast, so what was sent is kept. It takes the version tag the page was drawn
 * from, and answers the announcement, retired, with its new tag. One retired already is answered as it is.
 */
final readonly class RetireAnnouncement
{
    /**
     * @param  AnnouncementBook  $announcements  The announcements.
     * @param  AnnouncementAnswers  $answers  The answer.
     */
    public function __construct(
        private AnnouncementBook $announcements,
        private AnnouncementAnswers $answers,
    ) {}

    /**
     * Retire it.
     *
     * @param  Request  $request  The request, which names the caller.
     * @param  Announcement  $announcementId  The announcement the path names.
     */
    public function __invoke(Request $request, Announcement $announcementId): AnnouncementAnswer
    {
        return $this->answers->one($this->announcements->retire($announcementId), Caller::of($request));
    }
}
