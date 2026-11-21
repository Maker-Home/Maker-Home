<?php

declare(strict_types=1);

namespace Tests\Feature\Channels;

use App\Enums\Catalogue\Permission;
use App\Enums\Integrations\PluginState;
use App\Services\Channels\ChannelSyncs;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;
use Tests\Support\Integrations\FakeMessageTransportPlugin;

/**
 * The operations of automatic channels (docs/design.md SLK-4, D288, SEC-59, API-4, SEC-10, SEC-17): the
 * channels a chat plugin can keep are listed page by page with whether each is automatic; a channel is
 * made automatic once, for an existing channel the app joins or one it makes, under a recent
 * reauthentication and one idempotency key, and refused plainly otherwise; it is read and listed with
 * its set named and how its last run went; and deleting it leaves the channel and its people as they are.
 */
final class ChannelOperationsTest extends ChannelsTestCase
{
    public function test_an_existing_channel_is_made_automatic_once_under_one_key_and_the_app_joins_it(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesChannelManage, Permission::MessagesChannelView]);
        $chat = $this->keeper();
        $role = $this->role();
        $place = $this->place([]);
        $body = ['pluginId' => $chat->id->value, 'peopleSet' => ['set' => 'roleHolders', 'recordId' => $role->public_id], 'place' => $place];
        $headers = [...$as, 'Idempotency-Key' => 'channel-'.$this->unknownId()->value];

        $first = $this->callOperation('POST', '/api/v1/automaticChannels', $body, $headers)->assertStatus(201);
        $second = $this->callOperation('POST', '/api/v1/automaticChannels', $body, $headers)->assertStatus(201);

        $this->assertSame($first->json('id'), $second->json('id'));
        $this->assertSame(['id', 'etag', 'pluginId', 'place', 'name', 'private', 'peopleSet', 'removesPeople', 'syncedAt', 'problem', 'createdAt'], array_keys((array) $first->json()));
        $first->assertJsonPath('pluginId', $chat->id->value)->assertJsonPath('place', $place)->assertJsonPath('name', $this->fake->places[$place]['name'])
            ->assertJsonPath('peopleSet', ['set' => 'roleHolders', 'record' => ['id' => $role->public_id, 'name' => $role->name]])
            ->assertJsonPath('removesPeople', true)->assertJsonPath('syncedAt', null)->assertJsonPath('problem', null);
        $this->assertSame('no-store', $first->headers->get('Cache-Control'));
        $this->assertSame(1, DB::table('automatic_channels')->where('place', $place)->count());
        $this->assertSame([FakeMessageTransportPlugin::OWN_ACCOUNT], $this->fake->places[$place]['members'], 'The app joins the channel.');

        $this->made($as, $body)->assertStatus(409)->assertJsonPath('error.code', 'channelAlreadyAutomatic');
    }

    public function test_a_channel_follows_the_instructors_a_set_chosen_with_no_record(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesChannelManage]);
        $chat = $this->keeper();

        $this->made($as, ['pluginId' => $chat->id->value, 'peopleSet' => ['set' => 'instructors'], 'place' => $this->place([])])->assertStatus(201)
            ->assertJsonPath('peopleSet', ['set' => 'instructors', 'record' => null])->assertJsonPath('removesPeople', true);
        $this->made($as, ['pluginId' => $chat->id->value, 'peopleSet' => ['set' => 'eventRegistrants', 'recordId' => $this->unknownId()->value], 'place' => $this->place([])])
            ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
    }

    public function test_a_channel_the_app_makes_is_made_private_and_a_name_taken_is_refused(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesChannelManage]);
        $chat = $this->keeper();
        $name = 'members-'.strtolower($this->unknownId()->value);
        $body = ['pluginId' => $chat->id->value, 'peopleSet' => ['set' => 'goodStandingOrGrace'], 'name' => $name, 'private' => true];

        $made = $this->made($as, $body)->assertStatus(201)->assertJsonPath('name', $name)->assertJsonPath('private', true)
            ->assertJsonPath('peopleSet', ['set' => 'goodStandingOrGrace', 'record' => null]);

        $this->assertSame(['name' => $name, 'private' => true, 'members' => [FakeMessageTransportPlugin::OWN_ACCOUNT]], ApiTestCase::withoutTags($this->fake->places[(string) $made->json('place')]));
        $this->made($as, $body)->assertStatus(409)->assertJsonPath('error.code', 'channelNameTaken');
    }

    public function test_making_one_asks_the_permission_a_recent_reauthentication_and_a_full_token(): void
    {
        [, $viewer] = $this->signedIn([Permission::MessagesChannelView]);
        [, $as] = $this->signedIn([Permission::MessagesChannelManage]);
        $chat = $this->keeper();
        $body = ['pluginId' => $chat->id->value, 'peopleSet' => ['set' => 'goodStandingOrGrace'], 'place' => $this->place()];

        $this->made($viewer, $body)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'messages.channel.manage');
        $this->reauthentications->given = false;
        $this->made($as, $body)->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->callOperation('POST', '/api/v1/automaticChannels', $body)->assertStatus(401);
        $this->assertSame(0, DB::table('automatic_channels')->where('place', $body['place'])->count());
    }

    public function test_what_cannot_be_made_automatic_is_refused_plainly_and_nothing_is_made(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesChannelManage]);
        $chat = $this->keeper();
        $poster = $this->keeper(['carriesChat', 'toSharedPlace']);
        $off = $this->keeper(state: PluginState::Off);
        $place = $this->place();
        $set = ['set' => 'goodStandingOrGrace'];
        $before = DB::table('automatic_channels')->count();

        $this->made($as, ['pluginId' => $this->unknownId()->value, 'peopleSet' => $set, 'place' => $place])->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->made($as, ['pluginId' => $chat->id->value, 'peopleSet' => ['set' => 'roleHolders', 'recordId' => $this->unknownId()->value], 'place' => $place])->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->made($as, ['pluginId' => $poster->id->value, 'peopleSet' => $set, 'place' => $place])->assertStatus(422)->assertJsonPath('error.code', 'noWorkingChannel');
        $this->made($as, ['pluginId' => $off->id->value, 'peopleSet' => $set, 'place' => $place])->assertStatus(422)->assertJsonPath('error.code', 'chatTransportOff');
        $this->made($as, ['pluginId' => $chat->id->value, 'peopleSet' => $set, 'place' => 'Cnotlisted'])->assertStatus(422)->assertJsonPath('error.code', 'noWorkingChannel');
        $this->fake->down = true;
        $this->made($as, ['pluginId' => $chat->id->value, 'peopleSet' => $set, 'place' => $place])->assertStatus(503)->assertJsonPath('error.code', 'unavailable');
        $this->fake->down = false;

        $this->made($as, ['pluginId' => $chat->id->value, 'peopleSet' => $set, 'place' => $place, 'name' => 'both'])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['place']]]);
        $this->made($as, ['pluginId' => $chat->id->value, 'peopleSet' => $set])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['place']]]);
        $this->made($as, ['pluginId' => $chat->id->value, 'peopleSet' => $set, 'place' => $place, 'private' => true])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['private']]]);
        $this->made($as, ['pluginId' => $chat->id->value, 'peopleSet' => $set, 'name' => '   '])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['name']]]);
        $this->made($as, ['pluginId' => $chat->id->value, 'peopleSet' => ['set' => 'goodStanding', 'recordId' => $chat->id->value], 'place' => $place])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['peopleSet']]]);
        $this->made($as, ['pluginId' => $chat->id->value, 'peopleSet' => ['set' => 'courseRegistrants'], 'place' => $place])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['peopleSet.set']]]);
        $this->made($as, ['pluginId' => $chat->id->value, 'peopleSet' => $set, 'place' => $place, 'removesPeople' => false])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['removesPeople']]]);
        $this->assertSame($before, DB::table('automatic_channels')->count());
    }

    public function test_a_channel_is_read_and_listed_by_name_with_its_last_run_and_each_needs_the_permission(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesChannelView]);
        [, $nobody] = $this->signedIn();
        $chat = $this->keeper();
        $role = $this->role();
        $channel = $this->automatic($chat, $this->place(), $role);
        $other = $this->automatic($chat, $this->place(), $this->role());
        unset($this->fake->places[$other->place]);
        $this->syncOnce($channel);
        $this->syncOnce($other);

        $read = $this->callOperation('GET', '/api/v1/automaticChannels/'.$channel->public_id, headers: $as)->assertStatus(200)
            ->assertJsonPath('id', $channel->public_id)->assertJsonPath('problem', null);
        $this->assertNotNull($read->json('syncedAt'));
        $this->assertSame('no-store', $read->headers->get('Cache-Control'));
        $this->callOperation('GET', '/api/v1/automaticChannels/'.$other->public_id, headers: $as)->assertStatus(200)
            ->assertJsonPath('problem', 'The channel could not be read. Check that it still exists and that the app is in it.');
        $this->callOperation('GET', '/api/v1/automaticChannels/'.$this->unknownId()->value, headers: $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperation('GET', '/api/v1/automaticChannels/'.$channel->public_id, headers: $nobody)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');

        $listed = $this->callOperation('GET', '/api/v1/automaticChannels?set=roleHolders&recordId='.$role->public_id, headers: $as)->assertStatus(200);
        $this->assertSame([$channel->public_id], array_column((array) $listed->json('items'), 'id'));
        $this->assertNull($listed->json('nextCursor'));
        $names = array_column((array) $this->callOperation('GET', '/api/v1/automaticChannels?set=roleHolders&limit=200', headers: $as)->json('items'), 'name');
        $sorted = $names;
        sort($sorted, SORT_STRING);
        $this->assertSame($sorted, $names, 'By name.');
        $this->callOperation('GET', '/api/v1/automaticChannels?sort=roleHolders', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['sort']]]);
        $this->callOperation('GET', '/api/v1/automaticChannels', headers: $nobody)->assertStatus(403);
    }

    public function test_deleting_one_leaves_the_channel_and_its_people_and_nobody_is_added_or_removed_any_more(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesChannelManage]);
        [, $viewer] = $this->signedIn([Permission::MessagesChannelView]);
        $chat = $this->keeper();
        $role = $this->role();
        $person = $this->people->person();
        $grant = $this->give($person, $role);
        $account = $this->tieChat($person, $chat);
        $place = $this->place();
        $channel = $this->automatic($chat, $place, $role);
        $this->syncOnce($channel);

        $this->callOperationFromRead('DELETE', '/api/v1/automaticChannels/'.$channel->public_id, headers: $viewer)->assertStatus(403);
        $this->callOperationFromRead('DELETE', '/api/v1/automaticChannels/'.$channel->public_id, headers: $as)->assertStatus(204)->assertNoContent();

        $this->assertSame(0, DB::table('automatic_channels')->where('id', $channel->id)->count());
        $this->assertSame(0, DB::table('automatic_channel_additions')->where('automatic_channel_id', $channel->id)->count());
        $this->assertSame(0, DB::table('channel_sync_marks')->where('automatic_channel_id', $channel->id)->count());
        $this->end($grant);
        $this->app->make(ChannelSyncs::class)->syncAll();
        $this->assertContains($account, $this->fake->places[$place]['members'], 'Nobody is removed from a channel no longer automatic.');
        $this->callOperationFromRead('DELETE', '/api/v1/automaticChannels/'.$channel->public_id, headers: $as)->assertStatus(404);
    }

    public function test_the_channels_a_chat_plugin_can_keep_are_listed_page_by_page_with_whether_each_is_automatic(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesChannelManage]);
        [, $viewer] = $this->signedIn([Permission::MessagesChannelView]);
        $chat = $this->keeper();
        $places = [$this->place(), $this->place(), $this->place()];
        $channel = $this->automatic($chat, $places[1], $this->role());

        $seen = [];
        $cursor = null;
        for ($pages = 0; $pages < 5; $pages++) {
            $page = $this->callOperation('GET', '/api/v1/chatChannels?limit=1&pluginId='.$chat->id->value.($cursor === null ? '' : '&cursor='.$cursor), headers: $as)->assertStatus(200);
            $this->assertLessThanOrEqual(1, count((array) $page->json('items')));
            foreach ((array) $page->json('items') as $item) {
                $this->assertIsArray($item);
                $seen[$item['place']] = $item['automaticChannelId'];
                $this->assertSame(['etag', 'pluginId', 'place', 'name', 'private', 'automaticChannelId'], array_keys($item));
            }
            $cursor = $page->json('nextCursor');
            if ($cursor === null) {
                break;
            }
        }
        $this->assertNull($cursor);
        $this->assertSame(array_keys($this->fake->places), array_keys($seen), 'Every channel once, in the chat service\'s order.');
        $this->assertSame($channel->public_id, $seen[$places[1]]);
        $this->assertNull($seen[$places[0]]);

        $this->callOperation('GET', '/api/v1/chatChannels?pluginId='.$this->unknownId()->value, headers: $as)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->callOperation('GET', '/api/v1/chatChannels?cursor=notACursor', headers: $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->callOperation('GET', '/api/v1/chatChannels', headers: $viewer)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->fake->down = true;
        $this->callOperation('GET', '/api/v1/chatChannels?pluginId='.$chat->id->value, headers: $as)->assertStatus(503)->assertJsonPath('error.code', 'unavailable');
    }

    /**
     * Make an automatic channel by the operation, under a new key.
     *
     * @param  array<string, string>  $as  Who calls.
     * @param  array<string, mixed>  $body  What is sent.
     * @return TestResponse<Response>
     */
    private function made(array $as, array $body): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/automaticChannels', $body, [...$as, 'Idempotency-Key' => 'channel-'.$this->unknownId()->value]);
    }
}
