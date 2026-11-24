<?php

declare(strict_types=1);

namespace Tests\Feature\Events;

use App\Enums\Catalogue\Permission;
use App\Models\Events\Event;
use App\Models\Events\EventLink;
use App\Services\Courses\CourseInstructors;
use App\Services\Events\EventBook;
use App\Services\Events\EventInstructors;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Documents\LinkDocumentsTest;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * Who sets the links an event lists of its own (docs/design.md EVT-11, EVT-15, PRM-15): the full set, as
 * permissions are. An instructor of the class adds, edits, orders and removes them, each change audited as a
 * change of the event and nothing announced; an instructor of another class of the same course, an instructor of
 * the course who does not teach this class, a registrant, a former instructor, an instructor after the class's
 * attendance is submitted and the instructor of a canceled class are each answered as for an event that does not
 * exist, and change nothing; the events role sets them after attendance is submitted, and is refused a canceled
 * event; a personal token of the instructor and a key given the permission each set them. A range of a run is set
 * only where the caller may set every event of it, and one refusal changes none. Setting them writes no document
 * and no course's list of documents (section 4 of the class links' design, point 1; an instructor's changeCourse
 * naming documentIds is refused in {@see LinkDocumentsTest}).
 */
final class EventLinksSetTest extends InstructorClassActsTestCase
{
    /** Two links, as an instructor sends them. */
    private const array TWO = [
        ['title' => 'Slides', 'address' => 'https://slides.example.com/intro'],
        ['title' => 'Safety video', 'address' => 'https://video.example.com/watch/safety'],
    ];

    public function test_an_instructor_adds_edits_orders_and_removes_the_links_of_their_class_audited_and_announced_nowhere(): void
    {
        // A member teaches it, so the class for members is answered whole to them.
        $class = $this->aClass();
        $teacher = $this->member(null);
        $this->teach($class, [$teacher]);
        [, $as] = $this->signedIn(person: $teacher);
        $hooks = DB::table('hook_outbox')->count();
        $documents = [DB::table('documents')->count(), DB::table('course_documents')->count()];

        $this->setLinks($class, [...self::TWO, ['title' => 'Plans', 'address' => 'HTTPS://Files.Example.COM/plans one.pdf']], $as)->assertStatus(200)
            ->assertJsonPath('links', [...self::TWO, ['title' => 'Plans', 'address' => 'https://files.example.com/plans%20one.pdf']])
            ->assertJsonPath('yours.maySetLinks', true);
        $this->assertSame(['Slides', 'Safety video', 'Plans'], $this->titles($class));
        $entry = DB::table('audit_entries')->where('record_table', 'event_links')->orderByDesc('sequence')->first();
        $this->assertNotNull($entry);
        $this->assertSame(['person', $teacher->public_id], [$entry->actor_type, $entry->actor_person_id], 'The trail names who set them.');

        $this->setLinks($class, [self::TWO[1], ['title' => 'Slides, revised', 'address' => 'https://slides.example.com/intro-2']], $as)->assertStatus(200)
            ->assertJsonPath('links', [self::TWO[1], ['title' => 'Slides, revised', 'address' => 'https://slides.example.com/intro-2']]);
        $this->assertSame(['Safety video', 'Slides, revised'], $this->titles($class));
        $this->setLinks($class, [], $as)->assertStatus(200)->assertJsonPath('links', []);
        $this->assertSame([], $this->titles($class));

        $this->assertSame($hooks, DB::table('hook_outbox')->count(), 'Nothing is announced.');
        $this->assertSame($documents, [DB::table('documents')->count(), DB::table('course_documents')->count()], 'No document and no course\'s list of documents is written.');
    }

