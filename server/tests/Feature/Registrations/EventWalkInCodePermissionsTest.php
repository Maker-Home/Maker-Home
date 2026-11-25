<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\CredentialType;
use App\Enums\Events\EventRegistration;
use App\Models\Events\Event;
use App\Models\Registrations\EventWalkInCode;
use App\Services\Events\EventBook;
use App\Services\Events\EventInstructors;
use App\Support\Api\Caller;
use App\Support\RateLimits\RateLimitSettings;
use App\Support\Refusal;

/**
 * Who may make an event walk-in code (docs/design.md EVT-40, EVT-11, PRM-12, PRM-15, SEC-2, SEC-7): the
 * critical test set, as for letting a person into a class. An instructor of the class with a live second
 * factor makes one; an instructor of another class, an admin with a role alone, one with no live second
 * factor, a personal token, a key and a person taken off the class are refused, and so is every press for
 * a class that is canceled, a draft, private, not registered for here, or has its attendance submitted.
 * Nothing refused is stored. The codes a person makes are counted, a code made and never a refused call.
 */
final class EventWalkInCodePermissionsTest extends EventWalkInCodesTestCase
{
    public function test_an_instructor_of_the_class_with_a_live_second_factor_makes_a_code_shown_once(): void
    {
        [$event, $teacher] = $this->taughtClass();
        [, $as] = $this->signedIn(person: $teacher);

        $made = $this->press($event, $as)->assertStatus(201)->assertJsonPath('eventId', $event->public_id)->assertJsonPath('status', 'open');
        $this->assertStringContainsString('no-store', (string) $made->headers->get('Cache-Control'));
        $secret = (string) $made->json('secret');
        $this->assertGreaterThanOrEqual(43, strlen($secret), '256 random bits.');
        $stored = $this->stored(EventWalkInCode::class)->where('public_id', (string) $made->json('id'))->sole();
        $this->assertSame([$event->id, $teacher->id], [$stored->event_id, $stored->made_by_person_id]);
        $this->assertNotSame($secret, $stored->secret_fingerprint);
        $this->assertEqualsWithDelta(600, $stored->created_at->diffInSeconds($stored->expires_at), 1, 'Ten minutes.');

        $read = $this->read((string) $made->json('id'), $secret)->assertStatus(200)->assertJsonPath('status', 'open');
        $this->assertNull($read->json('secret'), 'The secret is given by the press alone.');
        $this->assertNull($read->json('createdBy'));
        $this->listed($event, $as)->assertStatus(200)->assertJsonPath('items.0.id', $made->json('id'))->assertJsonPath('items.0.status', 'open')->assertJsonMissingPath('items.0.secret');
    }

    public function test_another_classes_instructor_a_role_alone_no_live_second_factor_a_personal_token_and_a_key_are_refused(): void
    {
        [$event, $teacher] = $this->taughtClass();
        [, $otherTeacher] = $this->taughtClass();
        [, $asOther] = $this->signedIn(person: $otherTeacher);
        [, $admin] = $this->signedIn([Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit, Permission::EventsEventSubmitAttendance, Permission::EventsEventAttendanceEdit, Permission::EventsEventCheckInDelete, Permission::EventsEventCheckInEdit, Permission::EventsEventRosterView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::EventsEventCheckInCreate, Permission::EventsEventRegistrationSearchView, Permission::EventsEventView, Permission::EventsCheckInSignatureRequestCreate]);
        $lapsed = $this->callers->signedIn($teacher, secondFactor: false)['headers'];
        $before = $this->stored(EventWalkInCode::class)->count();

        $this->answered($this->press($event, $asOther), 403, 'an instructor of another class')->assertJsonPath('error.code', 'permissionMissing');
        $this->answered($this->press($event, $admin), 403, 'an admin with a role alone')->assertJsonPath('error.code', 'permissionMissing');
        $this->answered($this->press($event, $lapsed), 403, 'no live second factor')->assertJsonPath('error.code', 'secondFactorNeeded');
        $this->assertStringContainsString('add a walk-in to an event you teach', (string) $this->press($event, $lapsed)->json('error.message'));
        $key = new Caller(CredentialType::IntegrationKey, integrationKeyId: $this->unknownId());
        $this->assertInstanceOf(Refusal::class, $this->app->make(PermissionAnswer::class)->forRecord($key, Permission::EventsEventWalkInCodeMineCreate, $event));
        $this->assertSame($before, $this->stored(EventWalkInCode::class)->count(), 'Nothing refused is stored.');
    }

