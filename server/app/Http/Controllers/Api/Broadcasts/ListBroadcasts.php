<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Broadcasts;

use App\Http\Requests\Broadcasts\ListBroadcastsRequest;
use App\Http\Resources\Broadcasts\Broadcast;
use App\Services\Broadcasts\BroadcastRepository;
use App\Services\Broadcasts\BroadcastResources;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List the broadcasts, the newest first, of one status where one is asked (docs/design.md MSG-4): the admins'
 * table of broadcasts, each with its status and its results now. A row leaves out the broadcast's lists and its
 * shared places, which its read gives.
 */
final readonly class ListBroadcasts
{
    /**
     * @param  BroadcastRepository  $broadcasts  The broadcasts.
     * @param  BroadcastResources  $resources  The answer for each.
     */
    public function __construct(
        private BroadcastRepository $broadcasts,
        private BroadcastResources $resources,
    ) {}

    /**
     * One page of them.
     *
     * @param  ListBroadcastsRequest  $request  The filter and the page.
     * @return Page<Broadcast>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(ListBroadcastsRequest $request): Page|Refusal
    {
        $page = $this->broadcasts->page($request->page(), $request->status());
        if ($page instanceof Refusal) {
            return $page;
        }

        return $page->withItems($this->resources->rows($page->items, Caller::of($request)));
    }
}
