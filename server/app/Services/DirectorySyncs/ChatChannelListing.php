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
use App\Support\Integrations\InstalledPlugin;
use App\Support\PublicId;
use App\Support\Refusal;

/**
 * The channels the chat transports in use can keep the members of (docs/design.md SLK-4, D288), for a
 * form that picks one: each transport's in the chat service's own order, the transports by name, each
 * channel with whether it is synced here already.
 *
 * The list is what one request may read of the chat services: their pages, in order, to {@see MOST_CALLS}
 * calls. It is read whole and paged by the shared pager (API-5), so every page but the last is full. Where
 * a chat service still gave a cursor at the last call, the list's total says it holds more; nothing pages
 * past it.
 */
final readonly class ChatChannelListing
{
    /** The most calls to chat services one request makes. */
    public const int MOST_CALLS = 10;

    /**
     * @param  PluginRegistry  $registry  The chat transports.
     * @param  DirectorySyncs  $channels  Which channels are synced already.
     * @param  CursorPager  $pager  Pages the list.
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
        $read = $this->whole($transports);
        if ($read instanceof Refusal) {
            return $read;
        }
        [$whole, $more] = $read;
        $sliced = $this->pager->slice($whole, $page, static fn (array $one): string => $transports[$one[0]]->id->value.' '.$one[1]->place, $more, 'chatChannels');
        if ($sliced instanceof Refusal) {
            return $sliced;
        }

        return $sliced->withItems($this->items($transports, $sliced->items));
    }

    /**
     * Every channel of the transports that one request may read, in order: each with the transport's
     * place in the list, and whether a chat service still had more at the last call.
     *
     * @param  list<InstalledPlugin>  $transports  The transports listed.
     * @return array{0: list<array{0: int, 1: MessagePlace}>, 1: bool}|Refusal A refusal with code `unavailable` when a chat service cannot be asked now.
     */
    private function whole(array $transports): array|Refusal
    {
        $whole = [];
        [$index, $at] = [0, null];
        for ($calls = 0; $index < count($transports); $calls++) {
            if ($calls >= self::MOST_CALLS) {
                return [$whole, true];
            }
            $read = $this->read($transports[$index], $at);
            if ($read instanceof Refusal) {
                return $read;
            }
            foreach ($read->places as $one) {
                $whole[] = [$index, $one];
            }
            [$index, $at] = $read->nextCursor === null ? [$index + 1, null] : [$index, $read->nextCursor];
        }

        return [$whole, false];
    }

    /**
     * One page of a transport's channels from its chat service.
     *
     * @param  InstalledPlugin  $plugin  The transport.
     * @param  ?string  $at  The chat service's cursor; null for its first page.
     * @return MessagePlacePage|Refusal A refusal with code `unavailable` when the chat service cannot be asked now.
     */
    private function read(InstalledPlugin $plugin, ?string $at): MessagePlacePage|Refusal
    {
        $transport = $this->registry->messageTransport($plugin);
        $read = $transport instanceof Refusal ? $transport : $transport->listPlaces($at);

        return $read instanceof Refusal ? DirectorySyncs::unavailable($plugin) : $read;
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
