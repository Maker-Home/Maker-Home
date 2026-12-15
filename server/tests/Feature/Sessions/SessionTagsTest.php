<?php

declare(strict_types=1);

namespace Tests\Feature\Sessions;

use App\Enums\Catalogue\Permission;
use App\Models\Sessions\Session;
use Carbon\CarbonImmutable;
use Database\Fixtures\SessionFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Api\GuardedWrites;

/**
 * The writes of a session take its tag (docs/design.md API-26, EVT-1, EVT-8, EVT-11, EVT-38), the clock
 * stopped: each is refused from a tag another admin's change moved past, with nothing written and no audit
 * entry, and taken from the current one, answering the session with its new tag. Its seats, its counts and
 * its registrations, worked out from its registrations and its check-ins, leave the tag.
 *
 * Its tests take seconds, so they are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
#[Group('slow')]
final class SessionTagsTest extends InstructorSessionActsTestCase
{
    use GuardedWrites;

    /** What the admin who makes each write holds. */
    private const array ADMIN = [
        Permission::EventsSessionCancel, Permission::EventsSessionCreate, Permission::EventsSessionEdit, Permission::EventsSessionPublish, Permission::EventsSessionRepeat, Permission::EventsSessionAreaView, Permission::EventsSessionChangeRequestListView, Permission::EventsSessionPublisherEdit, Permission::EventsSessionView, Permission::EventsSessionPublisherView, Permission::EventsSessionLinkEdit, Permission::EventsSessionSubmitAttendance, Permission::EventsAttendanceEdit, Permission::EventsCheckInDelete, Permission::EventsCheckInEdit,
        Permission::EventsRosterView, Permission::EventsSessionPurchaseView, Permission::EventsRegistrationView, Permission::EventsSessionWaitlistEntryView, Permission::MembersPersonView,
    ];

    /** What a session's registrations open: no door and no tool, a quarter of an hour either side. */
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
        [$session, $teacher] = $this->taughtClass(2);
        [, $as] = $this->signedIn(self::ADMIN);
        $read = '/api/v1/sessions/'.$session->public_id;
        $before = $this->callOperation('GET', $read, headers: $as)->assertStatus(200);

        $registration = $this->registered($session);
        $this->travelTo(CarbonImmutable::instance($session->starts_at)->addMinutes(10));
        [, $asTeacher] = $this->signedIn(person: $teacher);
        $this->checkIn($session, $registration, $asTeacher)->assertStatus(201);
        // An admin of the same roles reads it now, whose powers are live after the clock moved on.
        [, $as] = $this->signedIn(self::ADMIN);

        $after = $this->callOperation('GET', $read, headers: $as)->assertStatus(200);
        $this->assertNotSame($before->json('seats.left'), $after->json('seats.left'), 'A registration took a seat.');
        $this->assertNotSame($before->json('registeredCount'), $after->json('registeredCount'));
        $this->assertNotSame($before->json('checkedInCount'), $after->json('checkedInCount'));
        $moved = array_keys(array_filter((array) $after->json(), static fn (mixed $value, string $field): bool => $field !== 'etag' && $value !== ($before->json()[$field] ?? null), ARRAY_FILTER_USE_BOTH));
        $this->assertSame($before->json('etag'), $after->json('etag'), 'Moved: '.implode(', ', $moved));
    }

    /**
     * Each guarded write of a session, on a session of its own.
     *
     * @param  array<string, string>  $as  The admin who makes them.
     * @return array<string, \Closure(): array{method: string, uri: string, body: ?array<string, mixed>, meanwhile: \Closure(): void, stored: \Closure(): mixed, send?: \Closure(array<string, string>): TestResponse<Response>}>
     */
    private function writes(array $as): array
    {
        $on = fn (string $method, string $suffix, ?array $body, ?Session $session = null, ?array $by = null): \Closure => function () use ($method, $suffix, $body, $session, $by, $as): array {
            $session ??= $this->taughtSession()[0];
            $as = $by ?? $as;
            $read = '/api/v1/sessions/'.$session->public_id;

            return [
                'method' => $method,
                'uri' => $read.$suffix,
                'body' => $body,
                'meanwhile' => function () use ($read, $as): void {
                    $this->callOperationFromRead('PATCH', $read, ['note' => 'Changed meanwhile '.bin2hex(random_bytes(3))], $as)->assertStatus(200);
                },
                'stored' => static fn (): array => [(array) DB::table('sessions')->where('public_id', basename($read))->first(), DB::table('session_areas')->where('session_id', $session->id)->count()],
            ];
        };

        return [
            'changeSession' => $on('PATCH', '', ['note' => 'Bring water.']),
            'changeSession, its access alone' => $on('PATCH', '', ['access' => [...self::ACCESS, 'startsBeforeSeconds' => 600]]),
            'setSessionInstructors' => $on('PUT', '/instructors', ['personIds' => []]),
            'changeSession, its times' => $on('PATCH', '', ['startsAt' => $this->at(12)->format('Y-m-d\TH:i:s\Z'), 'endsAt' => $this->at(12)->modify('+2 hours')->format('Y-m-d\TH:i:s\Z'), 'place' => ['type' => 'online', 'onlineLink' => 'https://meet.example.org/night'], 'reason' => 'It moves online.']),
            'cancelSession' => $on('POST', '/cancel', ['reason' => 'Not enough people.']),
            'publishSession' => fn (): array => $on('POST', '/publish', null, $this->draft())(),
            'submitSessionAttendance' => function () use ($on): array {
                [$class] = $this->taughtClass(1);
                $this->travelTo(CarbonImmutable::instance($class->starts_at)->addMinutes(30));
                // An admin signed in now, whose powers are live after the clock moved on.
                [, $as] = $this->signedIn(self::ADMIN);

                return [...$on('POST', '/submitAttendance', null, $class, $as)(), 'as' => $as];
            },
        ];
    }

    /**
     * A session of an event whole but not published.
     */
    private function draft(): Session
    {
        $start = $this->at(9);
        $session = $this->sessions->event('A draft night', [$this->category], SessionFixture::area($this->ground->area()), $start, ['seats' => 10, 'prices.member' => $this->money(0), 'prices.nonmember' => $this->money(0)], publish: false);
        $this->assertInstanceOf(Session::class, $session);

        return $session;
    }
}
