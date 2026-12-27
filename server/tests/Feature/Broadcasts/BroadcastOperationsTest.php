<?php

declare(strict_types=1);

namespace Tests\Feature\Broadcasts;

use App\Contracts\Capabilities\MessageDestination;
use App\Enums\Broadcasts\BroadcastChannel;
use App\Enums\Catalogue\Permission;
use App\Services\Broadcasts\BroadcastWords;
use App\Support\Contract\AtMost;
use App\Support\System\SystemSettings;
use Database\Fixtures\BroadcastFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\ApiTestCase;
use Tests\Support\Database\CountsStatements;
use Tests\Support\IntegrationKeys\KeysAlone;
use Tests\Support\Integrations\TestPluginFolders;

/** The admins' operations on broadcasts (MSG-4, MSG-5, MSG-7, SEC-10, API-10). */
final class BroadcastOperationsTest extends BroadcastsTestCase
{
    use CountsStatements;

    public function test_a_broadcast_is_made_once_under_one_key_and_answered_as_declared(): void
    {
        [, $as] = $this->signedIn(self::ADMIN);
        $list = $this->lists->subscribed();
        $body = ['name' => 'Open house '.$this->unknownId()->value, 'channels' => ['email', 'chatChannel'], 'longVersion' => ['subject' => 'Come by', 'body' => "Line one\n<b>as written</b>"], 'lists' => [$list->public_id], 'destinations' => [['pluginId' => $this->transport->id->value, 'destination' => 'sample-news']]];
        $headers = [...$as, 'Idempotency-Key' => 'broadcast-'.self::idempotencyKey()];

        $this->callOperation('POST', '/api/v1/broadcasts', $body, $as)->assertStatus(400)->assertJsonPath('error.code', 'idempotencyKeyNeeded');
        $first = $this->callOperation('POST', '/api/v1/broadcasts', $body, $headers)->assertStatus(201);
        $second = $this->callOperation('POST', '/api/v1/broadcasts', $body, $headers)->assertStatus(201);

        $this->assertSame($first->json('id'), $second->json('id'));
        $this->assertSame(1, DB::table('broadcasts')->where('name', $body['name'])->count());
        $this->assertSame(['id', 'etag', 'name', 'state', 'channels', 'longVersion', 'shortVersion', 'destinations', 'sendAt', 'sendOrderedBy', 'sendOrderedByIntegrationKey', 'startedAt', 'finishedAt', 'canceledAt', 'results', 'createdAt', 'recipientCounts', 'announcementId'], array_keys((array) $first->json()));
        $first->assertJsonPath('state', 'draft')->assertJsonPath('channels', ['email', 'chatChannel'])->assertJsonPath('shortVersion', null)
            ->assertJsonPath('longVersion.body', "Line one\n<b>as written</b>")
            ->assertJsonPath('destinations', [['pluginId' => $this->transport->id->value, 'destination' => 'sample-news', 'name' => null, 'state' => 'waiting']])
            ->assertJsonPath('results.0.recipients', 0);
        $this->assertSame('no-store', $first->headers->get('Cache-Control'));
        $this->assertSame([['id' => $list->public_id, 'name' => $list->name]], array_map(static fn (array $one): array => ApiTestCase::withoutTags($one), (array) $this->callOperation('GET', '/api/v1/broadcasts/'.$first->json('id').'/mailingLists', headers: $as)->assertStatus(200)->json('items')), 'The lists it goes to are a list of their own.');
    }

    public function test_a_place_answers_the_name_its_transport_listed_when_the_broadcast_was_made_and_not_a_later_one(): void
    {
        [, $as] = $this->signedIn(self::ADMIN);
        $list = $this->lists->subscribed();
        $this->outbox->destinations[$this->transport->name()] = [new MessageDestination('C0NAMED', 'shop-news', false)];

        $made = $this->createBroadcast($as, ['name' => 'Named destination '.$this->unknownId()->value, 'channels' => ['chatChannel'], 'lists' => [$list->public_id], 'destinations' => [['pluginId' => $this->transport->id->value, 'destination' => 'C0NAMED']]])->assertStatus(201);
        $this->outbox->destinations[$this->transport->name()] = [new MessageDestination('C0NAMED', 'shop-news-renamed', false)];
        $read = $this->callOperation('GET', '/api/v1/broadcasts/'.$made->json('id'), headers: $as)->assertStatus(200);

        $made->assertJsonPath('destinations.0.name', 'shop-news');
        $read->assertJsonPath('destinations.0.destination', 'C0NAMED')->assertJsonPath('destinations.0.name', 'shop-news');
    }

