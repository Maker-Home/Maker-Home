<?php

declare(strict_types=1);

namespace Tests\Feature\Events;

use App\Enums\Catalogue\Permission;
use App\Enums\Events\EventAudience;
use App\Models\Events\Event;
use App\Services\Events\EventBook;
use App\Support\Events\EventInput;
use App\Support\Events\MeetingInput;
use Carbon\CarbonImmutable;
use Database\Fixtures\EventFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Api\GuardedWrites;

/**
 * The writes of an event take its tag (docs/design.md API-26, EVT-1, EVT-8, EVT-11, EVT-38), the clock
 * stopped: each is refused from a tag another admin's change moved past, with nothing written and no audit
 * entry, and taken from the current one, answering the event with its new tag. Its seats, its counts and
 * its registrations, worked out from its registrations and its check-ins, leave the tag.
 *
 * Its tests take seconds, so they are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
#[Group('slow')]
final class EventTagsTest extends InstructorClassActsTestCase
{
    use GuardedWrites;

    /** What the admin who makes each write holds. */
    private const array ADMIN = [
        Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventMarkPosted, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit, Permission::EventsEventView, Permission::EventsEventPublisherView, Permission::EventsEventTextEdit, Permission::EventsEventSubmitAttendance, Permission::EventsEventAttendanceEdit, Permission::EventsEventCheckInDelete, Permission::EventsEventCheckInEdit,
        Permission::EventsEventRosterView, Permission::EventsEventPurchaseView, Permission::EventsEventRegistrationView, Permission::EventsEventWaitlistEntryView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView,
    ];

    /** What a class's registrations open: no door and no tool, a quarter of an hour either side. */
    private const array ACCESS = ['areaIds' => [], 'tools' => [], 'startsBeforeSeconds' => 900, 'endsAfterSeconds' => 900, 'instructorFirstAtOutsideDoors' => true];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
    }

    public function test_each_write_of_an_event_is_refused_from_a_stale_tag_and_taken_from_the_current_one(): void
    {
        [, $as] = $this->signedIn(self::ADMIN);

        $this->assertStaleRefusedAndCurrentTakenAsSent($this->writes($as), $as);
    }

    public function test_its_seats_counts_and_registrations_are_worked_out_at_each_read_and_leave_the_tag(): void
    {
        [$class, $teacher] = $this->taughtClass(2);
        [, $as] = $this->signedIn(self::ADMIN);
        $read = '/api/v1/events/'.$class->public_id;
        $before = $this->callOperation('GET', $read, headers: $as)->assertStatus(200);

        $registration = $this->registered($class);
        $this->travelTo(CarbonImmutable::instance($this->meetings($class)[0]->starts_at)->addMinutes(10));
        [, $asTeacher] = $this->signedIn(person: $teacher);
        $this->checkIn($class, $registration, $this->meetings($class)[0], $asTeacher)->assertStatus(201);
        // An admin of the same roles reads it now, whose powers are live after the clock moved on.
        [, $as] = $this->signedIn(self::ADMIN);

        $after = $this->callOperation('GET', $read, headers: $as)->assertStatus(200);
        $this->assertNotSame($before->json('seats.left'), $after->json('seats.left'), 'A registration took a seat.');
        $this->assertNotSame($before->json('registeredCount'), $after->json('registeredCount'));
        $this->assertNotSame($before->json('meetings.0.checkedInCount'), $after->json('meetings.0.checkedInCount'));
        $moved = array_keys(array_filter((array) $after->json(), static fn (mixed $value, string $field): bool => $field !== 'etag' && $value !== ($before->json()[$field] ?? null), ARRAY_FILTER_USE_BOTH));
        $this->assertSame($before->json('etag'), $after->json('etag'), 'Moved: '.implode(', ', $moved));
    }

    /**
     * Each guarded write of an event, on an event of its own.
     *
     * @param  array<string, string>  $as  The admin who makes them.
     * @return array<string, \Closure(): array{method: string, uri: string, body: ?array<string, mixed>, meanwhile: \Closure(): void, stored: \Closure(): mixed, send?: \Closure(array<string, string>): TestResponse<Response>}>
     */
    private function writes(array $as): array
    {
        $on = fn (string $method, string $suffix, ?array $body, ?Event $event = null, ?array $by = null): \Closure => function () use ($method, $suffix, $body, $event, $by, $as): array {
            $event ??= $this->taughtEvent()[0];
            $as = $by ?? $as;
            $read = '/api/v1/events/'.$event->public_id;

            return [
                'method' => $method,
                'uri' => $read.$suffix,
                'body' => $body,
                'meanwhile' => function () use ($read, $as): void {
                    $this->callOperationFromRead('PATCH', $read, ['note' => 'Changed meanwhile '.bin2hex(random_bytes(3))], $as)->assertStatus(200);
                },
                'stored' => static fn (): array => [(array) DB::table('events')->where('public_id', basename($read))->first(), DB::table('event_meetings')->where('event_id', $event->id)->count()],
            ];
        };
        $withPicture = function () use ($on, $as): array {
            [$event] = $this->taughtEvent();
            $this->setPicture($event, $as)->assertStatus(200);

            return $on('DELETE', '/picture', null, $event)();
        };

        return [
            'changeEvent' => $on('PATCH', '', ['note' => 'Bring water.']),
            'changeEventText' => $on('PATCH', '/text', ['description' => 'Bring a headset.']),
            'changeEvent, its access alone' => $on('PATCH', '', ['access' => [...self::ACCESS, 'startsBeforeSeconds' => 600]]),
            'setEventInstructors' => $on('PUT', '/instructors', ['personIds' => []]),
            'setEventMeetings' => $on('PUT', '/meetings', ['meetings' => [['startsAt' => $this->at(12)->format('Y-m-d\TH:i:s\Z'), 'endsAt' => $this->at(12)->modify('+2 hours')->format('Y-m-d\TH:i:s\Z')]], 'place' => ['type' => 'online', 'onlineLink' => 'https://meet.example.org/night'], 'reason' => 'It moves online.']),
            'cancelEvent' => $on('POST', '/cancellation', ['reason' => 'Not enough people.']),
            'publishEvent' => fn (): array => $on('POST', '/publish', null, $this->draft())(),
            'setEventPicture' => function () use ($on): array {
                $write = $on('PUT', '/picture', null)();

                return [...$write, 'send' => fn (array $headers): TestResponse => $this->callOperationWithBody('PUT', $write['uri'], self::png(), 'image/png', $headers)];
            },
            'removeEventPicture' => $withPicture,
            'submitEventAttendance' => function () use ($on): array {
                [$class] = $this->taughtClass(1);
                $this->travelTo(CarbonImmutable::instance($this->meetings($class)[0]->starts_at)->addMinutes(30));
                // An admin signed in now, whose powers are live after the clock moved on.
                [, $as] = $this->signedIn(self::ADMIN);

                return [...$on('POST', '/submitAttendance', null, $class, $as)(), 'as' => $as];
            },
        ];
    }

    /**
     * A general event whole but not published.
     */
    private function draft(): Event
    {
        $input = new EventInput(
            sent: ['title', 'categoryIds', 'whoCanCome', 'seats', 'prices.member', 'prices.nonmember'],
            title: 'A draft night',
            categoryIds: [$this->category->id],
            audience: EventAudience::Everyone,
            seats: 10,
            memberPrice: $this->money(0),
            nonmemberPrice: $this->money(0),
        );
        $start = $this->at(9);
        $event = $this->app->make(EventBook::class)->create($input, null, EventFixture::area($this->ground->area()), [new MeetingInput(null, $start, $start->modify('+2 hours'))]);
        $this->assertInstanceOf(Event::class, $event);

        return $event;
    }
}
