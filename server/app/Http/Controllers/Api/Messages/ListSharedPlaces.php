<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Messages;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Messages\MessagePlace;
use App\Services\Notifications\PostPlaces;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\StandardRefusals;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;
use Illuminate\Pagination\Cursor;

/**
 * List the shared places a post may go to at one message transport (docs/design.md MSG-12, SLK-1): for a
 * holder of the permission to write a broadcast. The transport is asked now, through the guard that calls
 * every plugin ({@see PostPlaces}), and names each place as its outside system does, in the order of its settings. A
 * transport that is off, does not fit or is not a message transport is not found; one that posts to no
 * shared place lists none. A place with a `persistentMost` can be ticked as a persistent place, where an
 * announcement stays shown until its end. Paged by the place it stopped at, sealed as every cursor is.
 */
final readonly class ListSharedPlaces
{
    /**
     * @param  PostPlaces  $places  The places the transport lists now.
     * @param  CursorPager  $pager  Seals and opens the cursor.
     */
    public function __construct(
        private PostPlaces $places,
        private CursorPager $pager,
    ) {}

    /**
     * One page of the transport's places.
     *
     * @param  PagedListRequest  $request  The page.
     * @param  InstalledPlugin  $pluginId  The plugin the path named.
     * @return Page<MessagePlace>|Refusal A refusal with code `notFound` for a plugin that is not a message
     *                                    transport that is on and fits; `malformed` for a cursor this list
     *                                    did not give; `unavailable` when the transport cannot tell now.
     */
    public function __invoke(PagedListRequest $request, InstalledPlugin $pluginId): Page|Refusal
    {
        $page = $request->page();
        $after = null;
        if ($page->cursor !== null) {
            $after = $this->pager->open($page->cursor)?->parameter('place');
            if (! is_string($after)) {
                return StandardRefusals::malformed(['cursor' => 'This is not a cursor this list gave.']);
            }
        }
        $places = $this->places->of($pluginId->id);
        if ($places instanceof Refusal) {
            return $places;
        }
        $answered = array_map(MessagePlace::of(...), $places);
        $whole = count($answered);
        if ($after !== null) {
            $at = array_search($after, array_column($answered, 'place'), true);
            $answered = is_int($at) ? array_slice($answered, $at + 1) : [];
        }
        $items = array_slice($answered, 0, $page->limit);
        $last = end($items);
        $nextCursor = count($answered) > $page->limit && $last instanceof MessagePlace
            ? $this->pager->seal(new Cursor(['place' => $last->place]))
            : null;

        return Page::counted($items, $nextCursor, $page, $whole);
    }
}
