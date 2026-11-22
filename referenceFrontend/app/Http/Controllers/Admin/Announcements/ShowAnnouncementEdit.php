<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Announcements;

use App\ApiClient\AnnouncementStatus;
use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\OrganizationTime;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/announcements/{announcementId}/edit`: the form that changes an announcement (docs/design.md
 * MSG-12), read fresh from `readAnnouncement`, with the version tag its save sends: its title, its body,
 * Starts, Ends, each in the organization's time with the moment it showed beside it, and Website. Starts
 * may be changed only while the announcement is scheduled; once it has started it is drawn disabled. Where
 * it went is not offered: the ticks are fixed. The announcement's page opens it in a modal, and it is a page
 * of its own with script off.
 */
final readonly class ShowAnnouncementEdit
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  OrganizationTime  $time  The organization's time, in which Starts and Ends are filled.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $pages,
        private OrganizationTime $time,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  string  $announcementId  The announcement's id, from the path.
     */
    public function __invoke(string $announcementId): Response
    {
        $announcement = $this->api->readAnnouncement($announcementId);
        if ($announcement instanceof Refusal) {
            return $this->pages->refusedPage($announcement, 'readAnnouncement', 'Edit the announcement');
        }

        return new Response($this->views->make('admin.announcements.edit', [
            'announcement' => $announcement,
            'startsAt' => $this->time->forField($announcement->startsAt),
            'endsAt' => $this->time->forField($announcement->endsAt),
            'startEditable' => $announcement->status === AnnouncementStatus::Scheduled,
        ])->render());
    }
}
