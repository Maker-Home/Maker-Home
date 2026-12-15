<?php

declare(strict_types=1);

namespace Tests\Feature\Closures;

use App\Contracts\Authorizer;
use App\Enums\Announcements\AnnouncementStatus;
use App\Enums\Announcements\AnnouncementWebsiteVisibility;
use App\Enums\Broadcasts\BroadcastChannel;
use App\Enums\Broadcasts\BroadcastStatus;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Models\Announcements\Announcement;
use App\Models\Closures\Closure;
use App\Models\PaymentReports\RefundOrder;
use App\Models\Sessions\Session;
use App\Services\Closures\ClosureRepository;
use App\Support\ActedBy;
use App\Support\Announcements\AnnouncementWriting;
use App\Support\Closures\NewClosure;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\TransportDestination;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\Announcements\LapsingAuthorizer;
use Tests\Support\FakeActorContext;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * A closure is announced by an announcement (docs/design.md EVT-27, MSG-12): the critical test set, since
 * declaring cancels classes, gives money back and tells every member in one act. Declaring posts the
 * announcement from the declaration to the closure's end, as any other, and a repeat posts one. A tick of
 * email orders one broadcast, and nothing is sent until the due broadcasts' run. The transports are asked before
 * the closure's transaction opens. The closure and its announcement are written together or not at all.
 * Both operations ask the permission to declare a closure and the permission an announcement asks, and a
 * key with both acts in its own name. Lifting ends the announcement where it has not ended and posts the
 * reopening one, once; a lift refused at the write, or by the permission lapsing, leaves both as they
 * were. The hooks are announced once each, and no notice of a closure's own is left.
 */
final class ClosureAnnouncementsTest extends ClosuresTestCase
{
    public function test_declaring_posts_the_announcement_from_the_declaration_to_the_closures_end_and_a_repeat_posts_one(): void
    {
        $as = $this->boardAdmin();
        $title = 'Closed '.$this->unknownId()->value;
        $body = $this->closureBody([], 2, 10, ['title' => $title]);
        $headers = [...$as, 'Idempotency-Key' => 'closure-'.$this->unknownId()->value];

        $first = $this->declareClosure($body, $headers)->assertStatus(201);
        $second = $this->declareClosure($body, $headers)->assertStatus(201);

        $this->assertSame($first->json('id'), $second->json('id'));
        $this->assertSame(1, $this->stored(Announcement::class)->where('title', $title)->count(), 'One announcement.');
        $closure = $this->closureOf($first);
        $announcement = $this->announcement((string) $first->json('announcementId'));
        $this->assertSame($closure->announcement_id, $announcement->id);
        $this->assertEquals([CarbonImmutable::now(), $closure->ends_at, null], [$announcement->starts_at, $announcement->ends_at, $announcement->broadcast_id], 'From the declaration to the closure\'s end, sent nowhere.');
        $this->assertSame(AnnouncementStatus::Current, $announcement->status(CarbonImmutable::now()));
        $first->assertJsonMissingPath('reopeningAnnouncementId');
        $this->callOperation('GET', '/api/v1/announcements/'.$announcement->public_id, headers: $as)->assertStatus(200)
            ->assertJsonPath('title', $title)->assertJsonPath('status', 'current')->assertJsonPath('websiteVisibility', 'signedIn');
    }

    public function test_email_ticked_orders_one_broadcast_now_and_nothing_is_sent_until_the_due_broadcasts_run(): void
    {
        $this->placeTransport(['carriesEmail']);
        $as = $this->boardAdmin();

        $response = $this->declareClosure($this->closureBody(announcement: ['channels' => ['email']]), $as)->assertStatus(201);

        $broadcast = $this->broadcastOf($this->announcement((string) $response->json('announcementId')));
        $this->assertSame([BroadcastStatus::Scheduled, [BroadcastChannel::Email]], [$broadcast->status(), $broadcast->channels()]);
        $this->assertEquals(CarbonImmutable::now(), $broadcast->send_at, 'Ordered for now.');
        $this->assertSame([], $this->outbox->carried, 'Nothing is sent when the call returns.');
        $this->tick();
        $this->assertNotNull($this->broadcastOf($this->announcement((string) $response->json('announcementId')))->started_at, 'The due broadcasts\' run sends it.');
    }

