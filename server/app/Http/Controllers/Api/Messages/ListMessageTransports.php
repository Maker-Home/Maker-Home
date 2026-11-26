<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Messages;

use App\Enums\Broadcasts\BroadcastChannel;
use App\Enums\Integrations\Capability;
use App\Enums\Notifications\Channel;
use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Messages\MessageTransport;
use App\Services\Integrations\PluginRegistry;
use App\Services\Notifications\MessageTransports;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\StandardRefusals;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Notifications\Destination;
use App\Support\Refusal;
use Illuminate\Pagination\Cursor;

/**
 * List the message transports a broadcast or an announcement can go by (docs/design.md MSG-4, MSG-12, INT-13):
 * for a holder of the permission to write a broadcast, who need not be able to see plugins. Each message
 * transport that is on and fits, in name order, with the channels it carries now, as a send would choose
 * it. Nothing is asked of any outside system: the places a transport posts to are its own list,
 * `listSharedPlaces`. Paged by the name it stopped at, sealed as every cursor is.
 */
final readonly class ListMessageTransports
{
    /**
     * @param  PluginRegistry  $registry  The plugins that are on and fit.
     * @param  MessageTransports  $transports  Which transport carries email and text now.
     * @param  CursorPager  $pager  Seals and opens the cursor.
     */
    public function __construct(
        private PluginRegistry $registry,
        private MessageTransports $transports,
        private CursorPager $pager,
    ) {}

    /**
     * One page of the message transports.
     *
     * @param  PagedListRequest  $request  The page.
     * @return Page<MessageTransport>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request): Page|Refusal
    {
        $page = $request->page();
        $after = null;
        if ($page->cursor !== null) {
            $after = $this->pager->open($page->cursor)?->parameter('name');
            if (! is_string($after)) {
                return StandardRefusals::malformed(['cursor' => 'This is not a cursor this list gave.']);
            }
        }
        $all = array_values(array_filter(
            $this->registry->ofCapability(Capability::MessageTransportInterface),
            static fn (InstalledPlugin $plugin): bool => $plugin->recordId !== null,
        ));
        $matching = array_values(array_filter($all, static fn (InstalledPlugin $plugin): bool => $after === null || strcmp($plugin->name(), $after) > 0));
        usort($matching, static fn (InstalledPlugin $one, InstalledPlugin $other): int => strcmp($one->name(), $other->name()));
        $items = array_slice($matching, 0, $page->limit);
        $last = end($items);
        $nextCursor = count($matching) > $page->limit && $last instanceof InstalledPlugin
            ? $this->pager->seal(new Cursor(['name' => $last->name()]))
            : null;
        $byOne = [];
        foreach ([Channel::Email, Channel::Text] as $channel) {
            $byOne[$channel->value] = $this->transports->for($channel, new Destination(null, null, null))?->plugin->recordId;
        }

        return Page::counted(array_map(static fn (InstalledPlugin $plugin): MessageTransport => new MessageTransport(
            $plugin->id,
            $plugin->name(),
            array_values(array_filter(BroadcastChannel::cases(), static fn (BroadcastChannel $channel): bool => array_key_exists($channel->channel()->value, $byOne)
                ? $byOne[$channel->channel()->value] === $plugin->recordId
                : MessageTransports::carries($plugin, $channel->channel()))),
        ), $items), $nextCursor, $page, count($all));
    }
}
