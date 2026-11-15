<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Claims;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Claims\ClaimStateEntry;
use App\Http\Resources\Claims\ClaimStateList;
use App\Services\Claims\ClaimInvitations;
use App\Services\Permissions\HoldingNames;
use App\Support\Api\Caller;
use App\Support\Claims\ClaimStateView;
use App\Support\Refusal;

/**
 * List where each person the move brought stands in claiming their record (docs/design.md MIG-4, W-72):
 * claimed, invited, link run out, not invited, or held back and why, oldest record first. A row names
 * its person whole, so a person whose name the caller may not see is in no page and no count: the
 * people are kept to those the caller may name before the page is cut (R129).
 */
final readonly class ListClaimStates
{
    /**
     * @param  ClaimInvitations  $invitations  Where each person stands.
     * @param  HoldingNames  $names  Whose rows the caller may be given.
     */
    public function __construct(
        private ClaimInvitations $invitations,
        private HoldingNames $names,
    ) {}

    /**
     * One page.
     *
     * @param  PagedListRequest  $request  The page.
     * @return ClaimStateList|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request): ClaimStateList|Refusal
    {
        $page = $this->invitations->page($request->page(), $this->names->shownTo(Caller::of($request)));
        if ($page instanceof Refusal) {
            return $page;
        }

        return new ClaimStateList(array_map(static fn (ClaimStateView $view): ClaimStateEntry => ClaimStateEntry::of($view), $page->items), $page->nextCursor);
    }
}