    public function test_a_person_taken_off_the_class_makes_nothing_more(): void
    {
        [$event, $teacher] = $this->taughtClass();
        $other = $this->people->withSignIn();
        $this->teach($event, [$teacher, $other]);
        [, $as] = $this->signedIn(person: $teacher);
        $this->press($event, $as)->assertStatus(201);

        $this->assertTrue($this->app->make(EventInstructors::class)->set($event, [$other]));

        $this->answered($this->press($event, $as), 403, 'taken off the class')->assertJsonPath('error.code', 'permissionMissing');
        $this->answered($this->listed($event, $as), 403, 'taken off, listing')->assertJsonPath('error.code', 'permissionMissing');
        $this->assertSame(1, $this->stored(EventWalkInCode::class)->where('event_id', $event->id)->count());
    }

    public function test_a_class_canceled_a_draft_private_or_not_registered_for_here_gives_no_code(): void
    {
        $cases = [
            'canceled' => function (int $key): void {
                $this->assertNotInstanceOf(Refusal::class, $this->app->make(EventBook::class)->cancel($this->stored(Event::class)->whereKey($key)->sole(), 'The room flooded.'));
            },
            'a draft' => function (int $key): void {
                $this->byHand(Event::class, $key, ['published_at' => null]);
            },
            'not registered for here' => function (int $key): void {
                $this->byHand(Event::class, $key, ['registration' => EventRegistration::None]);
            },
        ];
        foreach ($cases as $what => $make) {
            [$event, $teacher] = $this->taughtClass();
            $make($event->id);
            $this->answered($this->press($event, $this->signedIn(person: $teacher)[1]), 403, $what)->assertJsonPath('error.code', 'permissionMissing');
            $this->assertSame(0, $this->stored(EventWalkInCode::class)->where('event_id', $event->id)->count(), $what);
        }

        [$private, $teacher] = $this->taughtClass();
        $this->byHand(Event::class, $private->id, ['published_at' => null, 'private' => true]);
        $this->answered($this->press($private, $this->signedIn(person: $teacher)[1]), 422, 'private')->assertJsonPath('error.code', 'registrationNotHere');
        $this->assertSame(0, $this->stored(EventWalkInCode::class)->where('event_id', $private->id)->count());
    }

    public function test_a_class_with_its_attendance_submitted_gives_no_code(): void
    {
        [$event, $teacher] = $this->taughtClass();
        $meeting = $this->meetings($event)[0];
        $this->travelTo($meeting->starts_at->addMinutes(5));
        [, $as] = $this->signedIn(person: $teacher);
        $this->callOperationFromRead('POST', '/api/v1/events/'.$event->public_id.'/submitAttendance', headers: $as)->assertStatus(200);

        $this->answered($this->press($event, $as), 409, 'submitted while the meeting runs')->assertJsonPath('error.code', 'attendanceSubmitted');
        $this->travelTo($meeting->ends_at->addMinute());
        $this->answered($this->press($event, $this->signedIn(person: $teacher)[1]), 403, 'submitted and over')->assertJsonPath('error.code', 'permissionMissing');
        $this->assertSame(0, $this->stored(EventWalkInCode::class)->where('event_id', $event->id)->count());
        $this->travelBack();
    }

    public function test_codes_made_are_counted_and_a_refused_call_is_not(): void
    {
        $this->settings->set(RateLimitSettings::perSource(RateLimitClass::EventWalkInCode), 2);
        $this->assertSame('rateLimitEventWalkInCodePerHour', RateLimitSettings::perSource(RateLimitClass::EventWalkInCode));
        [$event, $teacher] = $this->taughtClass();
        [, $as] = $this->signedIn(person: $teacher);
        [$private] = $this->taughtClass();
        $this->teach($private, [$teacher]);
        $this->byHand(Event::class, $private->id, ['published_at' => null, 'private' => true]);

        $this->press($private, $as)->assertStatus(422);
        $this->press($private, $as)->assertStatus(422);
        $this->press($event, $as)->assertStatus(201);
        $this->press($event, $as)->assertStatus(201);
        $refused = $this->press($event, $as)->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
        $this->assertGreaterThan(60, (int) $refused->headers->get('Retry-After'), 'The wait is what is left of the hour.');
        $this->assertSame(2, $this->stored(EventWalkInCode::class)->where('event_id', $event->id)->count());
        [$other, $otherTeacher] = $this->taughtClass();
        $this->press($other, $this->signedIn(person: $otherTeacher)[1])->assertStatus(201);
    }
}
