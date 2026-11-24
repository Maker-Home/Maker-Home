<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Announcements;

use App\ApiClient\AnnouncementStatus;
use App\ApiClient\ApiClient;
use App\ApiClient\Broadcast;
use App\ApiClient\BroadcastStatus;
use App\ApiClient\Refusal;
use App\ApiClient\SharedPlaceState;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use App\Support\Portal\VersionBody;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/announcements/{announcementId}`: one announcement (docs/design.md MSG-12, readAnnouncement):
 * its title with its status, its text drawn with its marks as a document's text is drawn, when and by whom
 * it was posted, and Where it went: its start, its end and who sees it on the website; where it was sent,
 * the broadcast that sent it (`readBroadcast`), read only for a person who may read it and left out for any
 * other, with each channel's figures and each shared place's state as the
 * server works them out; and each persistent place with where it stands there. While the broadcast is not done,
 * or a persistent place waits for the next run, Where it went reads itself again every
 * {@see self::READ_AGAIN_SECONDS} seconds. A scheduled or current one offers Edit, which opens its form in a
 * modal, and Retire, behind a confirm; each is drawn disabled for a person who may not post announcements.
 * An ended one draws both disabled, saying it has ended, with when it was retired or ended.
 */
final readonly class ShowAnnouncement
{
    /** The page's title where the API refuses it. */
    public const string TITLE = 'Announcement';

    /** The parts Edit's save and Retire redraw: the head, the text and the actions. */
    public const string CHANGE = 'announcementHead announcementText announcementActions';

    /** How often Where it went is read again while its broadcast is not done or a persistent place waits for the next run, in seconds. */
    public const int READ_AGAIN_SECONDS = 15;

    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  RefusalsForPeople  $refusals  The broadcast's refusal, as the card shows it.
     * @param  Factory  $views  Blade.
     * @param  CurrentPerson  $person  Whether the person may read the broadcast.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $pages,
        private RefusalsForPeople $refusals,
        private Factory $views,
        private CurrentPerson $person,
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
            return $this->pages->refusedPage($announcement, 'readAnnouncement', self::TITLE);
        }
        $broadcast = $announcement->broadcastId === null || ! $this->person->mayCall('readBroadcast') ? null : $this->api->readBroadcast($announcement->broadcastId);
        $persistentWaits = array_filter($announcement->persistentPlaces ?? [], AnnouncementWords::waitsForNextRun(...)) !== [];

        return new Response($this->views->make('admin.announcements.show', [
            'announcement' => $announcement,
            'text' => VersionBody::of($announcement->body, null),
            'current' => $announcement->status !== AnnouncementStatus::Ended,
            'broadcast' => $broadcast instanceof Broadcast ? $broadcast : null,
            'broadcastRefused' => $broadcast instanceof Refusal ? $this->refusals->forPerson($broadcast, 'readBroadcast') : null,
            'readAgain' => ($broadcast instanceof Broadcast && self::notDone($broadcast)) || $persistentWaits,
        ])->render());
    }

    /**
     * Whether a broadcast is still sending: its send not finished or stopped, or a shared place still waiting.
     *
     * @param  Broadcast  $broadcast  The broadcast.
     */
    private static function notDone(Broadcast $broadcast): bool
    {
        if (in_array($broadcast->status, [BroadcastStatus::Scheduled, BroadcastStatus::Sending], true)) {
            return true;
        }
        foreach ($broadcast->sharedPlaces ?? [] as $place) {
            if ($place->state === SharedPlaceState::Waiting) {
                return true;
            }
        }

        return false;
    }
}
