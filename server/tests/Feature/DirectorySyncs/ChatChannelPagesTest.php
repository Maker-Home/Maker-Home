<?php

declare(strict_types=1);

namespace Tests\Feature\DirectorySyncs;

use App\Enums\Catalogue\Permission;
use App\Services\DirectorySyncs\ChatChannelListing;
use App\Support\Integrations\InstalledPlugin;

/**
 * The pages of the channels the chat plugins can keep (docs/design.md SLK-4, API-5): where every chat
 * service's list ends within the calls one request may make, the list is read whole and then cut, so
 * every page but the last is full and the transports come in order, each whole; past that, the list pages
 * as the chat services do.
 */
final class ChatChannelPagesTest extends DirectorySyncsTestCase
{
    public function test_the_channels_of_two_transports_come_whole_and_in_order_with_every_page_but_the_last_full(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesChatChannelView]);
        $transports = [$this->keeper(), $this->keeper()];
        usort($transports, static fn (InstalledPlugin $one, InstalledPlugin $other): int => strcmp($one->name(), $other->name()) ?: strcmp($one->id->value, $other->id->value));
        $places = array_map(fn (int $n): string => $this->place(), range(1, 5));
        $channel = $this->synced($transports[1], $places[3], $this->role());
        $this->fake->placesPerPage = 2;

        [$seen, $sizes] = $this->walk('limit=3', $as);

        $expected = [];
        foreach ($transports as $transport) {
            foreach ($places as $place) {
                $expected[] = [$transport->id->value, $place];
            }
        }
        $this->assertSame($expected, array_map(static fn (array $item): array => [$item['pluginId'], $item['place']], $seen), 'Each transport whole, by name, its channels in the chat service\'s order.');
        $this->assertSame([3, 3, 3, 1], $sizes, 'Every page but the last is full.');
        $synced = array_values(array_filter($seen, static fn (array $item): bool => $item['directorySyncId'] !== null));
        $this->assertSame([[$transports[1]->id->value, $places[3], $channel->public_id]], array_map(static fn (array $item): array => [$item['pluginId'], $item['place'], $item['directorySyncId']], $synced));
    }

    public function test_a_chat_service_of_more_than_ten_pages_pages_as_it_did(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesChatChannelView]);
        $chat = $this->keeper();
        $places = array_map(fn (int $n): string => $this->place(), range(1, ChatChannelListing::MOST_CALLS + 2));
        $this->fake->placesPerPage = 1;

        $read = $this->fake->placePagesRead;
        [$seen, $sizes] = $this->walk('limit=20&pluginId='.$chat->id->value, $as);

        $this->assertSame($places, array_column($seen, 'place'), 'Every channel once, in the chat service\'s order.');
        $this->assertSame([ChatChannelListing::MOST_CALLS, 2], $sizes, 'A page holds what its calls read.');
        $this->assertSame(ChatChannelListing::MOST_CALLS * 2 + 2, $this->fake->placePagesRead - $read, 'A page read already in the request is not asked again.');
    }

    /**
     * Walk the channels to the last page.
     *
     * @param  string  $query  The query of every page, without the cursor.
     * @param  array<string, string>  $as  The caller's headers.
     * @return array{0: list<array<string, mixed>>, 1: list<int>} The channels, and how many each page held.
     */
    private function walk(string $query, array $as): array
    {
        $seen = [];
        $sizes = [];
        $cursor = null;
        do {
            $page = $this->callOperation('GET', '/api/v1/chatChannels?'.$query.($cursor === null ? '' : '&cursor='.urlencode($cursor)), headers: $as)->assertStatus(200);
            $items = array_values(array_filter((array) $page->json('items'), is_array(...)));
            $seen = [...$seen, ...$items];
            $sizes[] = count($items);
            $cursor = $page->json('nextCursor');
            $this->assertTrue($cursor === null || is_string($cursor));
        } while ($cursor !== null && count($sizes) < 10);

        return [$seen, $sizes];
    }
}
