<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Messages;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Messages\MessageDestination;
use App\Services\Notifications\PostDestinations;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;

/**
 * List the destinations a post may go to at one message transport (docs/design.md MSG-12, SLK-1): for a
 * holder of the permission to write a broadcast. The transport is asked now, through the guard that calls
 * every plugin ({@see PostDestinations}), and names each destination as its outside system does, in the
 * transport's order. A transport that is off, does not fit or is not a message transport is not found; one
 * that posts to no destination lists none. A destination with a `pinMaxLength` can be ticked as a pinned
 * destination, where an announcement stays shown until its end. Held whole and paged by the shared pager;
 * where the outside system holds more than the transport lists, the total asked for says it is more.
 */
final readonly class ListDestinations
{
    /**
     * @param  PostDestinations  $destinations  The destinations the transport lists now.
     * @param  CursorPager  $pager  Pages the list.
     */
    public function __construct(
        private PostDestinations $destinations,
        private CursorPager $pager,
    ) {}

    /**
     * One page of the transport's destinations.
     *
     * @param  PagedListRequest  $request  The page.
     * @param  InstalledPlugin  $pluginId  The plugin the path named.
     * @return Page<MessageDestination>|Refusal A refusal with code `notFound` for a plugin that is not a message
     *                                          transport that is on and fits; `invalidArgument` for a cursor this list
     *                                          did not give; `unavailable` when the transport cannot tell now.
     */
    public function __invoke(PagedListRequest $request, InstalledPlugin $pluginId): Page|Refusal
    {
        $page = $request->page();
        $listed = $this->destinations->listed($pluginId->id);
        if ($listed instanceof Refusal) {
            return $listed;
        }

        return $this->pager->slice(array_map(MessageDestination::of(...), $listed->destinations), $page, static fn (MessageDestination $destination): string => $destination->destination, $listed->more, 'destinations');
    }
}