    public function test_the_transports_are_asked_before_the_closures_transaction_and_one_that_cannot_list_leaves_nothing(): void
    {
        $transport = $this->placeTransport(['carriesChat', 'postsToDestinations']);
        $this->listing($transport, 'storm-channel');
        $session = $this->aClass(3);
        [$admin] = $this->signedIn([Permission::EventsClosureCreate, Permission::EventsClosureLift, Permission::MessagesBroadcastSend, Permission::MessagesAnnouncementCreate, Permission::MessagesAnnouncementDelete, Permission::MessagesAnnouncementEdit, Permission::MessagesBroadcastCancelSend]);
        $book = $this->app->make(ClosureRepository::class);
        $writing = static fn (CarbonImmutable $endsAt): AnnouncementWriting => new AnnouncementWriting('Closed for the storm', "The space is closed.\n", null, $endsAt, AnnouncementWebsiteVisibility::SignedIn, [], [new TransportDestination($transport->id, 'storm-channel')]);
        $now = CarbonImmutable::now()->utc();
        $new = new NewClosure($now->toDateTimeImmutable(), $now->addDays(20)->toDateTimeImmutable(), 'A storm is coming.', $writing($now->addDays(20)), []);

        // Called as the operation calls it, but outside the API's own transaction, so the level the transport sees is the book's alone.
        $declared = $this->actors->actingAs(FakeActorContext::person(), static fn (): mixed => $book->declare($new, ActedBy::person($admin), static fn (): null => null));
        $this->assertInstanceOf(Closure::class, $declared);
        $this->keepClosure($declared->public_id);
        $liftAsked = count($this->outbox->destinationsLevels);
        $lifted = $this->actors->actingAs(FakeActorContext::person(), static fn (): mixed => $book->lift($declared, ActedBy::person($admin), $writing($now->addDays(7)), static fn (): null => null));
        $this->assertInstanceOf(Closure::class, $lifted);

        $this->assertSame([0, 0], [$this->outbox->destinationsLevels[0], $this->outbox->destinationsLevels[$liftAsked]], 'A declaration and a lift each check the announcement with no transaction open.');
        $before = [$this->stored(Closure::class)->count(), $this->stored(Announcement::class)->count()];
        $this->outbox->destinationsThrow = true;
        $this->declareClosure($this->closureBody([[$session, 'cancel']], announcement: ['destinations' => [['pluginId' => $transport->id->value, 'destination' => 'storm-channel']]]), $this->boardAdmin())
            ->assertStatus(503)->assertJsonPath('error.code', 'unavailable');
        $this->assertSame($before, [$this->stored(Closure::class)->count(), $this->stored(Announcement::class)->count()], 'No closure and no announcement.');
        $this->assertNull($this->stored(Session::class)->whereKey($session->id)->sole()->canceled_at, 'No event is canceled.');
    }

    public function test_an_event_that_cannot_be_canceled_leaves_no_announcement_and_no_broadcast(): void
    {
        $this->placeTransport(['carriesEmail']);
        $later = $this->aClass(3);
        $over = $this->aClass(1);
        $this->travelTo($over->ends_at->addHour());
        $title = 'Closed '.$this->unknownId()->value;
        $broadcasts = DB::table('broadcasts')->count();

        $this->declareClosure($this->closureBody([[$later, 'cancel'], [$over, 'cancel']], -2, 20, ['title' => $title, 'channels' => ['email']]), $this->boardAdmin())
            ->assertStatus(409)->assertJsonPath('error.code', 'sessionEnded');

        $this->assertSame(0, $this->stored(Announcement::class)->where('title', $title)->count(), 'No announcement.');
        $this->assertSame($broadcasts, DB::table('broadcasts')->count(), 'No broadcast.');
        $this->assertNull($this->stored(Session::class)->whereKey($later->id)->sole()->canceled_at);
        $this->travelBack();
    }

