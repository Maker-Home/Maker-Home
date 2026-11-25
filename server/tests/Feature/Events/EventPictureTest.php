<?php

declare(strict_types=1);

namespace Tests\Feature\Events;

use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Events\EventAudience;
use App\Enums\Events\EventRegistration;
use App\Http\Requests\Events\SetEventPictureRequest;
use App\Jobs\Registrations\SendRegistrationNotice;
use App\Listeners\Registrations\TellRegistrationsOfMovedEvent;
use App\Models\Events\Event;
use App\Models\Events\EventPicture;
use App\Models\Files\StoredFile;
use App\Models\People\Person;
use App\Services\Audit\MigrationWindow;
use App\Services\Events\EventBook;
use App\Services\Events\EventPictures;
use App\Services\Events\EventPicturesTable;
use App\Services\SecondFactor\SecondFactorService;
use App\Support\EventGround\EventCategoryFacts;
use App\Support\Hooks\HookAnnouncement;
use App\Support\IntegrationKeys\MadeKey;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Database\Fixtures\RegistrationFixture;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Once;
use Illuminate\Testing\TestResponse;
use PragmaRX\Google2FA\Google2FA;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Files\LocalStorageInTest;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * An event's one picture through the operations (docs/design.md EVT-38, EVT-2, EVT-15, SEC-17): set in
 * place of the one it had, each time under a new id, the earlier one's file and record gone; removed; read
 * back byte for byte by exactly those who read the event whole, and by the admins who read every event;
 * an old id not found as one that never was, and a draft's or a private event's not found alike, whether or not it is there; given on every answer of the event but the short one and a
 * walk-in code's; set no more once the event is canceled, though still removed; a change of a published event's picture announced as a change that
 * tells nobody registered; and copied to each repeat and to an event started from another. Until the
 * migration that adds its table has run, events are answered, made and repeated with none. Who may see or
 * change it is a permission, so that part has its full set, the clock stopped. On a local disk store of
 * files of the test's own.
 */
final class EventPictureTest extends EventsTestCase
{
    use LocalStorageInTest;

    private EventCategoryFacts $category;

