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
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;

/**
 * List the chat transports a person's account can be tied at (docs/design.md SLK-2, W-60): for a holder
 * of the permission to tie one, who need not be able to see plugins. Each installed message transport
 * that carries chat and has a record, in name order, with whether it takes a new tie now, which is the
 * tie's own answer. Held whole and paged by the shared pager.
 */
final readonly class ListChatTransports
{
    /**
     * @param  PluginRegistry  $registry  The installed plugins.
     * @param  ChatAccountService  $accounts  Whether a transport takes a tie.
     * @param  CursorPager  $pager  Pages the list.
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
     * @return Page<ChatTransport>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request): Page|Refusal
    {
        $page = $request->page();
        $matching = array_values(array_filter(
            $this->registry->installed(),
            static fn (InstalledPlugin $plugin): bool => $plugin->recordId !== null
                && $plugin->manifest->capability === Capability::MessageTransportInterface
                && MessageTransports::carries($plugin, Channel::ChatDirectMessage),
        ));
        usort($matching, static fn (InstalledPlugin $one, InstalledPlugin $other): int => strcmp($one->name(), $other->name()));
        $sliced = $this->pager->slice($matching, $page, static fn (InstalledPlugin $plugin): string => $plugin->name(), boundTo: 'chatTransports');
        if ($sliced instanceof Refusal) {
            return $sliced;
        }

        return $sliced->withItems(array_map(fn (InstalledPlugin $plugin): ChatTransport => new ChatTransport(
            $plugin->id,
            $plugin->name(),
            $plugin->state,
            $this->accounts->takesTies($plugin),
            $plugin->can(MessageTransportAbility::FindsAccountByEmail),
        ), $sliced->items));
    }
}
