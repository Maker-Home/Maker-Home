<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\ItemWaitlists;

use App\Contracts\PermissionAnswer;
use App\Contracts\RateLimits\RefusedPermissions;
use App\Enums\Catalogue\VisibilityClass;
use App\Http\Requests\ItemWaitlists\ListItemWaitlistEntriesRequest;
use App\Http\Resources\ItemWaitlists\ItemWaitlistEntryList;
use App\Models\Items\Item;
use App\Services\Items\ItemWaitlistAnswers;
use App\Services\Items\ItemWaitlistReader;
use App\Services\RateLimits\AfterTransactions;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * List the entries on the waitlist of an extra item, for admins (docs/design.md SVC-10): the admin's
 * waitlist page of an item calls it. In line order, the first to join first, in one state or all, each
 * with its position, its offer and the offers it let run out. An entry whose person the caller may not see
 * is left out. Every field of an entry is its person's account, so the filter by state is taken only
 * from a caller who sees that class of everyone, as the list of people refuses a filter on a field the
 * caller may not see; the rows of a page are left out after it is read, and its size would otherwise tell
 * how many entries the filter keeps that the caller is not given. A refusal is counted as a security
 * event.
 */
final readonly class ListItemWaitlistEntries
{
    /**
     * @param  ItemWaitlistReader  $reader  The entries.
     * @param  ItemWaitlistAnswers  $answers  The answer for each.
     * @param  PermissionAnswer  $permissions  Whether the caller sees a person's account for everyone, as a filter asks.
     * @param  RefusedPermissions  $refusals  Counts a refused filter as a security event.
     * @param  AfterTransactions  $after  Waits for the operation's transaction to end.
     */
    public function __construct(
        private ItemWaitlistReader $reader,
        private ItemWaitlistAnswers $answers,
        private PermissionAnswer $permissions,
        private RefusedPermissions $refusals,
        private AfterTransactions $after,
    ) {}

    /**
     * One page of the entries.
     *
     * @param  ListItemWaitlistEntriesRequest  $request  The state and the page.
     * @param  Item  $itemId  The item the path named.
     * @return ItemWaitlistEntryList|Refusal A refusal with code `permissionMissing` for a filter from a
     *                                       caller who does not see every person's account,
     *                                       `secondFactorNeeded` where only their roles would let them
     *                                       and those powers are not live, or `malformed` for a cursor
     *                                       this list did not give.
     */
    public function __invoke(ListItemWaitlistEntriesRequest $request, Item $itemId): ItemWaitlistEntryList|Refusal
    {
        $caller = Caller::of($request);
        if ($request->state() !== null) {
            $everyone = $this->permissions->holdsForEveryRecord($caller, VisibilityClass::Account->seenWith());
            if ($everyone !== true) {
                $this->after->run(function () use ($caller): void {
                    $this->refusals->refusedPermission($caller->logName());
                });

                return $everyone;
            }
        }
        $page = $this->reader->page($itemId, null, $request->state(), $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new ItemWaitlistEntryList($this->answers->of($page->items, $caller), $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }
}