    /** @var array<string, string> */
    private array $admin;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->useLocalStorageRoot();
        $this->placeLocalStorage();
        $this->category = $this->ground->category();
        [, $this->admin] = $this->admin();
    }

    /**
     * Call an operation with a body that is not JSON, forgetting the picture's form request after it.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path, with any query.
     * @param  string  $body  The body as it is sent.
     * @param  string  $contentType  What it is said to be.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    #[\Override]
    protected function callOperationWithBody(string $method, string $uri, string $body, string $contentType, array $headers = []): TestResponse
    {
        Once::flush();
        $response = parent::callOperationWithBody($method, $uri, $body, $contentType, $headers);
        $this->app->forgetInstance(SetEventPictureRequest::class);

        return $response;
    }

    public function test_a_published_event_open_to_everyone_gives_its_picture_to_a_visitor_and_one_for_members_to_a_member_alone(): void
    {
        $this->freezeTime();
        $open = $this->event('Open night');
        $forMembers = $this->event('Members social', ['audience' => EventAudience::Members]);
        $first = self::png(40, 30).random_bytes(200);
        $id = $this->idOf($this->set($open, $first)->assertStatus(200));
        $membersId = $this->idOf($this->set($forMembers, self::png(3, 3))->assertStatus(200));
        [, $member] = $this->signedIn(person: $this->member());

        $file = $this->read($open, $id)->assertStatus(200);
        $this->assertSame($first, $file->streamedContent(), 'A visitor is given it byte for byte.');
        $this->assertSame('image/png', $file->headers->get('Content-Type'));
        $this->read($forMembers, $membersId, $member)->assertStatus(200);
        $this->read($forMembers, $membersId)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->read($forMembers, $membersId, $this->signedIn()[1])->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->read($open, $membersId)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
    }

    public function test_a_draft_a_private_event_a_replaced_picture_and_a_removed_one_are_all_not_found_alike(): void
    {
        $this->freezeTime();
        $draft = $this->event('Draft night', publish: false);
        $private = $this->event('Private booking', ['private' => true], publish: false);
        $open = $this->event('Open night');
        $draftId = $this->idOf($this->set($draft, self::png(2, 2))->assertStatus(200));
        $privateId = $this->idOf($this->set($private, self::png(2, 2))->assertStatus(200));
        $replaced = $this->idOf($this->set($open, self::png(2, 2))->assertStatus(200));
        $now = $this->idOf($this->set($open, self::png(3, 3))->assertStatus(200));
        $gone = $this->event('Gone night');
        $removed = $this->idOf($this->set($gone, self::png(2, 2))->assertStatus(200));
        $this->remove($gone)->assertStatus(200);
        [, $member] = $this->signedIn(person: $this->member());

        $answers = [];
        foreach ([[$draft, $draftId], [$private, $privateId], [$open, $replaced], [$gone, $removed]] as [$event, $id]) {
            foreach ([[], $member] as $headers) {
                $answer = $this->read($event, $id, $headers)->assertStatus(404);
                $answers[] = array_diff_key((array) $answer->json('error'), ['requestId' => true]);
            }
        }
        $this->assertCount(1, array_unique(array_map(static fn (array $answer): string => (string) json_encode($answer), $answers)), 'Every case is answered not found, the same.');
        $this->read($open, $now)->assertStatus(200);
        $this->read($open, $this->unknownId()->value)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
    }

    public function test_an_admin_who_reads_every_event_reads_a_drafts_picture_and_nobody_else_does(): void
    {
        $this->freezeTime();
        $draft = $this->event('Draft night', publish: false);
        $bytes = self::jpeg(64, 48);
        $id = $this->idOf($this->set($draft, $bytes)->assertStatus(200));
        $replaced = $this->idOf($this->set($draft, self::png(2, 2))->assertStatus(200));
        [, $reader] = $this->signedIn([Permission::EventsEventView, Permission::EventsEventPublisherView]);
        [, $other] = $this->signedIn([Permission::MembersItemCreate, Permission::MembersItemEdit]);

        $this->assertSame(self::png(2, 2), $this->managed($draft, $replaced, $reader)->assertStatus(200)->streamedContent());
        $this->managed($draft, $id, $reader)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->managed($draft, $replaced, $other)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->managed($draft, $replaced)->assertStatus(401);
        $this->callOperation('GET', '/api/v1/events/'.$draft->public_id, headers: $reader)->assertStatus(200)->assertJsonPath('picture.id', $replaced);
    }

    public function test_an_admin_and_a_key_that_read_every_event_fetch_a_drafts_picture_where_the_event_is_read_and_a_member_is_refused_as_before(): void
    {
        $this->freezeTime();
        $draft = $this->event('Draft night', publish: false);
        $id = $this->idOf($this->set($draft, self::png(2, 2))->assertStatus(200));
        [, $reader] = $this->signedIn([Permission::EventsEventView, Permission::EventsEventPublisherView]);
        $key = KeysAlone::headers(KeysAlone::make($this->app, $this->people, [Permission::EventsEventView, Permission::EventsEventPublisherView]));
        [, $member] = $this->signedIn(person: $this->member());

        foreach (['an admin' => $reader, 'a key' => $key] as $who => $headers) {
            $this->callOperation('GET', '/api/v1/events/'.$draft->public_id, headers: $headers)->assertStatus(200)->assertJsonPath('picture.id', $id);
            $this->assertSame(self::png(2, 2), $this->read($draft, $id, $headers)->assertStatus(200)->streamedContent(), $who);
        }
        $none = $this->read($draft, $this->unknownId()->value, $member)->assertStatus(404);
        $refused = $this->read($draft, $id, $member)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->assertSame(array_diff_key((array) $none->json('error'), ['requestId' => true]), array_diff_key((array) $refused->json('error'), ['requestId' => true]), 'A member is answered in the same words as for a picture that is not there.');
    }

    public function test_both_writes_need_the_permission_to_change_the_events_text_and_change_nothing_without_it(): void
    {
        $this->freezeTime();
        $event = $this->event('Open night');
        $id = $this->idOf($this->set($event, self::png(2, 2))->assertStatus(200));
        [, $reader] = $this->signedIn([Permission::EventsEventView, Permission::EventsEventPublisherView]);
        $unable = KeysAlone::make($this->app, $this->people, [Permission::EventsEventView, Permission::EventsEventPublisherView]);
        [, $token] = $this->signedInWithPersonalToken([Permission::EventsEventView, Permission::EventsEventPublisherView]);

        // A person who neither teaches the event nor holds the permission, a key and a personal token are
        // each refused naming the permission.
        foreach (['a reader' => [$reader, 403, 'permissionMissing'], 'a key' => [KeysAlone::headers($unable), 403, 'permissionMissing'], 'a personal token' => [$token, 403, 'permissionMissing']] as $who => [$headers, $status, $code]) {
            $this->assertSame([$status, $code], [$this->set($event, self::png(5, 5), $headers)->getStatusCode(), $this->set($event, self::png(5, 5), $headers)->json('error.code')], $who);
            $this->assertSame([$status, $code], [$this->remove($event, $headers)->getStatusCode(), $this->remove($event, $headers)->json('error.code')], $who);
        }
        $this->set($event, self::png(5, 5), [])->assertStatus(401);
        $this->remove($event, [])->assertStatus(401);

        $this->assertSame([$id], $this->stored(EventPicture::class)->where('event_id', $event->id)->pluck('public_id')->all(), 'Nothing changed.');
    }

    public function test_a_key_with_the_permission_sets_and_removes_a_picture_and_the_trail_names_the_key(): void
    {
        $this->freezeTime();
        $event = $this->event('Open night');
        $made = KeysAlone::make($this->app, $this->people, [Permission::EventsEventTextEdit]);

        $id = $this->idOf($this->set($event, self::png(6, 4), KeysAlone::headers($made))->assertStatus(200));

        $this->assertActorIsTheKey($id, $made);
        $this->remove($event, KeysAlone::headers($made))->assertStatus(200);
        $this->assertActorIsTheKey($id, $made);
        $this->assertSame(0, $this->stored(EventPicture::class)->where('event_id', $event->id)->count());
    }

    public function test_a_personal_token_sets_and_removes_a_picture_as_its_person(): void
    {
        $this->freezeTime();
        $event = $this->event('Open night');
        $person = $this->withFactor();
        $token = $this->callers->withPersonalToken($person)['headers'];
        $this->give($person, [Permission::EventsEventTextEdit]);

        $id = $this->idOf($this->set($event, self::png(6, 4), $token)->assertStatus(200));

        $this->assertActorIsThePerson($id, $person);
        $this->remove($event, $token)->assertStatus(200);
        $this->assertActorIsThePerson($id, $person);
    }

    public function test_a_picture_set_again_has_a_new_id_and_the_earlier_ones_file_and_record_are_gone(): void
    {
        $event = $this->event('Open night');
        $first = $this->set($event, self::png(40, 30), 'image/gif')->assertStatus(200);
        $earlier = $this->stored(EventPicture::class)->where('public_id', $this->idOf($first))->sole();

        $second = $this->set($event, self::webp(800, 600))->assertStatus(200);

        $this->assertSame(['id', 'type', 'sizeBytes', 'width', 'height'], array_keys((array) $first->json('picture')), 'The event is answered, naming its picture.');
        $this->assertSame(['png', 40, 30], [$first->json('picture.type'), $first->json('picture.width'), $first->json('picture.height')], 'Its type is read from its bytes, never from what it is said to be.');
        $this->assertSame(['webp', 800, 600], [$second->json('picture.type'), $second->json('picture.width'), $second->json('picture.height')]);
        $this->assertNotSame($first->json('picture.id'), $second->json('picture.id'));
        $this->assertNotSame($first->json('etag'), $second->json('etag'), 'The event\'s tag moves with its picture.');
        $this->assertSame(0, $this->stored(EventPicture::class)->whereKey($earlier->id)->count());
        $this->assertSame(0, $this->stored(StoredFile::class)->where('purpose', EventPictures::PURPOSE)->where('owner_id', $earlier->id)->count(), 'Its file is gone.');
        $this->assertSame(1, $this->stored(StoredFile::class)->where('purpose', EventPictures::PURPOSE)->where('owner_id', $this->stored(EventPicture::class)->where('event_id', $event->id)->sole()->id)->whereNull('encrypted_key')->count(), 'A picture is no person\'s, so it is not kept encrypted.');
    }

    public function test_every_answer_of_the_event_carries_its_picture_but_the_short_one(): void
    {
        $open = $this->event('Open night');
        $bare = $this->event('Bare night');
        $forMembers = $this->event('Members social', ['audience' => EventAudience::Members]);
        $picture = $this->set($open, self::png(8, 6))->assertStatus(200)->json('picture');
        $this->set($forMembers, self::png(8, 6))->assertStatus(200);

        $this->callOperation('GET', '/api/v1/events/'.$open->public_id)->assertStatus(200)->assertJsonPath('picture', $picture);
        $this->callOperation('GET', '/api/v1/events/'.$bare->public_id)->assertStatus(200)->assertJsonMissingPath('picture');
        $this->callOperation('GET', '/api/v1/events/'.$forMembers->public_id)->assertStatus(200)->assertJsonPath('whole', false)->assertJsonMissingPath('picture');
        $listed = array_values(array_filter((array) $this->callOperation('GET', '/api/v1/events?'.$this->span($this->category->id))->assertStatus(200)->json('items'), static fn (array $item): bool => $item['id'] === $open->public_id));
        $this->assertSame($picture, $listed[0]['picture'], 'The calendar\'s list gives it.');
        $managed = array_values(array_filter((array) $this->callOperation('GET', '/api/v1/events?state=draft,published,private,canceled&limit=200&categoryId='.$this->category->id, headers: $this->admin)->assertStatus(200)->json('items'), static fn (array $item): bool => $item['id'] === $open->public_id));
        $this->assertSame($picture, $managed[0]['picture'], 'The admins\' list gives it.');
    }

    public function test_a_file_that_is_no_picture_is_refused_and_keeps_nothing(): void
    {
        $event = $this->event('Open night');
        $id = $this->idOf($this->set($event, self::png(2, 2))->assertStatus(200));

        $this->set($event, '%PDF-1.7 not a picture')->assertStatus(422)->assertJsonPath('error.code', 'fileRefused');
        $this->set($event, self::png(EventPictures::MAX_WIDTH + 1, 10))->assertStatus(422)->assertJsonPath('error.code', 'fileRefused');

        $this->assertSame([$id], $this->stored(EventPicture::class)->where('event_id', $event->id)->pluck('public_id')->all(), 'The picture it had stands.');
    }

    public function test_a_canceled_events_picture_is_set_no_more_but_is_removed_announcing_nothing(): void
    {
        $event = $this->event('Open night');
        $id = $this->idOf($this->set($event, self::png(2, 2))->assertStatus(200));
        $this->assertInstanceOf(Event::class, $this->app->make(EventBook::class)->cancel($event, 'The building is closed.'));
        $this->hooks->announced = [];

        $this->set($event, self::png(3, 3))->assertStatus(409)->assertJsonPath('error.code', 'eventCanceled')->assertJsonPath('error.message', 'This event was canceled, and changes no more.');
        $this->assertSame([$id], $this->stored(EventPicture::class)->where('event_id', $event->id)->pluck('public_id')->all());
        $this->remove($event)->assertStatus(200);

        $this->assertSame(0, $this->stored(EventPicture::class)->where('event_id', $event->id)->count(), 'A picture that should not be shown can be taken down.');
        $this->read($event, $id)->assertStatus(404);
        $this->assertSame([], $this->eventHooks(), 'Its listings are canceled already, so nothing is announced.');
    }

    public function test_an_event_walk_in_codes_answer_carries_no_picture(): void
    {
        $teacher = $this->people->withSignIn();
        $event = $this->events->event('Members class', [$this->category], self::elsewhere(), $this->at(7), ['audience' => EventAudience::Members, 'registration' => EventRegistration::Here, 'agreementsAsked' => false, 'prices.member' => $this->money(0), 'prices.nonmember' => $this->money(0)], instructors: [$teacher]);
        $this->set($event, self::png(4, 4))->assertStatus(200);
        [, $maker] = $this->signedIn(person: $teacher);
        $made = $this->callOperationFromRead('POST', '/api/v1/events/'.$event->public_id.'/walkInCodes', null, [...$maker, 'Idempotency-Key' => 'walk-in-'.$this->unknownId()->value])->assertStatus(201);

        $read = $this->callOperation('GET', '/api/v1/eventWalkInCodes/'.$made->json('id').'?secret='.urlencode((string) $made->json('secret')))->assertStatus(200);

        $read->assertJsonPath('event.whole', true)->assertJsonMissingPath('event.picture');
    }

    public function test_removing_a_picture_from_an_event_with_none_is_not_found(): void
    {
        $event = $this->event('Open night');

        $this->remove($event)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
    }

    public function test_a_change_of_a_published_events_picture_is_announced_as_a_change_and_tells_nobody_registered(): void
    {
        $event = $this->event('Open night', ['registration' => EventRegistration::Here, 'agreementsAsked' => false, 'prices.member' => $this->money(0), 'prices.nonmember' => $this->money(0)]);
        $draft = $this->event('Draft night', publish: false);
        $this->app->make(RegistrationFixture::class)->registered($event, $this->member());
        $this->hooks->announced = [];

        $this->set($event, self::png(2, 2))->assertStatus(200);
        $this->remove($event)->assertStatus(200);
        $this->set($draft, self::png(2, 2))->assertStatus(200);

        $changes = array_values(array_filter($this->eventHooks(), static fn (array $hook): bool => $hook[0] === HookName::EventChanged));
        $this->assertSame([[$event->public_id, ['picture']], [$event->public_id, ['picture']]], array_map(static fn (array $hook): array => [$hook[1]['eventId'], $hook[2]], $changes), 'A draft announces nothing.');
        $jobs = static fn (): int => DB::table('jobs')->where('payload', 'like', '%'.addslashes(addslashes(SendRegistrationNotice::class)).'%')->count();
        $before = $jobs();
        $hook = new HookAnnouncement($this->ids->next(), HookName::EventChanged, HookAnnouncement::VERSION, CarbonImmutable::now()->toDateTimeImmutable(), ['eventId' => $event->public_id], ['picture'], [], null, null, null);
        $this->app->make(TellRegistrationsOfMovedEvent::class)->handle($hook);
        $this->assertSame($before, $jobs(), 'A new picture is no move, so nobody registered is told.');
    }

    public function test_each_repeat_and_an_event_started_from_another_begin_with_a_copy_of_its_own(): void
    {
        $event = $this->event('Open night');
        $bytes = self::png(12, 9).random_bytes(500);
        $id = $this->idOf($this->set($event, $bytes)->assertStatus(200));

        $repeats = (array) $this->callOperationFromRead('POST', '/api/v1/events/'.$event->public_id.'/repeat', ['recurrence' => ['frequency' => 'weekly', 'count' => 3]], [...$this->admin, 'Idempotency-Key' => 'repeat-'.$this->unknownId()->value])->assertStatus(201)->json('items');
        $started = $this->callOperationFromRead('POST', '/api/v1/events', ['fromEventId' => $event->public_id, 'meetings' => [['startsAt' => self::iso($this->at(30)), 'endsAt' => self::iso($this->at(30, 20))]]], [...$this->admin, 'Idempotency-Key' => 'event-'.$this->unknownId()->value])->assertStatus(201);

        $copies = [...array_map(static fn (array $repeat): array => [$repeat['id'], $repeat['picture']['id']], $repeats), [$started->json('id'), $started->json('picture.id')]];
        $this->assertCount(3, $copies);
        $ids = array_column($copies, 1);
        $this->assertCount(4, array_unique([$id, ...$ids]), 'Each has a picture of its own.');
        foreach ($copies as [$eventId, $pictureId]) {
            $copy = $this->stored(Event::class)->where('public_id', $eventId)->sole();
            $this->assertSame($bytes, $this->managed($copy, (string) $pictureId, $this->admin)->assertStatus(200)->streamedContent());
        }
        $this->remove($event)->assertStatus(200);
        $this->read($this->stored(Event::class)->where('public_id', $copies[0][0])->sole(), (string) $copies[0][1])->assertStatus(200);
    }

    public function test_while_the_migration_is_pending_events_are_answered_made_and_repeated_with_no_picture(): void
    {
        $event = $this->event('Open night');
        $window = $this->app->make(MigrationWindow::class);

        DB::beginTransaction();
        try {
            $window->during(static function (): void {
                DB::statement('DROP TABLE event_pictures');
            });
            $this->app->instance(EventPicturesTable::class, new EventPicturesTable($this->app->make(ConnectionResolverInterface::class)));

            $this->callOperation('GET', '/api/v1/events/'.$event->public_id)->assertStatus(200)->assertJsonMissingPath('picture');
            $this->callOperation('GET', '/api/v1/events/'.$event->public_id, headers: $this->admin)->assertStatus(200)->assertJsonMissingPath('picture');
            $this->callOperationFromRead('POST', '/api/v1/events/'.$event->public_id.'/repeat', ['recurrence' => ['frequency' => 'weekly', 'count' => 2]], [...$this->admin, 'Idempotency-Key' => 'repeat-'.$this->unknownId()->value])->assertStatus(201);
            $this->assertFalse(Schema::hasTable('event_pictures'), 'Nothing asked of a table that is not there.');
        } finally {
            DB::rollBack();
            $this->app->instance(EventPicturesTable::class, new EventPicturesTable($this->app->make(ConnectionResolverInterface::class)));
        }
    }

    /**
     * A general event for everyone, a week from now, elsewhere, published unless asked not to be.
     *
     * @param  string  $title  Its title.
     * @param  array<string, mixed>  $facts  Any other facts, as the events fixture takes them.
     * @param  bool  $publish  Whether it is published.
     */
    private function event(string $title, array $facts = [], bool $publish = true): Event
    {
        return $this->events->event($title, [$this->category], self::elsewhere(), $this->at(7), ['registration' => EventRegistration::None, ...$facts], publish: $publish);
    }

    /**
     * Set an event's picture.
     *
     * @param  Event  $event  The event.
     * @param  string  $picture  The picture's bytes.
     * @param  string|array<string, string>  $as  What it is said to be, or the headers, as the admin where a type is given.
     * @return TestResponse<Response>
     */
    private function set(Event $event, string $picture, string|array $as = 'image/png'): TestResponse
    {
        [$type, $headers] = is_string($as) ? [$as, $this->admin] : ['image/png', $as];

        return $this->callOperationWithBody('PUT', '/api/v1/events/'.$event->public_id.'/picture', $picture, $type, $this->withTagOfWritten('PUT', '/api/v1/events/'.$event->public_id.'/picture', null, $headers));
    }

    /**
     * Remove an event's picture.
     *
     * @param  Event  $event  The event.
     * @param  ?array<string, string>  $headers  Who asks; null for the admin.
     * @return TestResponse<Response>
     */
    private function remove(Event $event, ?array $headers = null): TestResponse
    {
        return $this->callOperationFromRead('DELETE', '/api/v1/events/'.$event->public_id.'/picture', headers: $headers ?? $this->admin);
    }

    /**
     * Read an event's picture from the calendar.
     *
     * @param  Event  $event  The event.
     * @param  string  $id  The picture's id.
     * @param  array<string, string>  $headers  Who asks; none for a visitor.
     * @return TestResponse<Response>
     */
    private function read(Event $event, string $id, array $headers = []): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/events/'.$event->public_id.'/pictures/'.$id, headers: $headers);
    }

    /**
     * Read an event's picture as the admins who read every event do.
     *
     * @param  Event  $event  The event.
     * @param  string  $id  The picture's id.
     * @param  array<string, string>  $headers  Who asks; none for nobody signed in.
     * @return TestResponse<Response>
     */
    private function managed(Event $event, string $id, array $headers = []): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/managedEvents/'.$event->public_id.'/pictures/'.$id, headers: $headers);
    }

    /**
     * The id of the picture an answer of setting one names.
     *
     * @param  TestResponse<Response>  $answer  The answer.
     */
    private function idOf(TestResponse $answer): string
    {
        return (string) $answer->json('picture.id');
    }

    /**
     * A member in good standing.
     */
    private function member(): Person
    {
        $person = $this->people->withSignIn();
        $this->fixture->inGoodStanding(holder: $person);

        return $person;
    }

    /**
     * A person with a sign-in and an authenticator set up, so a role's powers are live for their token.
     */
    private function withFactor(): Person
    {
        $person = $this->people->withSignIn();
        $factors = $this->app->make(SecondFactorService::class);
        $secret = $factors->newAuthenticator($person)->secret;
        $this->assertNotInstanceOf(Refusal::class, $factors->setUpAuthenticator($person, 'Phone', $secret, $this->app->make(Google2FA::class)->getCurrentOtp($secret)));

        return $person;
    }

    /**
     * The last audit entry of a picture names the key and no person.
     *
     * @param  string  $recordId  The picture's id.
     * @param  MadeKey  $made  The key.
     */
    private function assertActorIsTheKey(string $recordId, MadeKey $made): void
    {
        $entry = DB::table('audit_entries')->where('record_public_id', $recordId)->orderByDesc('sequence')->first();
        $this->assertNotNull($entry, $recordId);
        $this->assertSame(['integrationKey', $made->key->public_id, null], [$entry->actor_type, $entry->actor_integration_key_id, $entry->actor_person_id], $recordId);
    }

    /**
     * The last audit entry of a picture names the person and no key.
     *
     * @param  string  $recordId  The picture's id.
     * @param  Person  $person  The person.
     */
    private function assertActorIsThePerson(string $recordId, Person $person): void
    {
        $entry = DB::table('audit_entries')->where('record_public_id', $recordId)->orderByDesc('sequence')->first();
        $this->assertNotNull($entry, $recordId);
        $this->assertSame(['person', null, $person->public_id], [$entry->actor_type, $entry->actor_integration_key_id, $entry->actor_person_id], $recordId);
    }

    /**
     * A PNG picture of a width and height: its signature, its header, its pixels and its end.
     *
     * @param  int  $width  Its width in pixels.
     * @param  int  $height  Its height in pixels.
     */
    private static function png(int $width, int $height): string
    {
        $chunk = static fn (string $type, string $data): string => pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
        $pixels = (string) gzcompress($width * $height > 1_000_000 ? '' : str_repeat("\0".str_repeat("\xFF\x80\x00", $width), $height));

        return "\x89PNG\r\n\x1A\n".$chunk('IHDR', pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0)).$chunk('IDAT', $pixels).$chunk('IEND', '');
    }

    /**
     * The start of a JPEG picture of a width and height: its start, its JFIF segment, the frame's header
     * that gives the width and height, then its end.
     *
     * @param  int  $width  Its width in pixels.
     * @param  int  $height  Its height in pixels.
     */
    private static function jpeg(int $width, int $height): string
    {
        return "\xFF\xD8\xFF\xE0".pack('n', 16)."JFIF\0\x01\x01\0\0\x01\0\x01\0\0"
            ."\xFF\xC0".pack('n', 17)."\x08".pack('nn', $height, $width)."\x03\x01\x11\x00\x02\x11\x00\x03\x11\x00\xFF\xD9";
    }

    /**
     * A WebP picture's header of a width and height, in its extended form.
     *
     * @param  int  $width  Its width in pixels.
     * @param  int  $height  Its height in pixels.
     */
    private static function webp(int $width, int $height): string
    {
        $header = 'VP8X'.pack('V', 10)."\0\0\0\0".substr(pack('V', $width - 1), 0, 3).substr(pack('V', $height - 1), 0, 3);

        return 'RIFF'.pack('V', 4 + strlen($header)).'WEBP'.$header;
    }
}
