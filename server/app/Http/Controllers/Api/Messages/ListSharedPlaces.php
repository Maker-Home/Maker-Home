<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Messages;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Messages\MessagePlace;
use App\Services\Notifications\PostDestinations;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;

/**
 * List the shared places a post may go to at one message transport (docs/design.md MSG-12, SLK-1): for a
 * holder of the permission to write a broadcast. The transport is asked now, through the guard that calls
 * every plugin ({@see PostDestinations}), and names each place as its outside system does, in the order of its settings. A
 * transport that is off, does not fit or is not a message transport is not found; one that posts to no
 * shared place lists none. A place with a `persistentMost` can be ticked as a persistent place, where an
 * announcement stays shown until its end. Held whole and paged by the shared pager.
 */
final readonly class ListSharedPlaces
{
    /**
     * @param  PostDestinations  $destinations  The places the transport lists now.
     * @param  CursorPager  $pager  Pages the list.
     */
    public function __construct(
        private PostDestinations $destinations,
        private CursorPager $pager,
    ) {}

    /**
     * One page of the transport's places.
     *
     * @param  PagedListRequest  $request  The page.
     * @param  InstalledPlugin  $pluginId  The plugin the path named.
     * @return Page<MessagePlace>|Refusal A refusal with code `notFound` for a plugin that is not a message
     *                                    transport that is on and fits; `invalidArgument` for a cursor this list
     *                                    did not give; `unavailable` when the transport cannot tell now.
     */
    public function __invoke(PagedListRequest $request, InstalledPlugin $pluginId): Page|Refusal
    {
        $page = $request->page();
        $destinations = $this->destinations->list($pluginId->id);
        if ($destinations instanceof Refusal) {
            return $destinations;
        }

        return $this->pager->slice(array_map(MessagePlace::of(...), $destinations), $page, static fn (MessagePlace $place): string => $place->place, boundTo: 'sharedPlaces');
    }
}
