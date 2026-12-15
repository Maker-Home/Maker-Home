<?php

declare(strict_types=1);

namespace Tests\Feature\DirectorySyncs;

use App\Enums\Catalogue\Permission;
use App\Enums\Integrations\PluginState;
use App\Services\DirectorySyncs\DirectorySyncRuns;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;
use Tests\Support\Integrations\FakeMessageTransportPlugin;

/**
 * The operations of directory syncs (docs/design.md SLK-4, D288, SEC-59, API-4, SEC-10, SEC-17): the chat
 * plugins a directory sync can be made at are listed by name, and the channels a chat plugin can keep page
 * by page with whether each is synced, each naming its chat service; a channel is made a directory sync
 * once, for an existing channel the app joins or one it makes, under a recent reauthentication and one
 * idempotency key, and refused in words that name the chat service otherwise; it is read and listed with
 * its set named and how its last run went; and deleting it leaves the channel and its people as they are.
 */
final class DirectorySyncOperationsTest extends DirectorySyncsTestCase
{
    public function test_an_existing_channel_is_made_a_directory_sync_once_under_one_key_and_the_app_joins_it(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesChatChannelView, Permission::MessagesDirectorySyncCreate, Permission::MessagesDirectorySyncDelete, Permission::MessagesDirectorySyncView]);
        $chat = $this->keeper();
        $role = $this->role();
        $channelId = $this->channelId([]);
        $body = ['pluginId' => $chat->id->value, 'peopleSet' => ['set' => 'roleHolders', 'recordId' => $role->public_id], 'channelId' => $channelId];
        $headers = [...$as, 'Idempotency-Key' => 'channel-'.$this->unknownId()->value];

        $first = $this->callOperation('POST', '/api/v1/directorySyncs', $body, $headers)->assertStatus(201);
        $second = $this->callOperation('POST', '/api/v1/directorySyncs', $body, $headers)->assertStatus(201);

        $this->assertSame($first->json('id'), $second->json('id'));
        $this->assertSame(['id', 'etag', 'plugin', 'channelId', 'channelName', 'channelPrivate', 'peopleSet', 'removesPeople', 'syncedAt', 'problem', 'createdAt'], array_keys((array) $first->json()));
        $first->assertJsonPath('plugin.id', $chat->id->value)->assertJsonPath('plugin.name', $chat->name())->assertJsonPath('channelId', $channelId)
            ->assertJsonPath('channelName', $this->fake->chatChannels[$channelId]['name'])->assertJsonPath('channelPrivate', false)
            ->assertJsonPath('peopleSet', ['set' => 'roleHolders', 'record' => ['id' => $role->public_id, 'name' => $role->name]])
            ->assertJsonPath('removesPeople', true)->assertJsonPath('syncedAt', null)->assertJsonPath('problem', null);
        $this->assertSame('no-store', $first->headers->get('Cache-Control'));
        $this->assertSame(1, DB::table('directory_syncs')->where('channel_reference', $channelId)->count());
        $this->assertSame([FakeMessageTransportPlugin::OWN_ACCOUNT], $this->fake->chatChannels[$channelId]['members'], 'The app joins the channel.');

        $this->made($as, $body)->assertStatus(409)->assertJsonPath('error.code', 'channelAlreadySynced')
            ->assertJsonPath('error.message', 'You can\'t sync a channel twice. Change the directory it follows on its page instead.');
    }

    public function test_a_channel_follows_the_instructors_a_set_chosen_with_no_record(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesChatChannelView, Permission::MessagesDirectorySyncCreate, Permission::MessagesDirectorySyncDelete]);
        $chat = $this->keeper();

        $this->made($as, ['pluginId' => $chat->id->value, 'peopleSet' => ['set' => 'instructors'], 'channelId' => $this->channelId([])])->assertStatus(201)
            ->assertJsonPath('peopleSet', ['set' => 'instructors', 'record' => null])->assertJsonPath('removesPeople', true);
        $this->made($as, ['pluginId' => $chat->id->value, 'peopleSet' => ['set' => 'sessionRegistrants', 'recordId' => $this->unknownId()->value], 'channelId' => $this->channelId([])])
            ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
    }

    public function test_a_channel_the_app_makes_is_made_private_and_a_name_taken_or_not_allowed_is_refused(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesChatChannelView, Permission::MessagesDirectorySyncCreate, Permission::MessagesDirectorySyncDelete]);
        $chat = $this->keeper();
        $name = 'members-'.strtolower($this->unknownId()->value);
        $body = ['pluginId' => $chat->id->value, 'peopleSet' => ['set' => 'goodStandingOrGrace'], 'channelName' => $name, 'channelPrivate' => true];

        $made = $this->made($as, $body)->assertStatus(201)->assertJsonPath('channelName', $name)->assertJsonPath('channelPrivate', true)
            ->assertJsonPath('peopleSet', ['set' => 'goodStandingOrGrace', 'record' => null]);

        $this->assertSame(['name' => $name, 'private' => true, 'members' => [FakeMessageTransportPlugin::OWN_ACCOUNT]], ApiTestCase::withoutTags($this->fake->chatChannels[(string) $made->json('channelId')]));
        $this->made($as, $body)->assertStatus(409)->assertJsonPath('error.code', 'channelNameTaken')
            ->assertJsonPath('error.message', "A channel in {$chat->name()} already has that name. Choose that channel, or another name.")
            ->assertJsonStructure(['error' => ['fields' => ['channelName']]]);
        $this->fake->namesNotAllowed = ['general'];
        $this->made($as, [...$body, 'channelName' => 'general'])->assertStatus(409)->assertJsonPath('error.code', 'channelNameTaken')
            ->assertJsonPath('error.message', "{$chat->name()} did not allow a channel to be made with that name. Try another name, or make the channel in {$chat->name()} and choose it.");
    }

    public function test_making_one_asks_the_permission_a_recent_reauthentication_and_a_full_token(): void
    {
        [, $viewer] = $this->signedIn([Permission::MessagesDirectorySyncView]);
        [, $as] = $this->signedIn([Permission::MessagesChatChannelView, Permission::MessagesDirectorySyncCreate, Permission::MessagesDirectorySyncDelete]);
        $chat = $this->keeper();
        $body = ['pluginId' => $chat->id->value, 'peopleSet' => ['set' => 'goodStandingOrGrace'], 'channelId' => $this->channelId()];

        $this->made($viewer, $body)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'messages.directorySync.create');
        $this->reauthentications->given = false;
        $this->made($as, $body)->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->callOperation('POST', '/api/v1/directorySyncs', $body)->assertStatus(401);
        $this->assertSame(0, DB::table('directory_syncs')->where('channel_reference', $body['channelId'])->count());
    }

    public function test_what_cannot_be_made_a_directory_sync_is_refused_plainly_and_nothing_is_made(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesChatChannelView, Permission::MessagesDirectorySyncCreate, Permission::MessagesDirectorySyncDelete]);
        $chat = $this->keeper();
        $poster = $this->keeper(['carriesChat', 'postsToDestinations']);
        $off = $this->keeper(state: PluginState::Off);
        $channelId = $this->channelId();
        $set = ['set' => 'goodStandingOrGrace'];
        $before = DB::table('directory_syncs')->count();

        $this->made($as, ['pluginId' => $this->unknownId()->value, 'peopleSet' => $set, 'channelId' => $channelId])->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->made($as, ['pluginId' => $chat->id->value, 'peopleSet' => ['set' => 'roleHolders', 'recordId' => $this->unknownId()->value], 'channelId' => $channelId])->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->made($as, ['pluginId' => $poster->id->value, 'peopleSet' => $set, 'channelId' => $channelId])->assertStatus(422)->assertJsonPath('error.code', 'channelNotSyncable')
            ->assertJsonPath('error.message', "You can't sync a {$poster->name()} channel: the {$poster->name()} plugin does not add or remove people in channels.");
        $this->made($as, ['pluginId' => $off->id->value, 'peopleSet' => $set, 'channelId' => $channelId])->assertStatus(422)->assertJsonPath('error.code', 'chatTransportOff')
            ->assertJsonPath('error.message', "You can't sync a {$off->name()} channel while the {$off->name()} plugin is disabled.");
        $this->made($as, ['pluginId' => $chat->id->value, 'peopleSet' => $set, 'channelId' => 'Cnotlisted'])->assertStatus(422)->assertJsonPath('error.code', 'channelNotSyncable')
            ->assertJsonPath('error.message', "You can't sync that channel: {$chat->name()} does not list it. Choose one of the channels it lists.");
        $this->fake->notAllowed = [FakeMessageTransportPlugin::OWN_ACCOUNT];
        $this->made($as, ['pluginId' => $chat->id->value, 'peopleSet' => $set, 'channelId' => $channelId])->assertStatus(422)->assertJsonPath('error.code', 'channelNotSyncable')
            ->assertJsonPath('error.message', "You can't sync that channel until the {$chat->name()} app is in it. Add the app to the channel in {$chat->name()}, then try again.");
        $this->fake->notAllowed = [];
        $this->fake->down = true;
        $this->made($as, ['pluginId' => $chat->id->value, 'peopleSet' => $set, 'channelId' => $channelId])->assertStatus(503)->assertJsonPath('error.code', 'unavailable')
            ->assertJsonPath('error.message', "The {$chat->name()} plugin cannot be reached now. Try again shortly.");
        $this->fake->down = false;

        $this->made($as, ['pluginId' => $chat->id->value, 'peopleSet' => $set, 'channelId' => $channelId, 'channelName' => 'both'])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['channelId']]]);
        $this->made($as, ['pluginId' => $chat->id->value, 'peopleSet' => $set])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['channelId']]]);
        $this->made($as, ['pluginId' => $chat->id->value, 'peopleSet' => $set, 'channelId' => $channelId, 'channelPrivate' => true])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['channelPrivate']]]);
        $this->made($as, ['pluginId' => $chat->id->value, 'peopleSet' => $set, 'channelName' => '   '])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['channelName']]]);
        $this->made($as, ['pluginId' => $chat->id->value, 'peopleSet' => ['set' => 'goodStanding', 'recordId' => $chat->id->value], 'channelId' => $channelId])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['peopleSet']]]);
        $this->made($as, ['pluginId' => $chat->id->value, 'peopleSet' => ['set' => 'programRegistrants'], 'channelId' => $channelId])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['peopleSet.set']]]);
        $this->made($as, ['pluginId' => $chat->id->value, 'peopleSet' => $set, 'channelId' => $channelId, 'removesPeople' => false])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['removesPeople']]]);
        $this->assertSame($before, DB::table('directory_syncs')->count());
    }

    public function test_a_channel_is_read_and_listed_by_name_with_its_last_run_and_each_needs_the_permission(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesDirectorySyncView]);
        [, $nobody] = $this->signedIn();
        $this->askTheDoubleForAuthorization();
        $chat = $this->keeper();
        $role = $this->role();
        $channel = $this->synced($chat, $this->channelId(), $role);
        $other = $this->synced($chat, $this->channelId(), $this->role());
        unset($this->fake->chatChannels[$other->channel_reference]);
        $this->syncOnce($channel);
        $this->syncOnce($other);

        $read = $this->callOperation('GET', '/api/v1/directorySyncs/'.$channel->public_id, headers: $as)->assertStatus(200)
            ->assertJsonPath('id', $channel->public_id)->assertJsonPath('problem', null);
        $this->assertNotNull($read->json('syncedAt'));
        $this->assertSame('no-store', $read->headers->get('Cache-Control'));
        $this->callOperation('GET', '/api/v1/directorySyncs/'.$other->public_id, headers: $as)->assertStatus(200)
            ->assertJsonPath('problem', "The channel could not be read. Check that it still exists and that the {$chat->name()} app is in it.");
        $this->callOperation('GET', '/api/v1/directorySyncs/'.$this->unknownId()->value, headers: $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperation('GET', '/api/v1/directorySyncs/'.$channel->public_id, headers: $nobody)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');

        $listed = $this->callOperation('GET', '/api/v1/directorySyncs?set=roleHolders&recordId='.$role->public_id, headers: $as)->assertStatus(200);
        $this->assertSame([$channel->public_id], array_column((array) $listed->json('items'), 'id'));
        $this->assertNull($listed->json('nextCursor'));
        $names = array_column((array) $this->callOperation('GET', '/api/v1/directorySyncs?set=roleHolders&limit=200', headers: $as)->json('items'), 'channelName');
        $sorted = $names;
        sort($sorted, SORT_STRING);
        $this->assertSame($sorted, $names, 'By the channel\'s name.');
        $this->callOperation('GET', '/api/v1/directorySyncs?sort=roleHolders', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['sort']]]);
        $this->callOperation('GET', '/api/v1/directorySyncs', headers: $nobody)->assertStatus(403);
    }

    public function test_deleting_one_leaves_the_channel_and_its_people_and_nobody_is_added_or_removed_any_more(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesChatChannelView, Permission::MessagesDirectorySyncCreate, Permission::MessagesDirectorySyncDelete]);
        [, $viewer] = $this->signedIn([Permission::MessagesDirectorySyncView]);
        $this->askTheDoubleForAuthorization();
        $chat = $this->keeper();
        $role = $this->role();
        $person = $this->people->person();
        $grant = $this->grantRoleTo($person, $role);
        $account = $this->tieChat($person, $chat);
        $channelId = $this->channelId();
        $channel = $this->synced($chat, $channelId, $role);
        $this->syncOnce($channel);

        $this->callOperationFromRead('DELETE', '/api/v1/directorySyncs/'.$channel->public_id, headers: $viewer)->assertStatus(403);
        $this->callOperationFromRead('DELETE', '/api/v1/directorySyncs/'.$channel->public_id, headers: $as)->assertStatus(204)->assertNoContent();

        $this->assertSame(0, DB::table('directory_syncs')->where('id', $channel->id)->count());
        $this->assertSame(0, DB::table('directory_sync_additions')->where('directory_sync_id', $channel->id)->count());
        $this->assertSame(0, DB::table('directory_sync_marks')->where('directory_sync_id', $channel->id)->count());
        $this->end($grant);
        $this->app->make(DirectorySyncRuns::class)->syncAll();
        $this->assertContains($account, $this->fake->chatChannels[$channelId]['members'], 'Nobody is removed from a channel no longer synced.');
        $this->callOperationFromRead('DELETE', '/api/v1/directorySyncs/'.$channel->public_id, headers: $as)->assertStatus(404);
    }

    public function test_the_channels_a_chat_plugin_can_keep_are_listed_page_by_page_with_whether_each_is_synced(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesChatChannelView, Permission::MessagesDirectorySyncCreate, Permission::MessagesDirectorySyncDelete]);
        [, $viewer] = $this->signedIn([Permission::MessagesDirectorySyncView]);
        $chat = $this->keeper();
        $channelIds = [$this->channelId(), $this->channelId(), $this->channelId()];
        $channel = $this->synced($chat, $channelIds[1], $this->role());

        $seen = [];
        $cursor = null;
        for ($pages = 0; $pages < 5; $pages++) {
            $page = $this->callOperation('GET', '/api/v1/chatChannels?limit=1&pluginId='.$chat->id->value.($cursor === null ? '' : '&cursor='.$cursor), headers: $as)->assertStatus(200);
            $this->assertLessThanOrEqual(1, count((array) $page->json('items')));
            foreach ((array) $page->json('items') as $item) {
                $this->assertIsArray($item);
                $seen[$item['channelId']] = $item['directorySyncId'];
                $this->assertSame(['etag', 'plugin', 'channelId', 'name', 'private', 'directorySyncId'], array_keys($item));
                $this->assertSame($chat->name(), $item['plugin']['name']);
            }
            $cursor = $page->json('nextCursor');
            if ($cursor === null) {
                break;
            }
        }
        $this->assertNull($cursor);
        $this->assertSame(array_keys($this->fake->chatChannels), array_keys($seen), 'Every channel once, in the chat service\'s order.');
        $this->assertSame($channel->public_id, $seen[$channelIds[1]]);
        $this->assertNull($seen[$channelIds[0]]);

        $this->assertSame([], $this->callOperation('GET', '/api/v1/chatChannels?pluginId='.$this->unknownId()->value, headers: $as)->assertStatus(200)->json('items'), 'A filter by a plugin of none keeps nothing.');
        $this->callOperation('GET', '/api/v1/chatChannels?cursor=notACursor', headers: $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->callOperation('GET', '/api/v1/chatChannels', headers: $viewer)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->fake->down = true;
        $this->callOperation('GET', '/api/v1/chatChannels?pluginId='.$chat->id->value, headers: $as)->assertStatus(503)->assertJsonPath('error.code', 'unavailable');
    }

    public function test_the_chat_plugins_a_directory_sync_can_be_made_at_are_listed_by_name_page_by_page(): void
    {
        [, $viewer] = $this->signedIn([Permission::MessagesDirectorySyncView]);
        [, $nobody] = $this->signedIn();
        $before = $this->transportsListed($viewer, 200);
        $poster = $this->keeper(['carriesChat', 'postsToDestinations']);
        $off = $this->keeper(state: PluginState::Off);

        $this->assertSame($before, $this->transportsListed($viewer, 200), 'A plugin that is off, or adds and removes nobody in channels, is not listed.');
        $one = $this->keeper();
        $this->assertSame([$one->id->value => $one->name()], array_diff_key($this->transportsListed($viewer, 200), $before));
        $two = $this->keeper();

        $listed = array_diff_key($this->transportsListed($viewer, 1), $before);
        $expected = [$one->id->value => $one->name(), $two->id->value => $two->name()];
        asort($expected, SORT_STRING);
        $this->assertSame($expected, $listed, 'By name, every one once across pages of one.');
        $this->assertArrayNotHasKey($poster->id->value, $listed);
        $this->assertArrayNotHasKey($off->id->value, $listed);

        $this->callOperation('GET', '/api/v1/directorySyncTransports?cursor=notACursor', headers: $viewer)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->callOperation('GET', '/api/v1/directorySyncTransports', headers: $nobody)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')
            ->assertJsonPath('error.permission', 'messages.directorySync.view');
    }

    /**
     * Make a directory sync by the operation, under a new key.
     *
     * @param  array<string, string>  $as  Who calls.
     * @param  array<string, mixed>  $body  What is sent.
     * @return TestResponse<Response>
     */
    private function made(array $as, array $body): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/directorySyncs', $body, [...$as, 'Idempotency-Key' => 'channel-'.$this->unknownId()->value]);
    }

    /**
     * Every chat plugin the list of the ones a directory sync can be made at gives, walked page by page.
     *
     * @param  array<string, string>  $as  Who calls.
     * @param  int  $limit  The page's size.
     * @return array<string, string> Each one's name, by its id, in the list's order.
     */
    private function transportsListed(array $as, int $limit): array
    {
        $listed = [];
        $cursor = null;
        for ($pages = 0; $pages < 50; $pages++) {
            $page = $this->callOperation('GET', '/api/v1/directorySyncTransports?limit='.$limit.($cursor === null ? '' : '&cursor='.urlencode((string) $cursor)), headers: $as)->assertStatus(200);
            foreach ((array) $page->json('items') as $item) {
                $this->assertIsArray($item);
                $this->assertSame(['etag', 'pluginId', 'name'], array_keys($item));
                $listed[(string) $item['pluginId']] = (string) $item['name'];
            }
            $cursor = $page->json('nextCursor');
            if ($cursor === null) {
                break;
            }
        }
        $this->assertNull($cursor);

        return $listed;
    }
}
