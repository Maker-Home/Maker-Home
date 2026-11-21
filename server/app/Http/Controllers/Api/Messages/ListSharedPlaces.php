<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Messages;

use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\MessageTransportAbility;
use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Messages\MessagePlace;
use App\Services\Integrations\PluginRegistry;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\StandardRefusals;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;
use Illuminate\Pagination\Cursor;

/**
 * List the shared places a post may go to at one message transport (docs/design.md MSG-12, SLK-1): for a
 * holder of the permission to write a blast. The transport is asked now, through the guard that calls
 * every plugin, and names each place as its outside system does, in the order of its settings. A
 * transport that is off, does not fit or is not a message transport is not found; one that posts to no
 * shared place lists none. Paged by the place it stopped at, sealed as every cursor is.
 */
final readonly class ListSharedPlaces
{
    /**
     * @param  PluginRegistry  $registry  The plugins that are on and fit.
     * @param  CursorPager  $pager  Seals and opens the cursor.
     */
    public function __construct(
        private PluginRegistry $registry,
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
        $plugin = null;
        foreach ($this->registry->ofCapability(Capability::MessageTransportInterface) as $handed) {
            $plugin = $handed->id->value === $pluginId->id->value ? $handed : $plugin;
        }
        if ($plugin === null) {
            return StandardRefusals::notFound();
        }
        $page = $request->page();
        $after = null;
        if ($page->cursor !== null) {
            $after = $this->pager->open($page->cursor)?->parameter('place');
            if (! is_string($after)) {
                return StandardRefusals::malformed(['cursor' => 'This is not a cursor this list gave.']);
            }
        }
        if (! $plugin->can(MessageTransportAbility::ToSharedPlace)) {
            return new Page([], null);
        }
        $transport = $this->registry->messageTransport($plugin);
        $places = $transport instanceof Refusal ? $transport : $transport->listPostPlaces();
        if ($places instanceof Refusal) {
            return $places->code === RefusalCode::Unavailable ? $places : new Refusal(RefusalCode::Unavailable, "The {$plugin->name()} plugin cannot list its places now.", 'The plugin refused to list its places.');
        }
        $answered = array_map(MessagePlace::of(...), $places);
        if ($after !== null) {
            $at = array_search($after, array_column($answered, 'place'), true);
            $answered = is_int($at) ? array_slice($answered, $at + 1) : [];
        }
        $items = array_slice($answered, 0, $page->limit);
        $last = end($items);
        $nextCursor = count($answered) > $page->limit && $last instanceof MessagePlace
            ? $this->pager->seal(new Cursor(['place' => $last->place]))
            : null;

        return new Page($items, $nextCursor);
    }
}
