<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Announcements;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/announcements/{announcementId}/edit`: the form that changes an announcement's title and body
 * (docs/design.md MSG-12), read fresh from `readAnnouncement`, with the version tag its save sends. Where it
 * went is not offered: what was sent stays sent. The announcement's page opens it in a modal, and it is a
 * page of its own with script off.
 */
final readonly class ShowAnnouncementEdit
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $pages,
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

        return new Response($this->views->make('admin.announcements.edit', ['announcement' => $announcement])->render());
    }
}
