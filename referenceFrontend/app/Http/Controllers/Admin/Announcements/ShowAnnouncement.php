<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Announcements;

use App\ApiClient\AnnouncementStatus;
use App\ApiClient\ApiPool;
use App\ApiClient\Broadcast;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\Lists\Stepping;
use App\Support\Admin\RecordTags;
use App\Support\Kit\NoPermission;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/announcements/{announcementId}`: one announcement's page, which is its form (docs/design.md MSG-12,
 * ADM-1, readAnnouncement), under its head. Opened from the list of announcements, whose address its link
 * carries ({@see AnnouncementList}), it steps through that list under its status (readAnnouncementNeighbors);
 * opened from another page of the admin screens, as a closure's or a broadcast's, Back alone leads there
 * ({@see OpenedFrom}); opened any other way, Back alone leads to Announcements.
 *
 * Its first section, Announcement, holds its own fields, open and filled in, which the head's Save sends
 * ({@see ChangeAnnouncement}): Title, Body, Starts while it is scheduled (drawn disabled once it has started),
 * Ends and Website, each moment in the organization's time with the moment it showed beside it. An ended
 * one, by its end or retired, draws them disabled with when it ended and has no Save and no More; a person
 * who may not change announcements sees them and Save disabled with the kit's words. Its second section,
 * Where it went, shows where it was sent: the broadcast that sent it (`readBroadcast`), read only for a
 * person who may read it and left out for any other, with each channel's figures and each destination's
 * state as the server works them out, and each pinned destination with where it stands there, as they stood
 * when the page was loaded. More holds Delete, behind a confirm, for one not ended.
 */
final readonly class ShowAnnouncement
{
    /** The page's title where the API refuses it. */
    public const string TITLE = 'Announcement';

    /** The id of the page's form, which the head's Save sends. */
    public const string FORM_ID = 'announcementForm';

    /** The parts Save and Discard redraw: the head and the part that holds the form. */
    public const string SAVE = 'announcementHead announcementDetails';

    /** The parts Delete redraws: the head, the part that holds the form, drawn again ended, and Where it went. */
    public const string WHOLE = 'announcementHead announcementDetails announcementWhere';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  AdminResponses  $pages  The page when the API refuses.
     * @param  RefusalsForPeople  $refusals  The broadcast's refusal, as the card shows it.
     * @param  CurrentPerson  $person  Whether the person may read the broadcast and change the announcement.
     * @param  OrganizationTime  $time  The organization's time, in which Starts and Ends are filled.
     * @param  Stepping  $stepping  The way to step through the list the page was opened from.
     * @param  UrlGenerator  $urls  The list's address, for Back alone.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiPool $pool,
        private AdminResponses $pages,
        private RefusalsForPeople $refusals,
        private CurrentPerson $person,
        private OrganizationTime $time,
        private Stepping $stepping,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with where the page was opened from and what the last sending of a form left.
     * @param  string  $announcementId  The announcement's id, from the path.
     */
    public function __invoke(Request $request, string $announcementId): Response|RedirectResponse
    {
        $opened = OpenedFrom::redirect($request);
        if ($opened !== null) {
            return $opened;
        }
        $this->person->token();
        $announcement = $this->pool->readAnnouncement($announcementId)->answer();
        if ($announcement instanceof Refusal) {
            return $this->pages->refusedPage($announcement, 'readAnnouncement', self::TITLE);
        }
        $broadcast = $announcement->broadcastId === null || ! $this->person->mayCall('readBroadcast') ? null : $this->pool->readBroadcast($announcement->broadcastId)->answer();
        $ended = $announcement->status === AnnouncementStatus::Ended;
        $mayChange = $this->person->mayCall('changeAnnouncement');
        $startEditable = $announcement->status === AnnouncementStatus::Scheduled;

        return new Response($this->views->make('admin.announcements.show', [
            'announcement' => $announcement,
            'ended' => $ended,
            'fieldsOpen' => ! $ended && $mayChange,
            'saveWhyOff' => $ended || $mayChange ? null : NoPermission::WORDS,
            'startsAt' => $this->time->forField($announcement->startsAt),
            'endsAt' => $this->time->forField($announcement->endsAt),
            'startEditable' => $startEditable,
            'drawn' => ChangeAnnouncement::drawn($announcement, $this->time, $startEditable),
            'etag' => RecordTags::forForm($request, ChangeAnnouncement::FORM, $announcement->etag),
            'broadcast' => $broadcast instanceof Broadcast ? $broadcast : null,
            'broadcastRefused' => $broadcast instanceof Refusal ? $this->refusals->forPerson($broadcast, 'readBroadcast') : null,
            // The neighbors are read once the announcement is given, and only where the list of announcements opened it.
            'steps' => $this->stepping->steps($request, AnnouncementList::ROUTE, AnnouncementList::OPERATION, $announcementId, 'admin.announcements.show', 'announcementId')
                ?? OpenedFrom::backAlone($request, $this->urls->route(AnnouncementList::ROUTE), ListAnnouncements::TITLE),
            'kept' => OpenedFrom::kept($request),
        ])->render());
    }
}
