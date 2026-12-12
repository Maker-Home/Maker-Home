<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Announcements;

use App\Http\Requests\Announcements\ListAnnouncementsRequest;
use App\Http\Resources\Announcements\Announcement;
use App\Services\Announcements\AnnouncementList;
use App\Support\Api\AddressDetails;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List the announcements, the newest start first (docs/design.md MSG-12): each home's card, which asks for
 * the current ones three at a time, and the admin's table. Anyone may call it, and it lists what the caller
 * may read: to a visitor the current announcements shown to everyone on the website, to anyone signed in
 * every current one, and to a caller who reads every broadcast every one, scheduled and ended among them, with
 * who posted it, its broadcast and when it was retired. The current ones alone are anyone's to ask for; the
 * scheduled or the ended ones alone are taken only from a caller who reads every broadcast, and from anyone else
 * are refused as a missing permission is, and counted as one (SEC-28).
 */
final readonly class ListAnnouncements
{
    /**
     * @param  AnnouncementList  $list  The list as the caller is given it.
     */
    public function __construct(private AnnouncementList $list) {}

    /**
     * One page of them.
     *
     * @param  ListAnnouncementsRequest  $request  The filter and the page.
     * @return Page<Announcement>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give;
     *                                    `permissionMissing` for the scheduled or the ended ones from a caller
     *                                    who does not read every broadcast.
     */
    public function __invoke(ListAnnouncementsRequest $request): Page|Refusal
    {
        return $this->list->page($request->status(), $request->retired(), Caller::of($request), AddressDetails::of($request), $request->page());
    }
}
