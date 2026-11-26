<?php

declare(strict_types=1);

namespace App\Services\DirectorySyncs;

use App\Contracts\Capabilities\MessagePlace;
use App\Contracts\Capabilities\MessagePlacePage;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\MessageTransportAbility;
use App\Enums\Integrations\PluginState;
use App\Http\Resources\DirectorySyncs\ChatChannel;
use App\Services\Integrations\PluginRegistry;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Api\StandardRefusals;
use App\Support\Integrations\InstalledPlugin;
use App\Support\PublicId;
use App\Support\Refusal;
use Illuminate\Pagination\Cursor;

/**
 * The channels the chat transports in use can keep the members of (docs/design.md SLK-4, D288), for a
 * form that picks one: each transport's in the chat service's own order, the transports by name, each
 * channel with whether it is synced here already.
 *
 * A request reads the list whole where every transport's channels end within {@see MOST_CALLS} calls to
 * the chat services: the cursor then says where the page starts, and the page is cut (API-5), so every
 * page but the last is full. Where they do not end within that, the list pages as the chat services do: a
 * page is filled from as many of their pages as it takes, at most {@see MOST_CALLS} calls, the pages the
 * whole read already made counted and not asked again, and it can hold fewer than asked, or none, and
 * still have a next one. Either way the cursor given out is where the page stopped: the transport, the
 * chat service's own cursor of the page it was reading, and how many of that page were given, sealed as
 * every cursor is.
 */
