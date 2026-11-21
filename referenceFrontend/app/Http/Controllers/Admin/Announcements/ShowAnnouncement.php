<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Announcements;

use App\ApiClient\AnnouncementStatus;
use App\ApiClient\ApiClient;
use App\ApiClient\Blast;
use App\ApiClient\BlastStatus;
use App\ApiClient\PermissionKey;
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
 * it was posted, and Where it went: the homepage, the website where it was ticked, and, where it was sent,
 * the blast that sent it (`readBlast`), with each channel's figures and each shared place's state as the
 * server works them out. While the blast is not done, Where it went reads itself again every
 * {@see self::READ_AGAIN_SECONDS} seconds. A current one offers Edit, which opens its form in a modal, and
 * Retire, behind a confirm; each is drawn disabled for a person who may not post announcements, and a
 * retired one offers neither.
 */
final readonly class ShowAnnouncement
{
    /** The page's title where the API refuses it. */
    public const string TITLE = 'Announcement';

    /** The parts Edit's save and Retire redraw: the head, the text and the actions. */
    public const string CHANGE = 'announcementHead announcementText announcementActions';

    /** How often Where it went is read again while its blast is not done, in seconds. */
    public const int READ_AGAIN_SECONDS = 15;

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  RefusalsForPeople  $refusals  The blast's refusal, as the card shows it.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private AdminAnswers $pages,
        private RefusalsForPeople $refusals,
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
            return $this->pages->refusedPage($announcement, 'readAnnouncement', self::TITLE);
        }
        $blast = $announcement->blastId === null ? null : $this->api->readBlast($announcement->blastId);

        return new Response($this->views->make('admin.announcements.show', [
            'announcement' => $announcement,
            'text' => VersionBody::of($announcement->body, null),
            'current' => $announcement->status === AnnouncementStatus::Current,
            'blast' => $blast instanceof Blast ? $blast : null,
            'blastRefused' => $blast instanceof Refusal ? $this->refusals->forPerson($blast, 'readBlast') : null,
            'readAgain' => $blast instanceof Blast && self::notDone($blast),
            'mayPost' => $this->access->holds(PermissionKey::MessagesBlastSend),
        ])->render());
    }

    /**
     * Whether a blast is still sending: its send not finished or stopped, or a shared place still waiting.
     *
     * @param  Blast  $blast  The blast.
     */
    private static function notDone(Blast $blast): bool
    {
        if (in_array($blast->status, [BlastStatus::Scheduled, BlastStatus::Sending], true)) {
            return true;
        }
        foreach ($blast->sharedPlaces ?? [] as $place) {
            if ($place->state === SharedPlaceState::Waiting) {
                return true;
            }
        }

        return false;
    }
}
