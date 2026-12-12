<?php

declare(strict_types=1);

namespace App\Services\Announcements;

use App\Contracts\RateLimits\RefusedPermissions;
use App\Enums\Announcements\AnnouncementStatus;
use App\Enums\Catalogue\Permission;
use App\Http\Resources\Announcements\Announcement as AnnouncementResource;
use App\Models\Announcements\Announcement;
use App\Services\RateLimits\AfterTransactions;
use App\Support\Api\AddressDetails;
use App\Support\Api\Caller;
use App\Support\Api\Neighbors;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * The list of announcements as a caller is given it (docs/design.md MSG-12, ADM-1, SEC-28): one page of it, and
 * an announcement's place in it, both read from one query ({@see AnnouncementRepository::page()},
 * {@see AnnouncementRepository::neighbors()}) under the one sight worked out in one place ({@see self::getVisibility()}).
 *
 * A caller who reads every broadcast is given every announcement, of the status asked where one is. Anyone
 * else is given the current ones alone, and a visitor only those shown to everyone on the website. The
 * current ones alone are anyone's to ask for; the scheduled or the ended ones alone are taken only from a
 * caller who reads every broadcast, and from anyone else are refused as a missing permission is, and counted
 * as one once the operation's transaction has ended.
 */
final readonly class AnnouncementList
{
    /**
     * @param  AnnouncementRepository  $announcements  The list's query.
     * @param  AnnouncementResources  $resources  Who reads which, and the answer for each.
     * @param  RefusedPermissions  $refusals  Counts a refused filter as a security event.
     * @param  AfterTransactions  $after  Waits for the operation's transaction to end.
     */
    public function __construct(
        private AnnouncementRepository $announcements,
        private AnnouncementResources $resources,
        private RefusedPermissions $refusals,
        private AfterTransactions $after,
    ) {}

    /**
     * One page of the list as the caller is given it, the newest start first, each answered as the caller
     * reads it.
     *
     * @param  ?AnnouncementStatus  $status  Only those that stand so; null for all the caller may read.
     * @param  bool  $retired  Only the retired ones; false for those not retired.
     * @param  Caller  $caller  Who is asking.
     * @param  AddressDetails  $details  Where the call came from, which tells a visitor from somebody signed in.
     * @param  PageRequest  $page  The page.
     * @return Page<AnnouncementResource>|Refusal A refusal with code `permissionMissing` for the scheduled or the
     *                                            ended ones from a caller who does not read every broadcast;
     *                                            `invalidArgument` for a cursor this list did not give.
     */
    public function page(?AnnouncementStatus $status, bool $retired, Caller $caller, AddressDetails $details, PageRequest $page): Page|Refusal
    {
        $readsAll = $this->resources->readsAll($caller);
        $visibility = $this->getVisibility($status, $retired, $caller, $details, $readsAll);
        if ($visibility instanceof Refusal) {
            return $visibility;
        }
        $listed = $this->announcements->page($page, $visibility[0], $retired, $visibility[1]);
        if ($listed instanceof Refusal) {
            return $listed;
        }

        return $listed->withItems($this->resources->of($listed->items, $caller, $readsAll));
    }

    /**
     * An announcement's place in the list as {@see self::page()} gives the caller it, from the same query and
     * under the same sight: the announcements on either side, its place and the total. One the caller may not
     * read is refused first, as reading it refuses it, before anything of the list is read.
     *
     * @param  Announcement  $announcement  The announcement.
     * @param  ?AnnouncementStatus  $status  Only those that stand so; null for all the caller may read.
     * @param  bool  $retired  Only the retired ones; false for those not retired.
     * @param  Caller  $caller  Who is asking.
     * @param  AddressDetails  $details  Where the call came from.
     * @return Neighbors<Announcement>|false|Refusal False for an announcement the caller may not read, which the
     *                                               operation refuses as its read does; a refusal with code
     *                                               `permissionMissing` for the scheduled or the ended ones
     *                                               from a caller who does not read every broadcast.
     */
    public function neighbors(Announcement $announcement, ?AnnouncementStatus $status, bool $retired, Caller $caller, AddressDetails $details): Neighbors|false|Refusal
    {
        $readsAll = $this->resources->readsAll($caller);
        if (! $this->resources->reads($announcement, $caller->isSomebody($details), $readsAll)) {
            return false;
        }
        $visibility = $this->getVisibility($status, $retired, $caller, $details, $readsAll);
        if ($visibility instanceof Refusal) {
            return $visibility;
        }

        return $this->announcements->neighbors($announcement, $visibility[0], $retired, $visibility[1]);
    }

    /**
     * What the caller is given of the list: the status kept to, and whether only those shown to everyone on
     * the website are; or the refusal of a status the caller may not ask for, counted.
     *
     * @param  ?AnnouncementStatus  $status  The status asked; null for none.
     * @param  bool  $retired  Whether the retired ones alone are asked, which only a caller who reads every broadcast may ask.
     * @param  Caller  $caller  Who is asking.
     * @param  AddressDetails  $details  Where the call came from.
     * @param  bool  $readsAll  Whether the caller reads every broadcast.
     * @return array{0: ?AnnouncementStatus, 1: bool}|Refusal
     */
    private function getVisibility(?AnnouncementStatus $status, bool $retired, Caller $caller, AddressDetails $details, bool $readsAll): array|Refusal
    {
        if ($readsAll) {
            return [$status, false];
        }
        if ($retired || ($status !== null && $status !== AnnouncementStatus::Current)) {
            $this->after->run(function () use ($caller): void {
                $this->refusals->countPermissionRefusal($caller->logName());
            });

            return StandardRefusals::permissionMissing(Permission::MessagesBroadcastView);
        }

        return [AnnouncementStatus::Current, ! $caller->isSomebody($details)];
    }
}