final readonly class ChatChannelListing
{
    /** The most calls to chat services one page makes, reading the list whole, and again paging it. */
    public const int MOST_CALLS = 10;

    /**
     * @param  PluginRegistry  $registry  The chat transports.
     * @param  DirectorySyncs  $channels  Which channels are synced already.
     * @param  CursorPager  $pager  Seals and opens the cursor.
     */
    public function __construct(
        private PluginRegistry $registry,
        private DirectorySyncs $channels,
        private CursorPager $pager,
    ) {}

    /**
     * One page of the channels.
     *
     * @param  PageRequest  $page  The page.
     * @param  ?string  $pluginId  Only this transport's; null for every one in use that keeps channels' members.
     * @return Page<ChatChannel>|Refusal A refusal with code `unknownReference` naming `pluginId` for one that
     *                                   is not a chat transport in use that keeps channels' members;
     *                                   `malformed` for a cursor this list did not give; `unavailable` when a
     *                                   chat service cannot be asked now.
     */
    public function page(PageRequest $page, ?string $pluginId): Page|Refusal
    {
        $transports = $this->transports($pluginId);
        if ($transports instanceof Refusal) {
            return $transports;
        }
        $from = [0, null, 0];
        if ($page->cursor !== null) {
            $opened = $this->open($page->cursor, $transports);
            if ($opened === null) {
                return StandardRefusals::malformed(['cursor' => 'This is not a cursor this list gave out.']);
            }
            $from = $opened;
        }
        $reads = [];
        $whole = $this->whole($transports, $reads);
        if ($whole instanceof Refusal) {
            return $whole;
        }
        $start = $whole === null ? null : self::startOf($whole, $from);
        if ($whole === null || $start === null) {
            return $this->paged($transports, $from, $page->limit, $reads);
        }
        $taken = array_slice($whole, $start, $page->limit);
        $after = $whole[$start + $page->limit] ?? null;
        $next = $after === null ? null : $this->seal($transports, $after[0], $after[1], $after[2]);

        return Page::counted($this->items($transports, array_map(static fn (array $one): array => [$one[0], $one[3]], $taken)), $next, $page, count($whole));
    }

    /**
     * Every channel of the transports, in order, where their lists end within {@see MOST_CALLS} calls:
     * each with the transport's place in the list, the chat service's cursor of the page it is on, its
     * place on that page, and the channel.
     *
     * @param  list<InstalledPlugin>  $transports  The transports listed.
     * @param  array<string, MessagePlacePage>  $reads  The pages read in this request, by transport and cursor; filled here.
     * @return list<array{0: int, 1: ?string, 2: int, 3: MessagePlace}>|Refusal|null Null where the lists do not end within the calls;
     *                                                                               a refusal with code `unavailable` when a chat service cannot be asked now.
     */
    private function whole(array $transports, array &$reads): array|Refusal|null
    {
        $whole = [];
        [$index, $at] = [0, null];
        for ($calls = 0; $index < count($transports); $calls++) {
            if ($calls >= self::MOST_CALLS) {
                return null;
            }
            $read = $this->read($transports[$index], $index, $at, $reads);
            if ($read instanceof Refusal) {
                return $read;
            }
            foreach ($read->places as $place => $one) {
                $whole[] = [$index, $at, $place, $one];
            }
            [$index, $at] = $read->nextCursor === null ? [$index + 1, null] : [$index, $read->nextCursor];
        }

        return $whole;
    }

    /**
     * Where in the whole list a page starts: the channel the cursor names; null where no channel is at
     * that place, so the list pages from it as the chat service does.
     *
     * @param  list<array{0: int, 1: ?string, 2: int, 3: MessagePlace}>  $whole  The whole list.
     * @param  array{0: int, 1: ?string, 2: int}  $from  The transport's place, the chat service's cursor, and the place on its page.
     */
    private static function startOf(array $whole, array $from): ?int
    {
        if ($from === [0, null, 0]) {
            return 0;
        }
        foreach ($whole as $place => [$index, $at, $onPage]) {
            if ([$index, $at, $onPage] === $from) {
                return $place;
            }
        }

        return null;
    }

    /**
     * One page as the chat services page: filled from as many of their pages as it takes, at most
     * {@see MOST_CALLS}, from where the cursor says.
     *
     * @param  list<InstalledPlugin>  $transports  The transports listed.
     * @param  array{0: int, 1: ?string, 2: int}  $from  Where the page starts.
     * @param  int  $limit  The most channels.
     * @param  array<string, MessagePlacePage>  $reads  The pages read in this request already, by transport and cursor.
     * @return Page<ChatChannel>|Refusal A refusal with code `unavailable` when a chat service cannot be asked now.
     *                                   The page has no total: the chat services give no count, and their
     *                                   lists were not read to their end.
     */
    private function paged(array $transports, array $from, int $limit, array &$reads): Page|Refusal
    {
        [$index, $at, $skip] = $from;
        $taken = [];
        for ($calls = 0; $index < count($transports) && $calls < self::MOST_CALLS && count($taken) < $limit; $calls++) {
            $read = $this->read($transports[$index], $index, $at, $reads);
            if ($read instanceof Refusal) {
                return $read;
            }
            $places = array_slice($read->places, $skip);
            $some = array_slice($places, 0, $limit - count($taken));
            foreach ($some as $place) {
                $taken[] = [$index, $place];
            }
            if (count($some) < count($places)) {
                $skip += count($some);

                break;
            }
            [$index, $at, $skip] = $read->nextCursor === null ? [$index + 1, null, 0] : [$index, $read->nextCursor, 0];
        }
        $next = $index < count($transports) ? $this->seal($transports, $index, $at, $skip) : null;

        return new Page($this->items($transports, $taken), $next, null, null);
    }

    /**
     * One page of a transport's channels from its chat service, or the page read already in this request.
     *
     * @param  InstalledPlugin  $plugin  The transport.
     * @param  int  $index  Its place in the list.
     * @param  ?string  $at  The chat service's cursor; null for its first page.
     * @param  array<string, MessagePlacePage>  $reads  The pages read in this request, by transport and cursor; the page is added.
     * @return MessagePlacePage|Refusal A refusal with code `unavailable` when the chat service cannot be asked now.
     */
    private function read(InstalledPlugin $plugin, int $index, ?string $at, array &$reads): MessagePlacePage|Refusal
    {
        $key = $index.' '.($at ?? '');
        if (isset($reads[$key])) {
            return $reads[$key];
        }
        $transport = $this->registry->messageTransport($plugin);
        $read = $transport instanceof Refusal ? $transport : $transport->listPlaces($at);
        if ($read instanceof Refusal) {
            return DirectorySyncs::unavailable($plugin);
        }

        return $reads[$key] = $read;
    }

    /**
     * The channels of a page, each with whether it is synced here already: one read of the synced
     * channels for each transport on the page.
     *
     * @param  list<InstalledPlugin>  $transports  The transports listed.
     * @param  list<array{0: int, 1: MessagePlace}>  $taken  The channels, each with its transport's place in the list.
     * @return list<ChatChannel>
     */
    private function items(array $transports, array $taken): array
    {
        $places = [];
        foreach ($taken as [$index, $place]) {
            $places[$index][] = $place->place;
        }
        $synced = [];
        foreach ($places as $index => $ofOne) {
            $synced[$index] = $this->channels->atPlaces((int) $transports[$index]->recordId, $ofOne);
        }
        $items = [];
        foreach ($taken as [$index, $place]) {
            $plugin = $transports[$index];
            $sync = $synced[$index][$place->place] ?? null;
            $items[] = new ChatChannel($plugin->id, $plugin->name(), $place->place, $place->name, $place->private, $sync === null ? null : self::id($sync));
        }

        return $items;
    }

    /**
     * The cursor of the place a page stopped at.
     *
     * @param  list<InstalledPlugin>  $transports  The transports listed.
     * @param  int  $index  The transport's place in the list.
     * @param  ?string  $at  The chat service's cursor of the page it was reading; null for its first.
     * @param  int  $skip  How many of that page were given.
     */
    private function seal(array $transports, int $index, ?string $at, int $skip): string
    {
        return $this->pager->seal(new Cursor(['pluginId' => $transports[$index]->id->value, 'at' => $at ?? '', 'skip' => (string) $skip]));
    }

    /**
     * The transports listed: the one asked for, or every one in use that keeps channels' members, by name.
     *
     * @param  ?string  $pluginId  The one asked for; null for every one.
     * @return list<InstalledPlugin>|Refusal
     */
    private function transports(?string $pluginId): array|Refusal
    {
        $keeps = static fn (InstalledPlugin $plugin): bool => $plugin->recordId !== null && $plugin->can(MessageTransportAbility::KeepsPlaceMembers);
        if ($pluginId !== null) {
            $plugin = $this->registry->find($pluginId);
            if ($plugin === null || $plugin->manifest->capability !== Capability::MessageTransportInterface || $plugin->state !== PluginState::InUse || ! $keeps($plugin)) {
                return DirectorySyncs::unknownReference('pluginId', 'No chat plugin in use that keeps channels has that id.');
            }

            return [$plugin];
        }
        $plugins = array_values(array_filter($this->registry->ofCapability(Capability::MessageTransportInterface), $keeps));
        usort($plugins, static fn (InstalledPlugin $one, InstalledPlugin $other): int => strcmp($one->name(), $other->name()) ?: strcmp($one->id->value, $other->id->value));

        return $plugins;
    }

    /**
     * Where a cursor says the list stopped; null for one this list did not give.
     *
     * @param  string  $sealed  The cursor as sent.
     * @param  list<InstalledPlugin>  $transports  The transports listed.
     * @return ?array{0: int, 1: ?string, 2: int} The transport's place in the list, the chat service's cursor, and how many of its page were given.
     */
    private function open(string $sealed, array $transports): ?array
    {
        $cursor = $this->pager->open($sealed);
        $pluginId = $cursor?->parameter('pluginId');
        $at = $cursor?->parameter('at');
        $skip = $cursor?->parameter('skip');
        if (! is_string($pluginId) || ! is_string($at) || ! is_string($skip) || ! ctype_digit($skip)) {
            return null;
        }
        foreach ($transports as $index => $plugin) {
            if ($plugin->id->value === $pluginId) {
                return [$index, $at === '' ? null : $at, (int) $skip];
            }
        }

        return null;
    }

    /**
     * A directory sync's public id as it is kept.
     *
     * @param  string  $publicId  The id.
     *
     * @throws \LogicException When it is not one, which no record holds.
     */
    private static function id(string $publicId): PublicId
    {
        $id = PublicId::fromText($publicId);

        return $id instanceof PublicId ? $id : throw new \LogicException('A directory sync has a public id.');
    }
}
