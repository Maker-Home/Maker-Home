<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Announcements;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\Announcements\ReadAnnouncementNeighborsRequest;
use App\Http\Resources\Lists\ListNeighbor;
use App\Http\Resources\Lists\ListNeighbors;
use App\Models\Announcements\Announcement;
use App\Services\Announcements\AnnouncementList;
use App\Services\Permissions\RecordPermissions;
use App\Support\Api\AddressDetails;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Read where an announcement stands in the list of announcements (docs/design.md ADM-1, MSG-12): the
 * announcements before and after it under the list's own filter, the newest start first, its place and the
 * total, so that an announcement's page can step through the list. Each neighbor is named by its title, as the
 * list's row names it. The list is worked out afresh and nothing is kept.
 *
 * It is read as the list is, from the one query both call, under the one sight both ask: a caller who reads
 * every broadcast steps through every announcement, of the status asked where one is; anyone else through the
 * current ones, and a visitor through those shown to everyone on the website alone. The scheduled or the ended
 * ones alone are refused to anyone else as the list refuses them, and counted as one. The announcement the
 * path names is refused as reading it refuses it, one the caller may not read, before anything of the list is
 * read. One the filter does not keep now holds its place.
 */
final readonly class ReadAnnouncementNeighbors
{
    /**
     * @param  AnnouncementList  $list  The list as the caller is given it.
     */
    public function __construct(private AnnouncementList $list) {}

    /**
     * The announcement's place.
     *
     * @param  ReadAnnouncementNeighborsRequest  $request  The list's filter.
     * @param  Announcement  $announcementId  The announcement the path named.
     * @return ListNeighbors|Refusal A refusal with code `permissionMissing` naming `messages.broadcast.view` for
     *                               an announcement the caller may not read, or for the scheduled or the ended
     *                               ones from a caller who does not read every broadcast.
     */
    public function __invoke(ReadAnnouncementNeighborsRequest $request, Announcement $announcementId): ListNeighbors|Refusal
    {
        $neighbors = $this->list->neighbors($announcementId, $request->status(), $request->retired(), Caller::of($request), AddressDetails::of($request));
        if ($neighbors === false) {
            return RecordPermissions::notPermitted($request, Permission::MessagesBroadcastView);
        }
        if ($neighbors instanceof Refusal) {
            return $neighbors;
        }

        return ListNeighbors::of($neighbors->map(static fn (Announcement $neighbor): ListNeighbor => new ListNeighbor($neighbor->publicId(), $neighbor->title)));
    }
}
