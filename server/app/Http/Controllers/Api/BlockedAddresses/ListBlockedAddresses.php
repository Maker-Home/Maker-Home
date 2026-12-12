<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\BlockedAddresses;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\RateLimits\BlockedAddress;
use App\Http\Resources\RateLimits\BlockedAddressList;
use App\Models\RateLimits\BlockedAddress as BlockedAddressRecord;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\RateLimits\BlockedAddresses;
use App\Support\Refusal;

/**
 * List the blocked addresses (docs/design.md SEC-7): the blocks that hold now, the newest first.
 */
final readonly class ListBlockedAddresses
{
    /**
     * @param  BlockedAddresses  $blocks  The blocks.
     * @param  IntegrationKeyService  $keys  The integration key that made a block, where a key did.
     */
    public function __construct(
        private BlockedAddresses $blocks,
        private IntegrationKeyService $keys,
    ) {}

    /**
     * One page of the blocks.
     *
     * @param  PagedListRequest  $request  The page.
     * @return BlockedAddressList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request): BlockedAddressList|Refusal
    {
        $page = $this->blocks->page($request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        $keyIds = $this->keys->referencesOf(array_map(static fn (BlockedAddressRecord $block): ?int => $block->blocked_by_integration_key_id, $page->items));

        return new BlockedAddressList(array_map(static fn (BlockedAddressRecord $block): BlockedAddress => BlockedAddress::of($block, $block->blocked_by_integration_key_id === null ? null : ($keyIds[$block->blocked_by_integration_key_id] ?? null)), $page->items), $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }
}