    public function test_a_list_retired_or_not_on_record_a_place_at_no_transport_and_more_places_than_a_record_holds_are_refused(): void
    {
        [, $as] = $this->signedIn(self::ADMIN);
        $retired = $this->lists->subscribed();
        $this->callOperationFromRead('DELETE', '/api/v1/mailingLists/'.$retired->public_id, null, $this->signedIn([Permission::MessagesMailingListDelete])[1])->assertStatus(200);
        $before = DB::table('broadcasts')->count();

        $this->createBroadcast($as, ['name' => 'A', 'lists' => [$retired->public_id]])->assertStatus(422)->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['lists.0']]]);
        $this->createBroadcast($as, ['name' => 'A', 'lists' => [$this->unknownId()->value]])->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->createBroadcast($as, ['name' => 'A', 'destinations' => [['pluginId' => $this->unknownId()->value, 'destination' => 'x']]])->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->createBroadcast($as, ['name' => 'A', 'size' => 3])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['size']]]);
        $this->createBroadcast($as, ['name' => ''])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['name']]]);
        $this->createBroadcast($as, ['name' => 'A', 'channels' => ['fax']])->assertStatus(400);
        $many = array_map(fn (int $at): array => ['pluginId' => $this->transport->id->value, 'destination' => 'place-'.$at], range(1, AtMost::MOST_IN_RECORD + 1));
        $this->createBroadcast($as, ['name' => 'A', 'destinations' => $many])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['destinations']]]);
        $this->assertSame($before, DB::table('broadcasts')->count());
    }

    public function test_the_lists_a_broadcast_goes_to_are_listed_in_the_order_chosen_a_page_at_a_time_and_refused_to_a_member(): void
    {
        [, $as] = $this->signedIn(self::ADMIN);
        [, $member] = $this->signedIn();
        $chosen = [$this->lists->subscribed(), $this->lists->subscribed()];
        $broadcast = $this->broadcasts->draft($chosen);
        $path = '/api/v1/broadcasts/'.$broadcast->public_id.'/mailingLists';

        $first = $this->callOperation('GET', $path.'?limit=1', headers: $as)->assertStatus(200)->assertHeader('Cache-Control', 'no-store');
        $next = $this->callOperation('GET', $path.'?limit=1&cursor='.urlencode((string) $first->json('nextCursor')), headers: $as)->assertStatus(200);
        $this->assertSame([[$chosen[0]->public_id], [$chosen[1]->public_id], null], [array_column((array) $first->json('items'), 'id'), array_column((array) $next->json('items'), 'id'), $next->json('nextCursor')], 'In the order they were chosen.');

        $this->callOperation('GET', $path, headers: $member)->assertStatus(403);
    }

    public function test_a_broadcast_is_read_whole_and_listed_in_rows_newest_first_with_a_status_filter(): void
    {
        [, $as] = $this->signedIn(self::ADMIN);
        $list = $this->lists->subscribed();
        $older = $this->broadcasts->draft([$list]);
        $newer = $this->broadcasts->ordered($this->broadcasts->draft([$list]), now()->addDay()->toImmutable());

        $this->callOperation('GET', '/api/v1/broadcasts/'.$older->public_id.'?include=mailingLists', headers: $as)->assertStatus(200)->assertJsonPath('included.mailingLists.items.0.id', $list->public_id);
        $rows = (array) $this->callOperation('GET', '/api/v1/broadcasts?limit=200', headers: $as)->assertStatus(200)->json('items');
        $ids = array_column($rows, 'id');
        $this->assertLessThan(array_search($older->public_id, $ids, true), array_search($newer->public_id, $ids, true), 'The newest first.');
        foreach ($rows as $row) {
            $this->assertArrayNotHasKey('destinations', $row, 'A row leaves out the destinations.');
        }
        $scheduled = array_column((array) $this->callOperation('GET', '/api/v1/broadcasts?state=scheduled&limit=200', headers: $as)->json('items'), 'id');
        $this->assertContains($newer->public_id, $scheduled);
        $this->assertNotContains($older->public_id, $scheduled);
        $this->callOperation('GET', '/api/v1/broadcasts?state=lost', headers: $as)->assertStatus(400);
        $this->callOperation('GET', '/api/v1/broadcasts/'.$this->unknownId()->value, headers: $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
    }

    public function test_a_page_of_four_broadcasts_ordered_by_four_admins_costs_the_statements_of_one(): void
    {
        [, $as] = $this->signedIn(self::ADMIN);
        $list = $this->lists->subscribed();
        $ordered = function () use ($list): string {
            $broadcast = $this->broadcasts->draft([$list]);
            $this->callOperationFromRead('POST', '/api/v1/broadcasts/'.$broadcast->public_id.'/send', ['sendAt' => now()->addDay()->toIso8601String()], $this->signedIn(self::ADMIN)[1])->assertStatus(202);

            return $broadcast->public_id;
        };
        $page = fn (int $limit): \Closure => fn (): array => array_column((array) $this->callOperation('GET', '/api/v1/broadcasts?limit='.$limit, headers: $as)->assertStatus(200)->json('items'), 'id');
        $made = [$ordered()];
        $this->assertSame($made, $page(1)());
        $one = $this->statementCount($page(1));
        foreach (range(1, 3) as $more) {
            array_unshift($made, $ordered());
        }

        $this->assertSame($made, $page(4)(), 'The newest four are the test\'s own, each ordered by an admin of its own.');
        $this->assertSame($one, $this->statementCount($page(4)));
    }

    public function test_a_broadcast_counts_who_it_would_reach_until_its_send_starts(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesBroadcastView]);
        $list = $this->lists->subscribed();
        $this->lists->subscribedTo($list);
        $this->lists->subscribedTo($list);
        $draft = $this->broadcasts->draft([$list], [BroadcastChannel::Email, BroadcastChannel::ChatChannel], [$this->destination()]);
        $scheduled = $this->broadcasts->ordered($this->broadcasts->draft([$list]), now()->addDay()->toImmutable());
        $started = $this->broadcasts->ordered($this->broadcasts->draft([$list]), now()->toImmutable());
        $this->tick();
        $read = fn (string $id): array => (array) $this->callOperation('GET', '/api/v1/broadcasts/'.$id, headers: $as)->assertStatus(200)->json();

        $this->assertSame([['channel' => 'email', 'recipients' => 2], ['channel' => 'chatChannel', 'recipients' => 1]], ApiTestCase::withoutTags($read($draft->public_id)['recipientCounts']));
        $this->assertSame([['channel' => 'email', 'recipients' => 2]], ApiTestCase::withoutTags($read($scheduled->public_id)['recipientCounts']));
        $afterStart = $read($started->public_id);
        $this->assertSame('sending', $afterStart['state']);
        $this->assertNull($afterStart['recipientCounts'], 'Once the send started, its results carry the figures.');
        $this->assertSame(2, $afterStart['results'][0]['recipients']);
        foreach ((array) $this->callOperation('GET', '/api/v1/broadcasts?limit=200', headers: $as)->assertStatus(200)->json('items') as $row) {
            $this->assertArrayNotHasKey('recipientCounts', $row, 'A row leaves out the counts.');
        }
    }

    public function test_a_draft_is_changed_field_by_field_and_a_broadcast_whose_send_is_set_is_not(): void
    {
        [, $as] = $this->signedIn(self::ADMIN);
        $list = $this->lists->subscribed();
        $other = $this->lists->subscribed();
        $broadcast = $this->broadcasts->draft([$list]);
        $path = '/api/v1/broadcasts/'.$broadcast->public_id;

        $this->callOperationFromRead('PATCH', $path, [], $as)->assertStatus(400);
        $this->callOperationFromRead('PATCH', $path, ['shortVersion' => null, 'lists' => [$other->public_id]], $as)->assertStatus(200)
            ->assertJsonPath('shortVersion', null)->assertJsonPath('longVersion.subject', BroadcastFixture::SUBJECT);
        $this->assertSame([$other->public_id], array_column((array) $this->callOperation('GET', $path.'/mailingLists', headers: $as)->assertStatus(200)->json('items'), 'id'), 'The lists set are the ones it goes to.');
        $this->callOperationFromRead('PATCH', $path, ['channels' => ['text', 'email', 'text']], $as)->assertStatus(400);
        $this->callOperationFromRead('PATCH', $path, ['channels' => ['text', 'email']], $as)->assertStatus(200)->assertJsonPath('channels', ['email', 'text']);
        $this->broadcasts->ordered($broadcast, now()->addHour()->toImmutable());

        $this->callOperationFromRead('PATCH', $path, ['name' => 'Later'], $as)->assertStatus(409)->assertJsonPath('error.code', 'alreadySent');
        $this->assertNotSame('Later', DB::table('broadcasts')->where('id', $broadcast->id)->value('name'));
    }

    public function test_a_broadcast_is_removed_only_while_no_message_of_it_is_on_record(): void
    {
        [$admin, $as] = $this->signedIn(self::ADMIN);
        $this->knownAddress($admin);
        $list = $this->lists->subscribed();
        $removable = $this->broadcasts->draft([$list], [BroadcastChannel::Email], [$this->destination()]);
        $tested = $this->broadcasts->draft([$list]);

        $this->callOperationFromRead('DELETE', '/api/v1/broadcasts/'.$removable->public_id, headers: $as)->assertStatus(204);
        $this->callOperation('GET', '/api/v1/broadcasts/'.$removable->public_id, headers: $as)->assertStatus(404);
        $this->assertSame(0, DB::table('broadcast_lists')->where('broadcast_id', $removable->id)->count());
        $this->callOperation('POST', '/api/v1/broadcasts/'.$tested->public_id.'/sendTest', ['version' => 'long'], $as)->assertStatus(202);
        $this->callOperationFromRead('DELETE', '/api/v1/broadcasts/'.$tested->public_id, headers: $as)->assertStatus(409)->assertJsonPath('error.code', 'alreadySent');
    }

    public function test_a_preview_shows_each_channel_as_it_arrives_with_its_count_now_and_sends_nothing(): void
    {
        [, $as] = $this->signedIn(self::ADMIN);
        $list = $this->lists->subscribed();
        $this->lists->subscribedTo($list);
        $this->lists->subscribedTo($list);
        $broadcast = $this->broadcasts->draft([$list], [BroadcastChannel::Email, BroadcastChannel::Text, BroadcastChannel::ChatChannel], [$this->destination()]);
        $path = '/api/v1/broadcasts/'.$broadcast->public_id.'/preview';

        $saved = $this->callOperationFromRead('POST', $path, [], $as)->assertStatus(200)->json('messages');
        $unsaved = $this->callOperationFromRead('POST', $path, ['longVersion' => ['subject' => 'Not saved', 'body' => 'New words.']], $as)->assertStatus(200)->json('messages');

        $this->assertSame([
            ['channel' => 'email', 'subject' => BroadcastFixture::SUBJECT, 'body' => BroadcastFixture::BODY."\n\n-- \n".BroadcastWords::MANAGE_LINE.' '.BroadcastWords::PREVIEW_LINK."\n".self::POSTAL, 'recipients' => 2],
            ['channel' => 'text', 'subject' => null, 'body' => BroadcastFixture::SHORT."\n\n".BroadcastWords::STOP_LINE, 'recipients' => 0],
            ['channel' => 'chatChannel', 'subject' => null, 'body' => BroadcastFixture::SHORT, 'recipients' => 1],
        ], ApiTestCase::withoutTags($saved));
        $this->assertSame('Not saved', $unsaved[0]['subject']);
        $this->assertStringStartsWith('New words.', $unsaved[0]['body']);
        $this->assertSame([], $this->outbox->carried);
        $this->assertSame(BroadcastFixture::SUBJECT, DB::table('broadcasts')->where('id', $broadcast->id)->value('subject'), 'A preview saves nothing.');
    }

    public function test_a_test_goes_to_the_caller_alone_is_recorded_as_a_test_of_the_broadcast_and_is_sent_once_under_one_key(): void
    {
        [$admin, $as] = $this->signedIn(self::ADMIN);
        $address = $this->knownAddress($admin);
        $list = $this->lists->subscribed();
        $this->lists->subscribedTo($list);
        $broadcast = $this->broadcasts->draft([$list]);
        $headers = [...$as, 'Idempotency-Key' => 'test-'.self::idempotencyKey()];

        $this->callOperation('POST', '/api/v1/broadcasts/'.$broadcast->public_id.'/sendTest', ['version' => 'long'], $headers)->assertStatus(202);
        $this->callOperation('POST', '/api/v1/broadcasts/'.$broadcast->public_id.'/sendTest', ['version' => 'long'], $headers)->assertStatus(202);

        $this->assertSame([['email', $address]], $this->carried(), 'Only the caller is sent it, and once.');
        $this->assertStringEndsWith("\n".self::POSTAL, $this->outbox->carried[0]['message']->text);
        $this->assertSame([], $this->messagesOf($broadcast), 'A test is no message of the send.');
        $messages = $this->callOperation('GET', '/api/v1/people/'.$admin->public_id.'/messages', headers: $as)->assertStatus(200)->json('items');
        $this->assertSame(['id' => $broadcast->public_id, 'name' => $broadcast->name], ApiTestCase::withoutTags($messages[0]['broadcast']));
        $this->assertTrue($messages[0]['test']);
        $this->callOperation('GET', '/api/v1/broadcasts/'.$broadcast->public_id, headers: $as)->assertJsonPath('results.0.recipients', 0);
    }

    public function test_a_key_alone_sends_a_test_to_the_person_it_names_once_only_to_one_it_may_see_and_only_with_the_permission_to_send(): void
    {
        $this->freezeTime();
        [$admin, $as] = $this->signedIn(self::ADMIN);
        $address = $this->knownAddress($admin);
        $list = $this->lists->subscribed();
        $this->lists->subscribedTo($list);
        $broadcast = $this->broadcasts->draft([$list]);
        $path = '/api/v1/broadcasts/'.$broadcast->public_id.'/sendTest';
        $made = KeysAlone::make($this->app, $this->people, [...self::ADMIN, Permission::MembersPersonView]);
        $blind = KeysAlone::make($this->app, $this->people, self::ADMIN);
        $headers = KeysAlone::headers($made);

        $this->callOperationFromRead('POST', $path, ['version' => 'long'], KeysAlone::headers($made))->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')
            ->assertJsonPath('error.message', 'Name the person the test goes to.')->assertJsonStructure(['error' => ['fields' => ['toPersonId']]]);
        $nobody = $this->callOperationFromRead('POST', $path, ['version' => 'long', 'toPersonId' => $this->unknownId()->value], KeysAlone::headers($made))->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->callOperationFromRead('POST', $path, ['version' => 'long', 'toPersonId' => $admin->public_id], KeysAlone::headers($blind))->assertStatus(422)->assertJsonPath('error', $nobody->json('error'));
        $unsending = KeysAlone::make($this->app, $this->people, [Permission::MessagesBroadcastView, Permission::MessagesBroadcastCreate, Permission::MessagesBroadcastDelete, Permission::MessagesBroadcastEdit, Permission::MessagesMessageTransportView, Permission::MembersPersonView]);
        $this->callOperationFromRead('POST', $path, ['version' => 'long', 'toPersonId' => $admin->public_id], KeysAlone::headers($unsending))->assertStatus(403)
            ->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'messages.broadcast.send');
        $this->assertSame([], $this->carried(), 'Nothing refused is sent.');
        $this->callOperationFromRead('POST', $path, ['version' => 'long', 'toPersonId' => $admin->public_id], $as)->assertStatus(202);
        $this->assertSame([['email', $address]], $this->carried(), 'A person names themselves as before.');
        $this->callOperationFromRead('POST', $path, ['version' => 'long', 'toPersonId' => $admin->public_id], $headers)->assertStatus(202);
        $this->callOperationFromRead('POST', $path, ['version' => 'long', 'toPersonId' => $admin->public_id], $headers)->assertStatus(202);

        $this->assertSame([['email', $address], ['email', $address]], $this->carried(), 'The person named is sent the key\'s test once.');
        $messages = $this->callOperation('GET', '/api/v1/people/'.$admin->public_id.'/messages', headers: $as)->assertStatus(200)->json('items');
        $this->assertTrue($messages[0]['test']);
    }

    public function test_a_short_test_goes_by_text_to_a_caller_who_may_be_texted_and_is_refused_for_one_who_may_not(): void
    {
        [$admin, $as] = $this->signedIn(self::ADMIN);
        [, $unreachable] = $this->signedIn(self::ADMIN);
        $broadcast = $this->broadcasts->draft([$this->lists->subscribed()], [BroadcastChannel::Text]);

        $this->callOperation('POST', '/api/v1/broadcasts/'.$broadcast->public_id.'/sendTest', ['version' => 'short'], $unreachable)->assertStatus(422)->assertJsonPath('error.code', 'channelUnsupported');
        $number = $this->textable($admin);
        $this->callOperation('POST', '/api/v1/broadcasts/'.$broadcast->public_id.'/sendTest', ['version' => 'short'], $as)->assertStatus(202);

        $this->assertSame([['text', $number]], $this->carried());
        $this->assertSame(BroadcastFixture::SHORT."\n\n".BroadcastWords::STOP_LINE, $this->outbox->carried[0]['message']->text);
        $this->callOperation('POST', '/api/v1/broadcasts/'.$broadcast->public_id.'/sendTest', ['version' => 'middle'], $as)->assertStatus(400);
    }

    public function test_a_send_is_set_only_where_the_broadcast_can_be_sent(): void
    {
        [, $as] = $this->signedIn(self::ADMIN);
        $list = $this->lists->subscribed();
        $send = fn (string $broadcastId, ?string $sendAt = null): TestResponse => $this->callOperationFromRead('POST', '/api/v1/broadcasts/'.$broadcastId.'/send', ['sendAt' => $sendAt], $as);
        $ordered = DB::table('broadcasts')->whereNotNull('send_at')->count();

        $send($this->broadcasts->draft([])->public_id)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['lists']]]);
        $send($this->broadcasts->draft([$list], [])->public_id)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['channels']]]);
        $send($this->broadcasts->draft([$list], [BroadcastChannel::ChatChannel])->public_id)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['destinations']]]);
        $send($this->broadcasts->draft([$list])->public_id, now()->subMinute()->toIso8601String())->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['sendAt']]]);
        $unwritten = $this->broadcasts->draft([$list]);
        $this->callOperationFromRead('PATCH', '/api/v1/broadcasts/'.$unwritten->public_id, ['longVersion' => null], $as)->assertStatus(200);
        $send($unwritten->public_id)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['longVersion']]]);
        $send($this->broadcasts->draft([$list, $this->lists->inSourceCharge()])->public_id)->assertStatus(422)->assertJsonPath('error.code', 'inChargeElsewhere');
        $this->callOperationFromRead('POST', '/api/v1/broadcasts/'.$unwritten->public_id.'/send', ['sendAt' => null, 'later' => true], $as)->assertStatus(400);
        $this->callOperationFromRead('POST', '/api/v1/broadcasts/'.$unwritten->public_id.'/send', [], $as)->assertStatus(400);

        $this->settings->set(SystemSettings::ORGANIZATION_POSTAL_ADDRESS, '');
        $send($this->broadcasts->draft([$list])->public_id)->assertStatus(422)->assertJsonPath('error.code', 'settingsNeeded')->assertJsonStructure(['error' => ['fields' => ['organizationPostalAddress']]]);
        $this->assertSame($ordered, DB::table('broadcasts')->whereNotNull('send_at')->count(), 'No send was set.');
    }

    public function test_a_send_by_a_channel_no_transport_in_use_carries_is_refused(): void
    {
        $this->folders = new TestPluginFolders;
        $this->placeTransport(['carriesEmail']);
        [, $as] = $this->signedIn(self::ADMIN);
        $broadcast = $this->broadcasts->draft([$this->lists->subscribed()], [BroadcastChannel::Email, BroadcastChannel::Text]);

        $this->callOperationFromRead('POST', '/api/v1/broadcasts/'.$broadcast->public_id.'/send', ['sendAt' => null], $as)->assertStatus(422)->assertJsonPath('error.code', 'channelUnsupported');
        $this->assertNull(DB::table('broadcasts')->where('id', $broadcast->id)->value('send_at'));
    }

    public function test_a_send_needs_a_recent_reauthentication_and_moves_until_it_starts(): void
    {
        [, $as] = $this->signedIn(self::ADMIN);
        $list = $this->lists->subscribed();
        $this->lists->subscribedTo($list);
        $broadcast = $this->broadcasts->draft([$list]);
        $path = '/api/v1/broadcasts/'.$broadcast->public_id.'/send';
        $this->reauthentications->given = false;

        $this->callOperationFromRead('POST', $path, ['sendAt' => null], $as)->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->assertNull(DB::table('broadcasts')->where('id', $broadcast->id)->value('send_at'));
        $this->reauthentications->given = true;
        $later = now()->addHours(2)->startOfSecond();
        $this->callOperationFromRead('POST', $path, ['sendAt' => now()->addHour()->toIso8601String()], $as)->assertStatus(202);
        $this->callOperationFromRead('POST', $path, ['sendAt' => $later->toIso8601String()], $as)->assertStatus(202)->assertJsonPath('sendAt', $later->utc()->toIso8601ZuluString());
        $this->travel(3)->hours();
        $this->tick();

        $this->callOperationFromRead('POST', $path, ['sendAt' => null], $this->signedIn(self::ADMIN)[1])->assertStatus(409)->assertJsonPath('error.code', 'alreadySent');
    }

    public function test_a_holder_limited_to_one_list_sends_a_broadcast_to_that_list_and_not_one_that_goes_beyond_it(): void
    {
        $mine = $this->lists->subscribed();
        $this->lists->subscribedTo($mine);
        $theirs = $this->lists->subscribed();
        [, $as] = $this->limitedSender($mine);
        $within = $this->broadcasts->draft([$mine]);
        $beyond = $this->broadcasts->draft([$mine, $theirs]);

        $this->callOperationFromRead('POST', '/api/v1/broadcasts/'.$beyond->public_id.'/send', ['sendAt' => null], $as)->assertStatus(403)->assertJsonPath('error.permission', 'messages.broadcast.send');
        $this->callOperationFromRead('POST', '/api/v1/broadcasts/'.$within->public_id.'/send', ['sendAt' => null], $as)->assertStatus(202);
        $this->assertNull(DB::table('broadcasts')->where('id', $beyond->id)->value('send_at'));
    }

    public function test_a_holder_limited_to_a_list_does_not_send_a_broadcast_that_posts_to_a_shared_place_and_a_holder_for_every_list_does(): void
    {
        $mine = $this->lists->subscribed();
        $this->lists->subscribedTo($mine);
        [, $limited] = $this->limitedSender($mine);
        [, $everyList] = $this->signedIn(self::ADMIN);
        $posts = $this->broadcasts->draft([$mine], [BroadcastChannel::Email, BroadcastChannel::ChatChannel], [$this->destination()]);
        $path = '/api/v1/broadcasts/'.$posts->public_id.'/send';

        $this->callOperationFromRead('POST', $path, ['sendAt' => null], $limited)->assertStatus(403)->assertJsonPath('error.permission', 'messages.broadcast.send');
        $this->callOperationFromRead('POST', $path, ['sendAt' => now()->addHour()->toIso8601String()], $limited)->assertStatus(403)->assertJsonPath('error.permission', 'messages.broadcast.send');
        $this->assertNull(DB::table('broadcasts')->where('id', $posts->id)->value('send_at'), 'A post reaches whoever is in the destination, so no list\'s limit covers it.');
        $this->callOperationFromRead('POST', $path, ['sendAt' => null], $everyList)->assertStatus(202);
    }

    public function test_a_short_version_is_as_long_as_a_text_with_its_stop_line_can_be_and_no_longer(): void
    {
        [, $as] = $this->signedIn(self::ADMIN);
        $list = $this->lists->subscribed();
        $broadcast = $this->broadcasts->draft([$list]);
        $path = '/api/v1/broadcasts/'.$broadcast->public_id;
        $longest = 1600 - mb_strlen("\n\n".BroadcastWords::STOP_LINE);

        $this->callOperationFromRead('PATCH', $path, ['shortVersion' => ['body' => str_repeat('a', $longest + 1)]], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['shortVersion.body']]]);
        $this->callOperationFromRead('PATCH', $path, ['shortVersion' => ['body' => str_repeat('a', $longest)]], $as)->assertStatus(200);
        $text = $this->app->make(BroadcastWords::class)->message(BroadcastChannel::Text, null, str_repeat('a', $longest), null)->text;
        $this->assertSame(1600, mb_strlen($text), 'The longest short version and its stop line fill a text transport\'s 1,600 characters.');
    }
}