    public function test_an_announcement_refused_leaves_no_closure_no_cancel_and_no_refund(): void
    {
        $transport = $this->placeTransport(['carriesEmail', 'carriesChat', 'postsToDestinations']);
        $this->listing($transport, 'storm-channel');
        $session = $this->membersClass(seats: 4, price: 2500, days: 3);
        $member = $this->member();
        $this->registrations->registered($session, $member);
        $this->work();
        $as = $this->boardAdmin();
        $before = $this->stored(Closure::class)->count();
        $this->settings->set(SystemSettings::ORGANIZATION_POSTAL_ADDRESS, '');

        $this->declareClosure($this->closureBody([[$session, 'cancel']], announcement: ['channels' => ['email']]), $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'settingsNeeded');
        $unlisted = $this->declareClosure($this->closureBody([[$session, 'cancel']], announcement: ['destinations' => [['pluginId' => $transport->id->value, 'destination' => 'other-channel']]]), $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');

        $this->assertSame(['announcement.destinations.0.destination'], array_keys((array) $unlisted->json('error.fields')));
        $this->assertSame($before, $this->stored(Closure::class)->count(), 'No closure.');
        $this->assertNull($this->stored(Session::class)->whereKey($session->id)->sole()->canceled_at, 'The class marked to cancel is not canceled.');
        $this->assertSame(0, DB::table('hook_outbox')->where('name', HookName::SessionCanceled->value)->whereRaw("ids->>'sessionId' = ?", [$session->public_id])->count());
        $this->assertSame(0, $this->stored(RefundOrder::class)->where('person_id', $member->id)->count(), 'No refund is ordered.');
    }

    public function test_without_the_permission_an_announcement_asks_nothing_is_declared_or_lifted(): void
    {
        $session = $this->aClass(3);
        $id = (string) $this->declareClosure($this->closureBody(), $this->boardAdmin())->assertStatus(201)->json('id');
        [, $closing] = $this->signedIn([Permission::EventsClosureCreate, Permission::EventsClosureLift, Permission::EventsSessionCancel, Permission::EventsSessionCreate, Permission::EventsSessionEdit, Permission::EventsSessionPublish, Permission::EventsSessionRepeat, Permission::EventsSessionAreaView, Permission::EventsSessionChangeRequestListView, Permission::EventsSessionPublisherEdit]);
        [, $sending] = $this->signedIn([Permission::MessagesBroadcastSend, Permission::MessagesAnnouncementCreate, Permission::MessagesAnnouncementDelete, Permission::MessagesAnnouncementEdit, Permission::MessagesBroadcastCancelSend]);
        $before = [$this->stored(Closure::class)->count(), $this->stored(Announcement::class)->count()];

        foreach (['the closure\'s alone' => $closing, 'the announcement\'s alone' => $sending] as $who => $as) {
            $this->answered($this->declareClosure($this->closureBody([[$session, 'cancel']]), $as), 403, $who.' declaring')->assertJsonPath('error.code', 'permissionMissing');
            $this->answered($this->lift($id, $as), 403, $who.' lifting')->assertJsonPath('error.code', 'permissionMissing');
        }
        [, $both] = $this->signedIn([Permission::EventsClosureCreate, Permission::EventsClosureLift, Permission::MessagesBroadcastSend, Permission::MessagesAnnouncementCreate, Permission::MessagesAnnouncementDelete, Permission::MessagesAnnouncementEdit, Permission::MessagesBroadcastCancelSend]);
        $this->reauthentications->given = false;
        $this->answered($this->declareClosure($this->closureBody([[$session, 'cancel']]), $both), 403, 'both, stale')->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->answered($this->lift($id, $both), 403, 'both, stale lifting')->assertJsonPath('error.code', 'reauthenticationNeeded');

        $this->assertSame($before, [$this->stored(Closure::class)->count(), $this->stored(Announcement::class)->count()], 'Nothing is written.');
        $this->assertNull($this->stored(Session::class)->whereKey($session->id)->sole()->canceled_at);
        $closure = $this->stored(Closure::class)->where('public_id', $id)->sole();
        $this->assertNull($closure->lifted_at);
        $this->assertNull($this->stored(Announcement::class)->whereKey($closure->announcement_id)->sole()->retired_at, 'Nothing is retired.');
    }

    public function test_the_permission_lapsing_before_the_broadcast_is_locked_writes_nothing(): void
    {
        $this->placeTransport(['carriesEmail']);
        $session = $this->aClass(3);
        $as = $this->boardAdmin();
        $permissions = new LapsingAuthorizer($this->app->make(Authorizer::class), Permission::MessagesBroadcastSend);
        $this->swap(Authorizer::class, $permissions);
        // A declaration that sends nowhere is asked the permission before anything else alone: count how often.
        $this->declareClosure($this->closureBody(), $as)->assertStatus(201);
        $byTheOperation = $permissions->asked;
        $before = [$this->stored(Closure::class)->count(), $this->stored(Announcement::class)->count(), DB::table('broadcasts')->count()];

        // The permission lapses between the operation's asking and the announcement's own asking of the broadcast locked.
        $permissions->asked = 0;
        $permissions->lapsesAfter = $byTheOperation;
        $this->declareClosure($this->closureBody([[$session, 'cancel']], announcement: ['channels' => ['email']]), $as)
            ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');

        $this->assertGreaterThan($byTheOperation, $permissions->asked, 'Asked again of the broadcast locked.');
        $this->assertSame($before, [$this->stored(Closure::class)->count(), $this->stored(Announcement::class)->count(), DB::table('broadcasts')->count()], 'Nothing is written.');
        $this->assertNull($this->stored(Session::class)->whereKey($session->id)->sole()->canceled_at);
    }

    public function test_a_key_with_both_permissions_declares_and_lifts_in_its_own_name_and_one_with_the_closures_alone_is_refused(): void
    {
        $made = KeysAlone::make($this->app, $this->people, [Permission::EventsClosureCreate, Permission::EventsClosureLift, Permission::MessagesBroadcastSend, Permission::MessagesAnnouncementCreate, Permission::MessagesAnnouncementDelete, Permission::MessagesAnnouncementEdit, Permission::MessagesBroadcastCancelSend]);
        $unable = KeysAlone::make($this->app, $this->people, [Permission::EventsClosureCreate, Permission::EventsClosureLift]);
        $before = $this->stored(Closure::class)->count();

        $this->declareClosure($this->closureBody(), KeysAlone::headers($unable))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertSame($before, $this->stored(Closure::class)->count());
        $declared = $this->declareClosure($this->closureBody(), KeysAlone::headers($made))->assertStatus(201);
        $closure = $this->closureOf($declared);
        $this->lift($closure->public_id, KeysAlone::headers($unable))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $lifted = $this->lift($closure->public_id, KeysAlone::headers($made))->assertStatus(200);

        foreach ([(string) $declared->json('announcementId'), (string) $lifted->json('reopeningAnnouncementId')] as $announcementId) {
            $announcement = $this->announcement($announcementId);
            $this->assertSame([null, $made->key->id], [$announcement->posted_by_person_id, $announcement->posted_by_integration_key_id]);
        }
    }

    public function test_lifting_retires_the_announcement_and_posts_the_reopening_one_once(): void
    {
        $as = $this->boardAdmin();
        $declared = $this->declareClosure($this->closureBody(), $as)->assertStatus(201);
        $id = (string) $declared->json('id');
        $title = 'Open '.$this->unknownId()->value;

        $first = $this->lift($id, $as, ['title' => $title])->assertStatus(200)->assertJsonPath('state', 'lifted');
        $second = $this->lift($id, $this->boardAdmin(), ['title' => $title])->assertStatus(200);

        $this->assertSame($first->json('reopeningAnnouncementId'), $second->json('reopeningAnnouncementId'), 'The second is answered as it stands.');
        $this->assertSame(1, $this->stored(Announcement::class)->where('title', $title)->count(), 'One reopening announcement.');
        $reopening = $this->announcement((string) $first->json('reopeningAnnouncementId'));
        $this->assertSame([$title, AnnouncementStatus::Current], [$reopening->title, $reopening->status(CarbonImmutable::now())]);
        $this->assertEquals(CarbonImmutable::now(), $this->announcement((string) $declared->json('announcementId'))->retired_at, 'The closure\'s announcement is retired.');
        $this->assertSame(1, $this->closureHooks(HookName::ClosureDeclared, $id));
        $this->assertSame(1, $this->closureHooks(HookName::ClosureLifted, $id));
    }

    public function test_a_lift_after_the_announcement_ended_leaves_it_as_it_was_and_posts_the_reopening_one(): void
    {
        $as = $this->boardAdmin();
        $retired = $this->declareClosure($this->closureBody(), $as)->assertStatus(201);
        $announcementId = (string) $retired->json('announcementId');
        $this->callOperationFromRead('DELETE', '/api/v1/announcements/'.$announcementId, headers: $as)->assertStatus(200);
        $retiredAt = $this->announcement($announcementId)->retired_at;
        $ended = $this->declareClosure($this->closureBody([], 0, 1), $as)->assertStatus(201);
        $this->travel(2)->days();

        foreach ([$retired, $ended] as $declared) {
            $lifted = $this->lift((string) $declared->json('id'), $this->boardAdmin())->assertStatus(200)->assertJsonPath('state', 'lifted');
            $this->assertSame(AnnouncementStatus::Current, $this->announcement((string) $lifted->json('reopeningAnnouncementId'))->status(CarbonImmutable::now()));
        }

        $this->assertEquals($retiredAt, $this->announcement($announcementId)->retired_at, 'Retired once, when it was.');
        $this->assertNull($this->announcement((string) $ended->json('announcementId'))->retired_at, 'One ended by its end is left as it is.');
        $this->travelBack();
    }

    public function test_a_reopening_announcement_whose_end_has_passed_is_refused_and_nothing_changes(): void
    {
        $as = $this->boardAdmin();
        $declared = $this->declareClosure($this->closureBody(), $as)->assertStatus(201);

        $refused = $this->lift((string) $declared->json('id'), $as, ['endsAt' => self::iso(CarbonImmutable::now()->subHour())])
            ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');

        $this->assertSame(['announcement.endsAt'], array_keys((array) $refused->json('error.fields')));
        $this->assertNull($this->closureOf($declared)->lifted_at);
        $this->assertNull($this->announcement((string) $declared->json('announcementId'))->retired_at);
    }

    public function test_a_reopening_announcement_refused_at_its_write_leaves_the_closure_not_lifted_and_its_announcement_not_retired(): void
    {
        $this->placeTransport(['carriesEmail']);
        $as = $this->boardAdmin();
        $declared = $this->declareClosure($this->closureBody(), $as)->assertStatus(201);
        $title = 'Open '.$this->unknownId()->value;
        $broadcasts = DB::table('broadcasts')->count();
        $this->settings->set(SystemSettings::ORGANIZATION_POSTAL_ADDRESS, '');

        $this->lift((string) $declared->json('id'), $as, ['title' => $title, 'channels' => ['email']])
            ->assertStatus(422)->assertJsonPath('error.code', 'settingsNeeded');

        $closure = $this->closureOf($declared);
        $this->assertSame([null, null], [$closure->lifted_at, $closure->reopening_announcement_id], 'Not lifted.');
        $this->assertNull($this->announcement((string) $declared->json('announcementId'))->retired_at, 'The closure\'s announcement is not retired.');
        $this->assertSame(0, $this->stored(Announcement::class)->where('title', $title)->count(), 'No reopening announcement.');
        $this->assertSame($broadcasts, DB::table('broadcasts')->count(), 'No broadcast.');
        $this->assertSame(0, $this->closureHooks(HookName::ClosureLifted, (string) $declared->json('id')));
    }

    public function test_the_permission_lapsing_before_the_broadcast_is_locked_on_a_lift_changes_nothing(): void
    {
        $this->placeTransport(['carriesEmail']);
        $as = $this->boardAdmin();
        $counted = $this->declareClosure($this->closureBody(), $as)->assertStatus(201);
        $declared = $this->declareClosure($this->closureBody(), $as)->assertStatus(201);
        $permissions = new LapsingAuthorizer($this->app->make(Authorizer::class), Permission::MessagesBroadcastSend);
        $this->swap(Authorizer::class, $permissions);
        // A lift that sends nowhere is asked the permission by the operation alone: count how often.
        $this->lift((string) $counted->json('id'), $as)->assertStatus(200);
        $byTheOperation = $permissions->asked;
        $before = [$this->stored(Announcement::class)->count(), DB::table('broadcasts')->count()];

        // The permission lapses between the operation's asking and the announcement's own asking of the broadcast locked.
        $permissions->asked = 0;
        $permissions->lapsesAfter = $byTheOperation;
        $this->lift((string) $declared->json('id'), $as, ['channels' => ['email']])
            ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');

        $this->assertGreaterThan($byTheOperation, $permissions->asked, 'Asked again of the broadcast locked.');
        $this->assertSame($before, [$this->stored(Announcement::class)->count(), DB::table('broadcasts')->count()], 'Nothing is written.');
        $this->assertNull($this->closureOf($declared)->lifted_at, 'Not lifted.');
        $this->assertNull($this->announcement((string) $declared->json('announcementId'))->retired_at, 'The closure\'s announcement is not retired.');
    }

    public function test_no_notice_of_a_closures_own_is_left_in_the_catalogue(): void
    {
        $catalogue = $this->app->make(NotificationCatalogue::class);

        foreach (['events.closure', 'events.closureLifted', 'events.closureToChannel', 'events.closureLiftedToChannel'] as $key) {
            $this->assertNull($catalogue->find($key), $key);
        }
        $this->assertNotNull($catalogue->find('events.closureInstructorAsked'));
    }
}
