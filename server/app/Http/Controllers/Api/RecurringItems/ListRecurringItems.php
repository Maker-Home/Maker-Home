<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\RecurringItems;

use App\Contracts\PermissionAnswer;
use App\Contracts\RateLimits\RefusedPermissions;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\VisibilityClass;
use App\Http\Requests\RecurringItems\ListRecurringItemsRequest;
use App\Http\Resources\RecurringItems\RecurringItem;
use App\Services\Items\Items;
use App\Services\Items\RecurringItemAnswers;
use App\Services\Items\RecurringItemReader;
use App\Services\People\PersonListSight;
use App\Services\RateLimits\AfterTransactions;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Items\RecurringItemFilter;
use App\Support\Refusal;

/**
 * List the holdings of extra items (docs/design.md SVC-7, SVC-12, ADM-1): every holding, the oldest first,
 * by words in its holder's name, by the state it stands at today, by item, by a last paid day before a day, by
 * whether it is included and by who bills it, each with its holder and its unit. Words reach the holder's legal
 * name and email address only for a caller who may search those of everyone, as the list of people's do. A holding whose holder the caller may not be given is left out (SEC-10). Every field of a
 * holding is its holder's account, so a filter is taken only from a caller who sees that class of
 * everyone, as the list of people refuses a filter on a field the caller may not see; the rows of a
 * page are left out after it is read, and its size would otherwise tell how many holdings the filter
 * keeps that the caller is not given. A refusal is counted as a security event.
 */
final readonly class ListRecurringItems
{
    /**
     * @param  RecurringItemReader  $reader  The holdings.
     * @param  Items  $items  The item to keep to.
     * @param  RecurringItemAnswers  $answers  The answer for each.
     * @param  PermissionAnswer  $permissions  Whether the caller sees a holder's account for everyone, as a filter asks.
     * @param  RefusedPermissions  $refusals  Counts a refused filter as a security event.
     * @param  AfterTransactions  $after  Waits for the operation's transaction to end.
     * @param  PersonListSight  $sight  Whether the caller's words reach a holder's legal name and email address.
     */
    public function __construct(
        private RecurringItemReader $reader,
        private Items $items,
        private RecurringItemAnswers $answers,
        private PermissionAnswer $permissions,
        private RefusedPermissions $refusals,
        private AfterTransactions $after,
        private PersonListSight $sight,
    ) {}

    /**
     * One page of the holdings.
     *
     * @param  ListRecurringItemsRequest  $request  The filters and the page.
     * @return Page<RecurringItem>|Refusal A refusal: `permissionMissing` for a filter from a caller who
     *                                     does not see every holder's account, or `secondFactorNeeded`
     *                                     where only their roles would let them and those powers are not
     *                                     live; `unknownReference` naming `itemId` for an item not on file;
     *                                     `malformed` for a cursor this list did not give.
     */
    public function __invoke(ListRecurringItemsRequest $request): Page|Refusal
    {
        $caller = Caller::of($request);
        if ($request->words() !== [] || $request->itemId() !== null || $request->state() !== null || $request->expiringBefore() !== null || $request->included() !== null || $request->billedBy() !== null) {
            $everyone = $this->permissions->holdsForEveryRecord($caller, VisibilityClass::Account->seenWith());
            if ($everyone !== true) {
                $this->after->run(function () use ($caller): void {
                    $this->refusals->refusedPermission($caller->logName());
                });

                return $everyone;
            }
        }
        $itemKey = null;
        if ($request->itemId() !== null) {
            $item = $this->items->find($request->itemId());
            if ($item === null) {
                return new Refusal(RefusalCode::UnknownReference, 'That service was not found.', 'itemId names no service.', ['itemId' => 'No such service.']);
            }
            $itemKey = $item->id;
        }
        $page = $this->reader->page(new RecurringItemFilter(itemKey: $itemKey, state: $request->state(), expiringBefore: $request->expiringBefore(), included: $request->included(), billedBy: $request->billedBy(), words: $request->words(), searchesProfile: $request->words() !== [] && $this->sight->searchesProfile($caller)), $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new Page($this->answers->holdings($page->items), $page->nextCursor);
    }
}