    public function test_an_address_that_is_no_web_address_and_more_than_twenty_links_are_refused(): void
    {
        [$class, $teacher] = $this->taughtClass();
        [, $as] = $this->signedIn(person: $teacher);

        foreach (['javascript:alert(1)', 'ftp://files.example.com/a', 'https://user:secret@example.com/', 'slides'] as $address) {
            $this->setLinks($class, [['title' => 'Slides', 'address' => $address]], $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed')
                ->assertJsonPath('error.fields', ['links.0.address' => 'Enter a web address that starts with http:// or https://.']);
        }
        $this->setLinks($class, array_fill(0, 21, self::TWO[0]), $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->setLinks($class, [['title' => "Two\nlines", 'address' => self::TWO[0]['address']]], $as)->assertStatus(400);
        $this->setLinks($class, [[...self::TWO[0], 'opens' => 'here']], $as)->assertStatus(400);
        $this->setLinks($class, self::TWO, $as, 'allEvents')->assertStatus(400)->assertJsonPath('error.fields.range', 'This event is not part of a run.');

        $this->assertSame([], $this->titles($class));
    }

    public function test_nobody_who_does_not_teach_the_class_sets_its_links(): void
    {
        $course = $this->ground->membersCourse($this->money(0), 10);
        [$class, $teacher] = $this->taughtClass(courseId: $course->id);
        [, $siblingTeacher] = $this->taughtClass(10, $course->id);
        $onTheCourse = $this->people->withSignIn();
        $this->assertTrue($this->app->make(CourseInstructors::class)->add(null, $this->courseOf($class), $onTheCourse));
        $registrant = $this->member(null);
        $this->registered($class, $registrant);
        $cases = [
            'an instructor of another class of the same course' => $siblingTeacher,
            'an instructor of the course who does not teach this class' => $onTheCourse,
            'a registrant' => $registrant,
            'a member with no relationship' => $this->member(null),
        ];
        foreach ($cases as $what => $person) {
            $this->assertNotFound($class, $this->signedIn(person: $person)[1], $what);
        }

        [, $as] = $this->signedIn(person: $teacher);
        $this->setLinks($class, self::TWO, $as)->assertStatus(200);
    }

    public function test_a_former_instructor_and_the_instructor_after_attendance_is_submitted_set_no_more_and_the_events_role_still_does(): void
    {
        [$class, $teacher] = $this->taughtClass(1);
        [, $as] = $this->signedIn(person: $teacher);
        $this->setLinks($class, self::TWO, $as)->assertStatus(200);
        [$taken, $former] = $this->taughtClass(5);
        [, $formerAs] = $this->signedIn(person: $former);
        $this->teach($taken, [$this->people->withSignIn()]);

        $this->assertNotFound($taken, $formerAs, 'a former instructor');

        // Its meeting has ended, so only the submitted attendance ends the instructor's reach before the organization's days pass.
        $this->travelTo($this->meetings($class)[0]->ends_at->addMinutes(5));
        $this->setLinks($class, self::TWO, $this->signedIn(person: $teacher)[1])->assertStatus(200);
        [, $admin] = $this->signedIn([Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventMarkPosted, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit, Permission::EventsEventView, Permission::EventsEventPublisherView, Permission::EventsEventRosterView, Permission::EventsEventSubmitAttendance, Permission::EventsEventAttendanceEdit, Permission::EventsEventCheckInDelete, Permission::EventsEventCheckInEdit]);
        $this->callOperationFromRead('POST', '/api/v1/events/'.$class->public_id.'/submitAttendance', headers: $admin)->assertStatus(200);
        // Signed in again, so the second factor is live after the days travelled.
        $this->assertNotFound($class, $this->signedIn(person: $teacher)[1], 'after attendance is submitted', 2);
        $this->setLinks($class, [self::TWO[0]], $admin)->assertStatus(200)->assertJsonPath('links', [self::TWO[0]]);
    }

    public function test_a_canceled_class_s_links_are_set_by_nobody(): void
    {
        [$class, $teacher] = $this->taughtClass();
        [, $as] = $this->signedIn(person: $teacher);
        $this->setLinks($class, self::TWO, $as)->assertStatus(200);
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(EventBook::class)->cancel($class, 'The room flooded.'));

        $this->assertNotFound($class, $as, 'the instructor of a canceled class', 2);
        [, $admin] = $this->signedIn([Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventMarkPosted, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit, Permission::EventsEventView, Permission::EventsEventPublisherView]);
        $this->setLinks($class, [], $admin)->assertStatus(409)->assertJsonPath('error.code', 'eventCanceled');
        $this->assertSame(['Slides', 'Safety video'], $this->titles($class), 'They are kept.');
    }

    public function test_the_events_role_a_personal_token_of_the_instructor_and_a_key_each_set_them_and_a_lapsed_second_factor_is_asked_again(): void
    {
        [$event, $teacher] = $this->taughtEvent();
        [, $admin] = $this->signedIn([Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventMarkPosted, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit, Permission::EventsEventView, Permission::EventsEventPublisherView]);
        $this->setLinks($event, [self::TWO[0]], $admin)->assertStatus(200)->assertJsonPath('links', [self::TWO[0]]);

        $lapsed = $this->callers->signedIn($teacher, secondFactor: false)['headers'];
        $this->setLinks($event, self::TWO, $lapsed)->assertStatus(403)->assertJsonPath('error.code', 'secondFactorNeeded');
        $this->signedIn(person: $teacher);
        $token = $this->callers->withPersonalToken($teacher)['headers'];
        $this->setLinks($event, self::TWO, $token)->assertStatus(200)->assertJsonPath('links', self::TWO);
        $key = KeysAlone::make($this->app, $this->people, [Permission::EventsEventTextEdit]);
        $this->setLinks($event, [self::TWO[1]], KeysAlone::headers($key))->assertStatus(200);

        $this->assertSame(['Safety video'], $this->titles($event));
        $entry = DB::table('audit_entries')->where('record_table', 'event_links')->orderByDesc('sequence')->first();
        $this->assertNotNull($entry);
        $this->assertSame($key->key->public_id, $entry->actor_integration_key_id, 'The trail names the key.');
    }

    public function test_a_range_is_set_only_where_the_instructor_teaches_every_event_of_it_and_one_refusal_sets_none(): void
    {
        [$event, $teacher] = $this->taughtEvent();
        [, $admin] = $this->signedIn([Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventMarkPosted, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit, Permission::EventsEventView, Permission::EventsEventPublisherView]);
        $made = (array) $this->callOperationFromRead('POST', '/api/v1/events/'.$event->public_id.'/repeat', ['recurrence' => ['frequency' => 'weekly', 'count' => 3]], [...$admin, 'Idempotency-Key' => 'repeat-'.$this->unknownId()->value])->assertStatus(201)->json('items');
        $run = [$event, ...array_map(fn (array $one): Event => $this->stored(Event::class)->where('public_id', $one['id'])->sole(), $made)];
        $this->assertCount(3, $run);
        $this->assertTrue($this->app->make(EventInstructors::class)->set($run[2], [$this->people->withSignIn()]));
        [, $as] = $this->signedIn(person: $teacher);

        $this->setLinks($event, self::TWO, $as, 'allEvents')->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')
            ->assertJsonPath('error.message', 'You don\'t teach every class of this run. Choose This event.');
        foreach ($run as $one) {
            $this->assertSame([], $this->titles($one), 'Nothing of the run changed.');
        }
        $this->setLinks($event, self::TWO, $as, 'thisEvent')->assertStatus(200);
        $this->assertSame([['Slides', 'Safety video'], [], []], array_map($this->titles(...), $run));

        $this->assertTrue($this->app->make(EventInstructors::class)->set($run[2], [$teacher]));
        $this->setLinks($run[1], [self::TWO[1]], $as, 'thisAndFollowing')->assertStatus(200);
        $this->assertSame([['Slides', 'Safety video'], ['Safety video'], ['Safety video']], array_map($this->titles(...), $run));
    }

    public function test_a_repeat_takes_the_links_of_the_event_it_copies_within_its_run_and_an_event_started_from_another_takes_none(): void
    {
        [$event, $teacher] = $this->taughtEvent();
        [$other] = $this->taughtEvent(12);
        [, $admin] = $this->signedIn([Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventMarkPosted, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit, Permission::EventsEventView, Permission::EventsEventPublisherView]);
        $this->setLinks($event, self::TWO, $admin)->assertStatus(200);
        $this->setLinks($other, [self::TWO[1]], $admin)->assertStatus(200);

        $made = (array) $this->callOperationFromRead('POST', '/api/v1/events/'.$event->public_id.'/repeat', ['recurrence' => ['frequency' => 'weekly', 'count' => 3]], [...$admin, 'Idempotency-Key' => 'repeat-'.$this->unknownId()->value])->assertStatus(201)->json('items');
        $this->assertSame([self::TWO, self::TWO], array_map(static fn (array $one): mixed => $one['links'], $made), 'Each repeat lists the links of the event it copies.');
        $this->assertSame(['Safety video'], $this->titles($other), 'Another event is left as it is.');

        // The links are the class's: they stay when its instructors change, and the new instructor sets them.
        $successor = $this->people->withSignIn();
        $this->assertTrue($this->app->make(EventInstructors::class)->set($event, [$successor]));
        $this->assertSame(['Slides', 'Safety video'], $this->titles($event));
        $this->setLinks($event, [self::TWO[0]], $this->signedIn(person: $successor)[1])->assertStatus(200);
        $this->assertNotFound($event, $this->signedIn(person: $teacher)[1], 'the instructor taken off', 1);

        $started = $this->callOperationFromRead('POST', '/api/v1/events', ['fromEventId' => $event->public_id, 'meetings' => [['startsAt' => self::iso($this->at(40)), 'endsAt' => self::iso($this->at(40, 20))]]], [...$admin, 'Idempotency-Key' => 'event-'.$this->unknownId()->value])->assertStatus(201);
        $started->assertJsonPath('links', []);
        $this->assertSame([], $this->titles($this->stored(Event::class)->where('public_id', $started->json('id'))->sole()));
    }

    /**
     * That setting an event's links is answered as for an event that does not exist, and changes none of them.
     *
     * @param  Event  $event  The event.
     * @param  array<string, string>  $as  The caller's headers.
     * @param  string  $who  Who calls, for a failure's words.
     * @param  ?int  $count  How many links the event lists, which stay; null to read them before.
     */
    private function assertNotFound(Event $event, array $as, string $who, ?int $count = null): void
    {
        $before = $this->titles($event);
        if ($count !== null) {
            $this->assertCount($count, $before, $who);
        }
        $missing = $this->callOperationFromRead('PUT', '/api/v1/events/'.$this->unknownId()->value.'/links', ['links' => []], $as);
        $refused = $this->answered($this->setLinks($event, [['title' => 'Elsewhere', 'address' => 'https://elsewhere.example.com/']], $as), 404, $who)->assertJsonPath('error.code', 'notFound');
        $this->assertSame($missing->json('error.message'), $refused->json('error.message'), $who.': the same words as an event that does not exist.');
        $this->assertSame($before, $this->titles($event), $who.': nothing changed.');
    }

    /**
     * The titles of an event's links as stored, in order.
     *
     * @param  Event  $event  The event.
     * @return list<string>
     */
    private function titles(Event $event): array
    {
        return array_values(array_map(strval(...), $this->stored(EventLink::class)->where('event_id', $event->id)->orderBy('position')->pluck('title')->all()));
    }

    /**
     * A moment as the API writes it.
     *
     * @param  \DateTimeImmutable  $at  The moment.
     */
    private static function iso(\DateTimeImmutable $at): string
    {
        return $at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }
}
