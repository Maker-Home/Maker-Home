<?php

declare(strict_types=1);

namespace App\Services\DirectorySyncs;

use App\Contracts\Capabilities\MessageDestination;
use App\Contracts\Capabilities\MessageDestinationPage;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\MessageTransportAbility;
use App\Enums\Integrations\PluginState;
use App\Http\Resources\DirectorySyncs\ChatChannel;
use App\Http\Resources\DirectorySyncs\ChatChannelList;
use App\Http\Resources\Reference;
use App\Services\Integrations\PluginRegistry;
use App\Support\Api\CursorPager;
use App\Support\Api\PageRequest;
use App\Support\Integrations\InstalledPlugin;
use App\Support\PublicId;
use App\Support\Refusal;

/**
 * The channels the chat transports in use can keep the members of (SLK-4), for
 * choosing one: each transport's in the chat service's own order, the transports by name, each
 * channel with whether it is synced here already.
 *
 * The list is what one request may read of the chat services: their pages, in order, to {@see MOST_CALLS}
 * calls. It is read whole and paged by the shared pager (API-5), so every page but the last is full. Where
 * a chat service still gave a cursor at the last call, the list's total says it holds more; nothing pages
 * past it. A chat service that cannot be asked does not stop the others: the channels of every one that
 * answers are listed, and each page names the chat plugins that could not be asked, so no cursor leads to a
 * refusal (https://google.aip.dev/217). Where none answered, the list is refused `unavailable`, naming them.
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
     * One page of the channels, with the chat plugins that could not be asked.
     *
     * @param  ?string  $pluginId  Only this transport's; null for every one in use that keeps channels' members.
     * @return ChatChannelList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give; `unavailable`,
     *                                 naming each chat service, where none of those listed could be asked now.
     */
    public function page(PageRequest $page, ?string $pluginId): ChatChannelList|Refusal
    {
        $transports = $this->transports($pluginId);
        [$whole, $more, $down] = $this->whole($transports);
        if ($transports !== [] && count($down) === count($transports)) {
            return self::noneAnswered($transports);
        }
        $keyOf = static fn (array $one): string => $transports[$one[0]]->id->value.' '.$one[1]->id;
        $sliced = $this->pager->slice($whole, $page, $keyOf, $more, 'chatChannels');
        if ($sliced instanceof Refusal) {
            return $sliced;
        }
        $unreachable = array_map(static fn (int $index): Reference => Reference::byId($transports[$index]->id, $transports[$index]->name()), array_keys($down));

        return new ChatChannelList($this->items($transports, $sliced->items), $sliced->nextCursor, $sliced->previousCursor, $sliced->totalSize, $sliced->totalSizeIsMore, $unreachable);
    }

    /**
     * The refusal where no chat service listed could be asked: the one's own, or one that names them all.
     *
     * @param  non-empty-list<InstalledPlugin>  $transports  The transports listed, none of which answered.
     */
    private static function noneAnswered(array $transports): Refusal
    {
        if (count($transports) === 1) {
            return DirectorySyncs::unavailable($transports[0]);
        }
        $names = array_map(static fn (InstalledPlugin $plugin): string => $plugin->name(), $transports);
        $last = array_pop($names);

        return new Refusal(RefusalCode::Unavailable, 'The '.implode(', ', $names).' and '.$last.' plugins cannot be reached now. Try again shortly.', 'No chat plugin listed could be asked, or each answered that it cannot be asked now.');
    }

    /**
     * Every channel of the transports that one request may read, in order: each with the transport's
     * channel in the list; whether a chat service still had more at the last call; and the refusal of each
     * chat service that could not be asked, whose channels after the call that failed are not read.
     *
     * @param  list<InstalledPlugin>  $transports  The transports listed.
     * @return array{0: list<array{0: int, 1: MessageDestination}>, 1: bool, 2: array<int, Refusal>} The refusals
     *                                                                                               by the transport's place in the list, each with code `unavailable`.
     */
    private function whole(array $transports): array
    {
        $whole = [];
        $down = [];
        [$index, $at] = [0, null];
        for ($calls = 0; $index < count($transports); $calls++) {
            if ($calls >= self::MOST_CALLS) {
                return [$whole, true, $down];
            }
            $read = $this->read($transports[$index], $at);
            if ($read instanceof Refusal) {
                $down[$index] = $read;
                [$index, $at] = [$index + 1, null];

                continue;
            }
            foreach ($read->destinations as $one) {
                $whole[] = [$index, $one];
            }
            [$index, $at] = $read->nextCursor === null ? [$index + 1, null] : [$index, $read->nextCursor];
        }

        return [$whole, false, $down];
    }

    /**
     * One page of a transport's channels from its chat service.
     *
     * @param  InstalledPlugin  $plugin  The transport.
     * @param  ?string  $at  The chat service's cursor; null for its first page.
     * @return MessageDestinationPage|Refusal A refusal with code `unavailable` when the chat service cannot be asked now.
     */
    private function read(InstalledPlugin $plugin, ?string $at): MessageDestinationPage|Refusal
    {
        $transport = $this->registry->messageTransport($plugin);
        $read = $transport instanceof Refusal ? $transport : $transport->listChatChannels($at);

        return $read instanceof Refusal ? DirectorySyncs::unavailable($plugin) : $read;
    }

    /**
     * The channels of a page, each with whether it is synced here already: one read of the synced
     * channels for each transport on the page.
     *
     * @param  list<InstalledPlugin>  $transports  The transports listed.
     * @param  list<array{0: int, 1: MessageDestination}>  $taken  The channels, each with its transport's channel in the list.
     * @return list<ChatChannel>
     */
    private function items(array $transports, array $taken): array
    {
        $channelIds = [];
        foreach ($taken as [$index, $channelId]) {
            $channelIds[$index][] = $channelId->id;
        }
        $synced = [];
        foreach ($channelIds as $index => $ofOne) {
            $synced[$index] = $this->channels->atChatChannels((int) $transports[$index]->recordId, $ofOne);
        }
        $items = [];
        foreach ($taken as [$index, $channelId]) {
            $plugin = $transports[$index];
            $sync = $synced[$index][$channelId->id] ?? null;
            $items[] = new ChatChannel(Reference::byId($plugin->id, $plugin->name()), $channelId->id, $channelId->name, $channelId->private, $sync === null ? null : self::id($sync));
        }

        return $items;
    }

    /**
     * The transports listed: the one asked for, or every one in use that keeps channels' members, by name.
     *
     * @param  ?string  $pluginId  The one asked for; null for every one.
     * @return list<InstalledPlugin>
     */
    private function transports(?string $pluginId): array
    {
        $keeps = static fn (InstalledPlugin $plugin): bool => $plugin->recordId !== null && $plugin->can(MessageTransportAbility::ManagesChatChannelMembers);
        if ($pluginId !== null) {
            $plugin = $this->registry->find($pluginId);

            // A filter by id only narrows the list (API-5): one that names no chat plugin in use that keeps channels keeps none.
            return $plugin === null || $plugin->manifest->capability !== Capability::MessageTransportInterface || $plugin->state !== PluginState::InUse || ! $keeps($plugin) ? [] : [$plugin];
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
