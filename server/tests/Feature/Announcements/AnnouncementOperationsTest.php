<?php

declare(strict_types=1);

namespace Tests\Feature\Announcements;

use App\Enums\Announcements\AnnouncementWebsiteVisibility;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Models\Broadcasts\Broadcast;
use App\Services\Announcements\AnnouncementRepository;
use App\Support\ActedBy;
use App\Support\Announcements\AnnouncementWriting;
use App\Support\Notifications\TransportDestination;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * The announcements' five operations (docs/design.md MSG-12, API-26, SEC-10): the answer, the permission, the
 * reauthentication and the version tag the writes ask, a holder limited to one list refused, a key posting
 * as an admin does, and the period a post takes. Who reads which is {@see AnnouncementReadersTest}.
 */
final class AnnouncementOperationsTest extends AnnouncementsTestCase
{
    public function test_a_post_is_answered_as_declared_and_a_change_and_a_retire_take_its_tag_and_answer_the_new_one(): void
    {
        [$admin, $as] = $this->signedIn(self::ADMIN);

        $posted = $this->announce($as, ['body' => "# Notice\n\n- *one* [link](https://example.org)", 'websiteVisibility' => 'everyone'])->assertStatus(201);

        $this->assertSame(['id', 'etag', 'title', 'body', 'status', 'startsAt', 'endsAt', 'websiteVisibility', 'postedAt', 'postedBy', 'postedByIntegrationKey', 'broadcastId', 'retiredAt', 'pinnedDestinations'], array_keys((array) $posted->json()));
        $posted->assertJsonPath('body', "# Notice\n\n- *one* [link](https://example.org)")->assertJsonPath('status', 'current')->assertJsonPath('websiteVisibility', 'everyone')
            ->assertJsonPath('postedBy.id', $admin->public_id)->assertJsonPath('broadcastId', null)->assertJsonPath('retiredAt', null);
        $this->assertSame('no-store', $posted->headers->get('Cache-Control'));
        $path = '/api/v1/announcements/'.$posted->json('id');

        $this->callOperation('PATCH', $path, ['title' => 'Notice changed'], $as)->assertStatus(428);
        $this->callOperation('PATCH', $path, ['title' => 'Notice changed'], [...$as, 'If-Match' => (string) $posted->json('etag')])->assertStatus(200)
            ->assertJsonPath('title', 'Notice changed')->assertJsonPath('body', "# Notice\n\n- *one* [link](https://example.org)");
        $this->callOperation('PATCH', $path, ['body' => 'Older words.'], [...$as, 'If-Match' => (string) $posted->json('etag')])->assertStatus(412)->assertJsonPath('error.code', 'changedSinceRead');
        $this->callOperationFromRead('PATCH', $path, ['onWebsite' => false], $as)->assertStatus(400);
        $this->callOperationFromRead('PATCH', $path, ['websiteVisibility' => 'signedIn'], $as)->assertStatus(200)->assertJsonPath('websiteVisibility', 'signedIn');
        $retired = $this->callOperationFromRead('DELETE', $path, headers: $as)->assertStatus(200)->assertJsonPath('title', 'Notice changed');
        $this->assertNotNull($retired->json('retiredAt'));
        $retired->assertJsonPath('status', 'ended');
        $this->assertNotNull($this->announcement((string) $posted->json('id'))->retired_at, 'Retired, it stays on record.');
    }

    public function test_a_start_left_out_is_the_moment_of_the_post(): void
    {
        [, $as] = $this->signedIn(self::ADMIN);

        $posted = $this->announce($as)->assertStatus(201);

        $this->assertTrue($this->announcement((string) $posted->json('id'))->starts_at->equalTo($this->now()));
        $this->assertSame($this->now()->getTimestamp(), CarbonImmutable::parse((string) $posted->json('startsAt'))->getTimestamp());
    }

    public function test_an_end_not_after_the_start_is_refused(): void
    {
        [, $as] = $this->signedIn(self::ADMIN);
        $before = DB::table('announcements')->count();

        $this->announce($as, ['startsAt' => $this->moment($this->now()->addDays(3)), 'endsAt' => $this->moment($this->now()->addDays(2))])
            ->assertStatus(400)->assertJsonPath('error.fields.endsAt', 'The end must come after the start.');
        // The post itself holds the end to the start it writes, before any transport is asked for its destinations.
        $this->outbox->destinationsThrow = true;
        $book = $this->app->make(AnnouncementRepository::class);
        $now = $this->now();
        $destination = new TransportDestination($this->transport->id, 'sample-news');
        $refused = $this->actors->actingAs(FakeActorContext::person(), static fn (): mixed => $book->post(
            new AnnouncementWriting('Notice', 'Open late.', null, $now, AnnouncementWebsiteVisibility::Everyone, [], [$destination]),
            ActedBy::system(),
            static fn (Broadcast $broadcast): ?Refusal => null,
        ));
        $this->outbox->destinationsThrow = false;

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame([RefusalCode::InvalidArgument, ['endsAt' => 'The end must come after the start.']], [$refused->code, $refused->fields]);
        $this->assertSame($before, DB::table('announcements')->count());
    }

