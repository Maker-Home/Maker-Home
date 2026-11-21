<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Announcements;

use App\Http\Requests\Announcements\ChangeAnnouncementRequest;
use App\Http\Resources\Announcements\Announcement as AnnouncementAnswer;
use App\Models\Announcements\Announcement;
use App\Services\Announcements\AnnouncementAnswers;
use App\Services\Announcements\AnnouncementBook;
use App\Support\Api\Caller;

/**
 * Change an announcement's title or body (docs/design.md MSG-12): its page's Edit. The homes show the new
 * words; what was sent by email, by text or to a shared place stays as it was sent, and nothing is sent
 * again. Where it went is fixed at posting. It takes the version tag the form was drawn from, and answers
 * the announcement with its new tag.
 */
final readonly class ChangeAnnouncement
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
     * Change it.
     *
     * @param  ChangeAnnouncementRequest  $request  The new title, body or both.
     * @param  Announcement  $announcementId  The announcement the path names.
     */
    public function __invoke(ChangeAnnouncementRequest $request, Announcement $announcementId): AnnouncementAnswer
    {
        return $this->answers->one($this->announcements->change($announcementId, $request->title(), $request->body()), Caller::of($request));
    }
}
