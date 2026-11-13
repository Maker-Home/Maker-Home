<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\RateLimits;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\RateLimits\BlockedAddress;
use App\Http\Resources\RateLimits\BlockedAddressList;
use App\Services\RateLimits\BlockedAddresses;
use App\Support\Refusal;

/**
 * List the blocked addresses (docs/design.md SEC-7): the blocks that hold now, the newest first.
 */
final readonly class ListBlockedAddresses
{
    /**
     * @param  BlockedAddresses  $blocks  The blocks.
     */
    public function __construct(private BlockedAddresses $blocks) {}

    /**
     * One page of the blocks.
     *
     * @param  PagedListRequest  $request  The page.
     * @return BlockedAddressList|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request): BlockedAddressList|Refusal
    {
        $page = $this->blocks->page($request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new BlockedAddressList(array_map(BlockedAddress::of(...), $page->items), $page->nextCursor);
    }
}