    public function test_the_website_choice_is_required(): void
    {
        [, $as] = $this->signedIn(self::ADMIN);

        $this->callOperation('POST', '/api/v1/announcements', ['title' => 'Notice '.$this->unknownId()->value, 'body' => 'Open late.', 'endsAt' => $this->moment($this->now()->addDay())], [...$as, 'Idempotency-Key' => 'announcement-'.$this->unknownId()->value])
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['websiteVisibility']]]);
    }

    public function test_each_write_needs_the_permission_to_send_to_every_list_and_posting_and_changing_a_recent_reauthentication(): void
    {
        [, $admin] = $this->signedIn(self::ADMIN);
        [, $viewer] = $this->signedIn([Permission::MessagesBroadcastView]);
        [, $limited] = $this->limitedSender($this->lists->subscribed());
        $before = DB::table('announcements')->count();
        $path = '/api/v1/announcements/'.$this->announce($admin)->assertStatus(201)->json('id');

        $this->announce([])->assertStatus(401);
        $this->announce($viewer)->assertStatus(403)->assertJsonPath('error.permission', 'messages.announcement.create');
        $this->announce($limited)->assertStatus(403)->assertJsonPath('error.permission', 'messages.announcement.create');
        $this->callOperationFromRead('PATCH', $path, ['title' => 'Notice changed'], $viewer)->assertStatus(403);
        $this->callOperationFromRead('DELETE', $path, headers: $limited)->assertStatus(403);
        $this->reauthentications->given = false;
        $this->announce($admin)->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
        // A change may write the broadcast again and order its send, so it asks what a broadcast's send asks.
        $this->callOperationFromRead('PATCH', $path, ['title' => 'Notice changed'], $admin)->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->reauthentications->given = true;
        $this->assertSame($before + 1, DB::table('announcements')->count(), 'Only the admin\'s first post was made.');
        $this->assertNull($this->announcement(basename($path))->retired_at);
    }

    public function test_a_key_posts_as_an_admin_does_and_the_announcement_and_its_broadcast_name_the_key(): void
    {
        $made = KeysAlone::make($this->app, $this->people, self::ADMIN);
        $this->listing('sample-news');

        $posted = $this->announce(KeysAlone::headers($made), ['destinations' => [$this->placeAt('sample-news')]])->assertStatus(201);

        $announcement = $this->announcement((string) $posted->json('id'));
        $this->assertSame([null, $made->key->id], [$announcement->posted_by_person_id, $announcement->posted_by_integration_key_id]);
        $broadcast = $this->broadcastOf($announcement->public_id);
        $this->assertSame([null, $made->key->id], [$broadcast->made_by_person_id, $broadcast->made_by_integration_key_id]);
        $this->assertSame([null, $made->key->id], [$broadcast->ordered_by_person_id, $broadcast->ordered_by_integration_key_id]);
        [, $seeing] = $this->signedIn([...self::ADMIN, Permission::SystemIntegrationKeyView]);
        $this->callOperation('GET', '/api/v1/announcements/'.$announcement->public_id, headers: $seeing)->assertStatus(200)
            ->assertJsonPath('postedByIntegrationKey.id', $made->key->public_id)->assertJsonPath('postedBy', null)->assertJsonPath('broadcastId', $broadcast->public_id);
    }

    public function test_the_broadcast_operations_refuse_an_announcements_broadcast_and_leave_it_to_the_announcement(): void
    {
        [, $as] = $this->signedIn(self::ADMIN);
        $id = (string) $this->announce($as, ['channels' => ['email'], 'startsAt' => $this->moment($this->now()->addDays(2))])->assertStatus(201)->json('id');
        $broadcast = $this->broadcastOf($id);
        $path = '/api/v1/broadcasts/'.$broadcast->public_id;
        $tag = fn (): string => (string) $this->callOperation('GET', $path, headers: $as)->assertStatus(200)->json('etag');
        $before = [$broadcast->send_at?->format('Uu'), $broadcast->name];

        foreach ([['PATCH', $path, ['name' => 'Renamed']], ['POST', $path.'/send', ['sendAt' => null]], ['POST', $path.'/cancelSend', null], ['DELETE', $path, null]] as [$method, $uri, $body]) {
            $this->callOperation($method, $uri, $body, [...$as, 'If-Match' => $tag()])->assertStatus(409)->assertJsonPath('error.code', 'broadcastOfAnnouncement');
        }
        $broadcast->refresh();
        $this->assertSame($before, [$broadcast->send_at?->format('Uu'), $broadcast->name], 'The broadcast is as the announcement left it.');
        $this->callOperationFromRead('DELETE', '/api/v1/announcements/'.$id, headers: $as)->assertStatus(200);
        $this->callOperation('DELETE', $path, null, [...$as, 'If-Match' => $tag()])->assertStatus(409)->assertJsonPath('error.code', 'broadcastOfAnnouncement');
        $this->callOperation('POST', $path.'/send', ['sendAt' => null], [...$as, 'If-Match' => $tag()])->assertStatus(409)->assertJsonPath('error.code', 'broadcastOfAnnouncement');
        $this->assertNull($this->broadcastOf($id)->send_at, 'A retired announcement\'s broadcast stays a draft, sent by nobody.');
    }
}
