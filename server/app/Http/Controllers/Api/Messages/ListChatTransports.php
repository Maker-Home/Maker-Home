<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Messages;

use App\Enums\Integrations\Capability;
use App\Enums\Integrations\MessageTransportAbility;
use App\Enums\Notifications\Channel;
use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Messages\ChatTransport;
use App\Services\Integrations\PluginRegistry;
use App\Services\Notifications\ChatAccountService;
use App\Services\Notifications\MessageTransports;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\StandardRefusals;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;
use Illuminate\Pagination\Cursor;

/**
 * List the chat transports a person's account can be tied at (docs/design.md SLK-2, W-60): for a holder
 * of the permission to tie one, who need not be able to see plugins. Each installed message transport
 * that carries chat and has a record, in name order, with whether it takes a new tie now, which is the
 * tie's own answer. Paged by the name it stopped at, sealed as every cursor is.
 */
final readonly class ListChatTransports
{
    /**
     * @param  PluginRegistry  $registry  The installed plugins.
     * @param  ChatAccountService  $accounts  Whether a transport takes a tie.
     * @param  CursorPager  $pager  Seals and opens the cursor.
     */
    public function __construct(
        private PluginRegistry $registry,
        private ChatAccountService $accounts,
        private CursorPager $pager,
    ) {}

    /**
     * One page of the chat transports.
     *
     * @param  PagedListRequest  $request  The page.
     * @return Page<ChatTransport>|Refusal A refusal with code `malformed` for a cursor this list did not give.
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
        $matching = array_values(array_filter(
            $this->registry->installed(),
            static fn (InstalledPlugin $plugin): bool => $plugin->recordId !== null
                && $plugin->manifest->capability === Capability::MessageTransportInterface
                && MessageTransports::carries($plugin, Channel::ChatDirectMessage),
        ));
        $whole = count($matching);
        $matching = array_values(array_filter($matching, static fn (InstalledPlugin $plugin): bool => $after === null || strcmp($plugin->name(), $after) > 0));
        $items = array_slice($matching, 0, $page->limit);
        $last = end($items);
        $nextCursor = count($matching) > $page->limit && $last instanceof InstalledPlugin
            ? $this->pager->seal(new Cursor(['name' => $last->name()]))
            : null;

        return Page::counted(array_map(fn (InstalledPlugin $plugin): ChatTransport => new ChatTransport(
            $plugin->id,
            $plugin->name(),
            $plugin->state,
            $this->accounts->takesTies($plugin),
            $plugin->can(MessageTransportAbility::FindsAccountByEmail),
        ), $items), $nextCursor, $page, $whole);
    }
}
