<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\DirectorySyncs;

use App\Enums\Integrations\Capability;
use App\Enums\Integrations\MessageTransportAbility;
use App\Http\Requests\PagedListRequest;
use App\Http\Resources\DirectorySyncs\DirectorySyncTransport;
use App\Services\Integrations\PluginRegistry;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;

/**
 * List the chat transports a directory sync can be made at (docs/design.md SLK-4): for a holder of the
 * permission to view directory syncs, so a screen names the chat service and offers a choice of them. Each
 * chat plugin in use that declares it adds and removes people in its channels, the same test making a
 * directory sync makes, in name order. Held whole and paged by the shared pager. It asks
 * no outside system.
 */
final readonly class ListDirectorySyncTransports
{
    /**
     * @param  PluginRegistry  $registry  The installed plugins.
     * @param  CursorPager  $pager  Pages the list.
     */
    public function __construct(
        private PluginRegistry $registry,
        private CursorPager $pager,
    ) {}

    /**
     * One page of the chat transports.
     *
     * @param  PagedListRequest  $request  The page.
     * @return Page<DirectorySyncTransport>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request): Page|Refusal
    {
        $page = $request->page();
        $all = array_values(array_filter(
            $this->registry->ofCapability(Capability::MessageTransportInterface),
            static fn (InstalledPlugin $plugin): bool => $plugin->recordId !== null
                && $plugin->can(MessageTransportAbility::ManagesChatChannelMembers),
        ));
        usort($all, static fn (InstalledPlugin $one, InstalledPlugin $other): int => strcmp($one->name(), $other->name()));
        $sliced = $this->pager->slice($all, $page, static fn (InstalledPlugin $plugin): string => $plugin->name(), boundTo: 'directorySyncTransports');
        if ($sliced instanceof Refusal) {
            return $sliced;
        }

        return $sliced->withItems(array_map(static fn (InstalledPlugin $plugin): DirectorySyncTransport => new DirectorySyncTransport($plugin->id, $plugin->name()), $sliced->items));
    }
}
