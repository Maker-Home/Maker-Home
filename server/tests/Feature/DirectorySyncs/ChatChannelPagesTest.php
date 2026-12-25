<?php

declare(strict_types=1);

namespace Tests\Feature\DirectorySyncs;

use App\Enums\Catalogue\Permission;
use App\Services\DirectorySyncs\ChatChannelListing;
use App\Support\Integrations\InstalledPlugin;
use Tests\Support\Database\CountsStatements;

/**
 * The pages of the channels the chat plugins can keep, read whole and cut while the lists end within the calls one
 * request may make (SLK-4, API-5).
 */
final class ChatChannelPagesTest extends DirectorySyncsTestCase
{
    use CountsStatements;

    public function test_the_channels_of_two_transports_come_whole_and_in_order_with_every_page_but_the_last_full(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesChatChannelView]);
        $transports = [$this->keeper(), $this->keeper()];
        usort($transports, static fn (InstalledPlugin $one, InstalledPlugin $other): int => strcmp($one->name(), $other->name()) ?: strcmp($one->id->value, $other->id->value));
        $channelIds = array_map(fn (int $n): string => $this->channelId(), range(1, 5));
        $channel = $this->synced($transports[1], $channelIds[3], $this->role());
        $this->fake->chatChannelsPerPage = 2;

        [$seen, $sizes] = $this->walk('limit=3', $as);

        $expected = [];
        foreach ($transports as $transport) {
            foreach ($channelIds as $channelId) {
                $expected[] = [$transport->id->value, $channelId];
            }
        }
        $this->assertSame($expected, array_map(static fn (array $item): array => [$item['plugin']['id'], $item['channelId']], $seen), 'Each transport whole, by name, its channels in the chat service\'s order.');
        $this->assertSame([3, 3, 3, 1], $sizes, 'Every page but the last is full.');
        $synced = array_values(array_filter($seen, static fn (array $item): bool => $item['directorySyncId'] !== null));
        $this->assertSame([[$transports[1]->id->value, $channelIds[3], $channel->public_id]], array_map(static fn (array $item): array => [$item['plugin']['id'], $item['channelId'], $item['directorySyncId']], $synced));
    }

    public function test_a_page_reads_the_syncs_of_four_channels_in_the_statements_of_one(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesChatChannelView]);
        $chat = $this->keeper();
        $page = fn (): array => array_column((array) $this->callOperation('GET', '/api/v1/chatChannels?pluginId='.$chat->id->value, headers: $as)->assertStatus(200)->json('items'), 'directorySyncId');
        $this->synced($chat, $this->channelId(), $this->role());
        $this->assertCount(1, $page());
        $one = $this->statementCount($page);
        foreach (range(1, 3) as $more) {
            $this->synced($chat, $this->channelId(), $this->role());
        }

        $synced = $page();
        $this->assertCount(4, $synced);
        $this->assertNotContains(null, $synced, 'Each channel is kept by a sync of its own.');
        $this->assertSame($one, $this->statementCount($page));
    }

    public function test_a_chat_service_of_more_than_ten_pages_ends_at_ten_and_says_it_holds_more(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesChatChannelView]);
        $chat = $this->keeper();
        $channelIds = array_map(fn (int $n): string => $this->channelId(), range(1, ChatChannelListing::MOST_CALLS + 2));
        $this->fake->chatChannelsPerPage = 1;

        $read = $this->fake->chatChannelPagesRead;
        [$seen, $sizes] = $this->walk('limit=4&returnTotalSize=true&pluginId='.$chat->id->value, $as);

        $this->assertSame(array_slice($channelIds, 0, ChatChannelListing::MOST_CALLS), array_column($seen, 'channelId'), 'The first ten pages, once each, in the chat service\'s order; nothing past them.');
        $this->assertSame([4, 4, 2], $sizes, 'Every page but the last is full.');
        $this->assertSame(ChatChannelListing::MOST_CALLS * 3, $this->fake->chatChannelPagesRead - $read, 'Each request reads the ten pages and no more.');
        $last = $this->callOperation('GET', '/api/v1/chatChannels?limit=20&returnTotalSize=true&pluginId='.$chat->id->value, headers: $as)->assertStatus(200);
        $this->assertSame([ChatChannelListing::MOST_CALLS, true], [$last->json('totalSize'), $last->json('totalSizeIsMore')], 'The chat service holds more than the ten pages read.');
    }

    public function test_a_chat_service_that_cannot_be_asked_leaves_the_others_listed_and_every_page_names_it(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesChatChannelView]);
        $transports = [$this->keeper(), $this->keeper()];
        usort($transports, static fn (InstalledPlugin $one, InstalledPlugin $other): int => strcmp($one->name(), $other->name()) ?: strcmp($one->id->value, $other->id->value));
        $channelIds = array_map(fn (int $n): string => $this->channelId(), range(1, 3));
        // Each request asks the first transport by name first, and that ask is the one that fails.
        $this->fake->everyOtherChatChannelListDown = true;

        $first = $this->callOperation('GET', '/api/v1/chatChannels?limit=2&returnTotalSize=true', headers: $as)->assertStatus(200);
        $second = $this->callOperation('GET', '/api/v1/chatChannels?limit=2&cursor='.urlencode((string) $first->json('nextCursor')), headers: $as)->assertStatus(200);

        $seen = [...(array) $first->json('items'), ...(array) $second->json('items')];
        $this->assertSame(array_map(static fn (string $channelId): array => [$transports[1]->id->value, $channelId], $channelIds), array_map(static fn (array $item): array => [$item['plugin']['id'], $item['channelId']], $seen), 'The transport that answers is listed whole.');
        $this->assertSame([3, false], [$first->json('totalSize'), $first->json('totalSizeIsMore')], 'The total counts the channels read.');
        $this->assertNull($second->json('nextCursor'), 'The page of the last channel read is the last: no cursor leads to a refusal.');
        foreach ([$first, $second] as $page) {
            $this->assertSame([[$transports[0]->id->value, $transports[0]->name()]], array_map(static fn (array $plugin): array => [$plugin['id'], $plugin['name']], (array) $page->json('unreachable')), 'Every page names the one that is down.');
        }
    }

    public function test_where_no_chat_service_can_be_asked_the_list_is_refused_naming_it(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesChatChannelView]);
        $transport = $this->keeper();
        $this->fake->down = true;

        $refused = $this->callOperation('GET', '/api/v1/chatChannels', headers: $as);

        $refused->assertStatus(503)->assertJsonPath('error.code', 'unavailable');
        $this->assertStringContainsString($transport->name(), (string) $refused->json('error.message'));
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
