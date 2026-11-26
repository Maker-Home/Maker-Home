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
use App\Support\Api\StandardRefusals;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;
use Illuminate\Pagination\Cursor;

/**
 * List the chat transports a directory sync can be made at (docs/design.md SLK-4): for a holder of the
 * permission to view directory syncs, so a screen names the chat service and offers a choice of them. Each
 * chat plugin in use that declares it adds and removes people in its channels, the same test making a
 * directory sync makes, in name order. Paged by the name it stopped at, sealed as every cursor is. It asks
 * no outside system.
 */
final readonly class ListDirectorySyncTransports
{
    /**
     * @param  PluginRegistry  $registry  The installed plugins.
     * @param  CursorPager  $pager  Seals and opens the cursor.
     */
    public function __construct(
        private PluginRegistry $registry,
        private CursorPager $pager,
    ) {}

    /**
     * One page of the chat transports.
     *
     * @param  PagedListRequest  $request  The page.
     * @return Page<DirectorySyncTransport>|Refusal A refusal with code `malformed` for a cursor this list did not give.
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
            static fn (InstalledPlugin $plugin): bool => $plugin->recordId !== null
                && $plugin->can(MessageTransportAbility::KeepsPlaceMembers),
        ));
        $matching = array_values(array_filter($all, static fn (InstalledPlugin $plugin): bool => $after === null || strcmp($plugin->name(), $after) > 0));
        usort($matching, static fn (InstalledPlugin $one, InstalledPlugin $other): int => strcmp($one->name(), $other->name()));
        $items = array_slice($matching, 0, $page->limit);
        $last = end($items);
        $nextCursor = count($matching) > $page->limit && $last instanceof InstalledPlugin
            ? $this->pager->seal(new Cursor(['name' => $last->name()]))
            : null;

        return Page::counted(array_map(static fn (InstalledPlugin $plugin): DirectorySyncTransport => new DirectorySyncTransport($plugin->id, $plugin->name()), $items), $nextCursor, $page, count($all));
    }
}
