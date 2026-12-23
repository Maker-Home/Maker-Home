<?php

declare(strict_types=1);

namespace Tests\Feature\Sessions;

use App\Enums\Catalogue\Permission;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\Group;

/**
 * The writes of a session take its tag (API-26, EVT-1, EVT-8, EVT-11, EVT-38), the clock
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
    /** What the admin who makes each write holds. */
    private const array ADMIN = [
        Permission::EventsSessionCancel, Permission::EventsSessionCreate, Permission::EventsSessionEdit, Permission::EventsSessionPublish, Permission::EventsSessionRepeat, Permission::EventsSessionAreaView, Permission::EventsSessionChangeRequestListView, Permission::EventsSessionPublisherEdit, Permission::EventsSessionView, Permission::EventsSessionPublisherView, Permission::EventsSessionLinkEdit, Permission::EventsSessionSubmitAttendance, Permission::EventsAttendanceEdit, Permission::EventsCheckInDelete, Permission::EventsCheckInEdit,
        Permission::EventsRosterView, Permission::EventsSessionPurchaseView, Permission::EventsRegistrationView, Permission::EventsSessionWaitlistEntryView, Permission::MembersPersonView,
    ];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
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
}
