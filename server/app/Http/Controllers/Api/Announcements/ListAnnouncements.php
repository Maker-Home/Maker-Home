<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Announcements;

use App\Contracts\RateLimits\RefusedPermissions;
use App\Enums\Announcements\AnnouncementStatus;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\Announcements\ListAnnouncementsRequest;
use App\Http\Resources\Announcements\Announcement;
use App\Services\Announcements\AnnouncementAnswers;
use App\Services\Announcements\AnnouncementBook;
use App\Services\RateLimits\AfterTransactions;
use App\Support\Api\AddressFacts;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Api\StandardRefusals;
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
     * @param  AnnouncementBook  $announcements  The announcements.
     * @param  AnnouncementAnswers  $answers  Who reads which, and the answer for each.
     * @param  RefusedPermissions  $refusals  Counts a refused filter as a security event.
     * @param  AfterTransactions  $after  Waits for the operation's transaction to end.
     */
    public function __construct(
        private AnnouncementBook $announcements,
        private AnnouncementAnswers $answers,
        private RefusedPermissions $refusals,
        private AfterTransactions $after,
    ) {}

    /**
     * One page of them.
     *
     * @param  ListAnnouncementsRequest  $request  The filter and the page.
     * @return Page<Announcement>|Refusal A refusal with code `malformed` for a cursor this list did not give;
     *                                    `permissionMissing` for the scheduled or the ended ones from a caller
     *                                    who does not read every broadcast.
     */
    public function __invoke(ListAnnouncementsRequest $request): Page|Refusal
    {
        $caller = Caller::of($request);
        $readsAll = $this->answers->readsAll($caller);
        $status = $request->status();
        if ($status !== null && $status !== AnnouncementStatus::Current && ! $readsAll) {
            $this->after->run(function () use ($caller): void {
                $this->refusals->refusedPermission($caller->logName());
            });

            return StandardRefusals::permissionMissing(Permission::MessagesBroadcastView);
        }
        $everyoneOnly = ! $readsAll && ! $caller->isSomebody(AddressFacts::of($request));
        $page = $this->announcements->page($request->page(), $readsAll ? $status : AnnouncementStatus::Current, $everyoneOnly);
        if ($page instanceof Refusal) {
            return $page;
        }

        return new Page($this->answers->of($page->items, $caller, $readsAll), $page->nextCursor);
    }
}
