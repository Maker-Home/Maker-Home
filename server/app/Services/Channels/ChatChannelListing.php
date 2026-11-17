<?php

declare(strict_types=1);

namespace App\Services\Channels;

use App\Contracts\Capabilities\MessagePlace;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\MessageTransportAbility;
use App\Enums\Integrations\PluginWork;
use App\Http\Resources\Channels\ChatChannel;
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
 * channel with whether it is automatic here already.
 *
 * A chat service pages its channels in its own sizes, so a page here is filled from as many of its pages
 * as it takes, at most {@see MOST_CALLS} calls, and the cursor given out is where it stopped: the
 * transport, the chat service's own cursor of the page it was reading, and how many of that page were
 * given, sealed as every cursor is. A page can hold fewer than asked, or none, and still have a next one.
 */
final readonly class ChatChannelListing
{
    /** The most calls to chat services one page makes. */
    public const int MOST_CALLS = 10;

    /**
     * @param  PluginRegistry  $registry  The chat transports.
     * @param  AutomaticChannels  $channels  Which channels are automatic already.
     * @param  CursorPager  $pager  Seals and opens the cursor.
     */
    public function __construct(
        private PluginRegistry $registry,
        private AutomaticChannels $channels,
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
        [$index, $at, $skip] = [0, null, 0];
        if ($page->cursor !== null) {
            $opened = $this->open($page->cursor, $transports);
            if ($opened === null) {
                return StandardRefusals::malformed(['cursor' => 'This is not a cursor this list gave out.']);
            }
            [$index, $at, $skip] = $opened;
        }
        $items = [];
        for ($calls = 0; $index < count($transports) && $calls < self::MOST_CALLS && count($items) < $page->limit; $calls++) {
            $plugin = $transports[$index];
            $transport = $this->registry->messageTransport($plugin);
            $read = $transport instanceof Refusal ? $transport : $transport->listPlaces($at);
            if ($read instanceof Refusal) {
                return AutomaticChannels::unavailable($plugin);
            }
            $places = array_slice($read->places, $skip);
            $taken = array_slice($places, 0, $page->limit - count($items));
            $automatic = $this->channels->atPlaces((int) $plugin->recordId, array_map(static fn (MessagePlace $place): string => $place->place, $taken));
            foreach ($taken as $place) {
                $items[] = new ChatChannel($plugin->id, $place->place, $place->name, $place->private, isset($automatic[$place->place]) ? self::id($automatic[$place->place]) : null);
            }
            if (count($taken) < count($places)) {
                $skip += count($taken);

                break;
            }
            [$index, $at, $skip] = $read->nextCursor === null ? [$index + 1, null, 0] : [$index, $read->nextCursor, 0];
        }
        $next = $index < count($transports) ? $this->pager->seal(new Cursor(['pluginId' => $transports[$index]->id->value, 'at' => $at ?? '', 'skip' => (string) $skip])) : null;

        return new Page($items, $next);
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
            if ($plugin === null || $plugin->manifest->capability !== Capability::MessageTransportInterface || ! PluginWork::New->allowedIn($plugin->state) || ! $keeps($plugin)) {
                return AutomaticChannels::unknownReference('pluginId', 'No chat plugin in use that keeps channels has that id.');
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
     * An automatic channel's public id as it is kept.
     *
     * @param  string  $publicId  The id.
     *
     * @throws \LogicException When it is not one, which no record holds.
     */
    private static function id(string $publicId): PublicId
    {
        $id = PublicId::fromText($publicId);

        return $id instanceof PublicId ? $id : throw new \LogicException('An automatic channel has a public id.');
    }
}
