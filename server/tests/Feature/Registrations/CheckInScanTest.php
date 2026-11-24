<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\People\PersonMerger;
use App\Enums\Access\AccessNotice;
use App\Enums\Access\AccessReason;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\WorkingTable;
use App\Models\Badges\BadgeEnrollment;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Models\Permissions\RoleGrant;
use App\Models\Registrations\EventCheckIn;
use App\Models\Registrations\Registration;
use App\Services\Access\CredentialScan;
use App\Services\Audit\WorkingStore;
use App\Services\Badges\BadgeEnrollments;
use App\Services\Events\EventDays;
use App\Services\Permissions\RoleGrantService;
use App\Services\Registrations\ClassPasses;
use App\Support\Access\ScannedCredential;
use App\Support\ActedBy;
use App\Support\Events\EventsSettings;
use App\Support\RateLimits\RateLimitSettings;
use Carbon\CarbonImmutable;
use Database\Fixtures\AccessCardFixture;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;
use Tests\Support\Badges\PhoneKey;
use Tests\Support\MemoryLogger;
use Tests\Support\RateLimits\LimiterStore;
use Tests\Support\TableText;

/**
 * Checking a person in by the code they show (docs/design.md EVT-9, POR-12, EVT-33, ACC-5, ACC-26,
 * SEC-7, SEC-10), each answer of the teacher card's table with a real badge code, signed as a
 * phone signs one, and a real class pass: a person registered is checked in and the check-in keeps the
 * type scanned; a second code of the same person answers that they are checked in; a canceled
 * registration and a pass of another class are not valid and say which; a person not registered and a
 * code not taken name nobody, and a seat is said to be free only while they could register; a class the
 * caller does not teach is refused before the code is used; a caller not shown the person is answered as
 * for nobody, and a kept answer is served again only while its person is shown, its registration still
 * names that person and its people can be read; a pass of a class the caller may not read names no class; a scan takes a badge and
 * a pass alone, and a text of the shape a printed code had is a code not known; past the check-in class's failure number every scan and every tap of that person is
 * refused to the minute's end, before the code is looked at, while another person goes on, and the count
 * is kept through a rollback; a revoked phone and a person waiting are said to be so; the notice of a new phone is left for
 * a reader, where the code that checked them in, and an older one, are used already; a personal token is counted apart; a refused scan is logged; and nothing of what was scanned
 * is in any table, log line or answer. A scan too early is warned of as a tap is, the code left as it
 * was, and taken once confirmed.
 */
final class CheckInScanTest extends AttendanceTestCase
{
    private MemoryLogger $log;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $this->log);
    }

    public function test_a_badge_of_a_person_registered_checks_them_in_and_a_new_code_of_theirs_answers_that_they_are(): void
    {
        $event = $this->aClass();
        $teacher = $this->teacherOf($event);
        $person = $this->member(null);
        $registration = $this->registered($event, $person);
        $tapped = $this->registered($event);
        [$meeting] = $this->meetings($event);
        $this->travelTo($meeting->starts_at);
        [, $as] = $this->signedIn(person: $teacher);
        $phone = $this->phoneOf($person);
        $code = $this->codeOf($phone, $person, 2);

        $made = $this->scan($event, $code, $meeting->public_id, $as)->assertStatus(201);

        $made->assertJsonPath('eventRegistrationId', $registration->public_id)->assertJsonPath('credentialType', 'badge')
            ->assertJsonPath('person.name', $person->display_name)->assertJsonPath('late', false);
        $this->assertNotNull($made->json('checkedInAt'));
        $this->assertSame(1, $this->hooksOf('registration.checkedIn', $registration->public_id));
        $again = $this->scan($event, $this->codeOf($phone, $person, 1), $meeting->public_id, $as)->assertStatus(409);
        $again->assertJsonPath('error.code', 'alreadyCheckedIn')->assertJsonPath('error.checkIn.id', $made->json('id'))->assertJsonPath('error.checkIn.person.name', $person->display_name);
        $this->assertNotNull($again->json('error.checkIn.checkedInAt'), 'The time they were checked in shows.');
        $this->scan($event, $code, $meeting->public_id, $as)->assertStatus(422)->assertJsonPath('error.code', 'credentialNotAccepted')->assertJsonPath('error.reason', 'badgeReplayed');
        $this->assertSame(1, $this->stored(EventCheckIn::class)->where('event_registration_id', $registration->id)->count());
        $this->checkIn($event, $tapped, $meeting, $as)->assertStatus(201)->assertJsonPath('credentialType', null);
    }

    public function test_a_scan_too_early_is_warned_of_leaves_the_code_unused_and_is_taken_with_allow_early(): void
    {
        $event = $this->aClass();
        $teacher = $this->teacherOf($event);
        $person = $this->member(null);
        $registration = $this->registered($event, $person);
        [$meeting] = $this->meetings($event);
        $this->travelTo($meeting->starts_at->subMinutes(EventsSettings::DEFAULT_EARLY_CHECK_IN_MINUTES)->subSecond());
        [, $as] = $this->signedIn(person: $teacher);
        $code = $this->codeOf($this->phoneOf($person), $person, 2);

        $this->scan($event, $code, $meeting->public_id, $as)->assertStatus(409)->assertJsonPath('error.code', 'tooEarly');
        $this->assertSame(0, $this->stored(EventCheckIn::class)->where('event_registration_id', $registration->id)->count());
        $this->scan($event, $code, $meeting->public_id, $as, ['allowEarly' => true])->assertStatus(201)->assertJsonPath('eventRegistrationId', $registration->public_id)->assertJsonPath('credentialType', 'badge');
    }

    public function test_a_pass_checks_in_its_nonmember_and_a_pass_of_another_class_or_a_canceled_registration_says_which(): void
    {
        $event = $this->eventWithAgeLines([], $this->at(3));
        $other = $this->eventWithAgeLines([], $this->at(5));
        $teacher = $this->teacherOf($event);
        $guest = $this->registrations->registered($event, $this->people->person(name: 'Sample Guest One'))->registrations[0];
        $elsewhere = $this->registrations->registered($other, $this->people->person(name: 'Sample Guest Two'))->registrations[0];
        $member = $this->member(null);
        $canceled = $this->registered($event, $member);
        $this->registrations->canceled($canceled, $this->people->person());
        [$meeting] = $this->meetings($event);
        $this->travelTo($meeting->starts_at);
        [, $as] = $this->signedIn(person: $teacher);

        $this->scan($event, $this->passOf($guest), $meeting->public_id, $as)->assertStatus(201)
            ->assertJsonPath('eventRegistrationId', $guest->public_id)->assertJsonPath('credentialType', 'classPass')->assertJsonPath('person.name', 'Sample Guest One');
        $this->scan($event, $this->passOf($elsewhere), $meeting->public_id, $as)->assertStatus(422)->assertJsonPath('error.code', 'registrationNotValid')
            ->assertJsonPath('error.message', 'This pass is for another class, Sample class for ages, on '.$this->app->make(EventDays::class)->local($this->meetings($other)[0]->starts_at)->format('l, F j').'.');
        $this->scan($event, $this->codeOf($this->phoneOf($member), $member), $meeting->public_id, $as)->assertStatus(422)
            ->assertJsonPath('error.code', 'registrationNotValid')->assertJsonPath('error.message', 'That registration was canceled.');
        $this->assertSame(0, $this->stored(EventCheckIn::class)->whereIn('event_registration_id', [$elsewhere->id, $canceled->id])->count(), 'Nobody else is checked in.');
    }

    public function test_a_person_not_registered_and_a_code_not_taken_name_nobody(): void
    {
        $event = $this->aClass();
        $teacher = $this->teacherOf($event);
        $stranger = $this->member(null);
        [$meeting] = $this->meetings($event);
        $this->travelTo($meeting->starts_at->subHour());
        [, $as] = $this->signedIn(person: $teacher);
        $phone = $this->phoneOf($stranger);
        $before = $this->scan($event, $this->codeOf($phone, $stranger, 3), $meeting->public_id, $as)->assertStatus(422)->assertJsonPath('error.code', 'notRegistered')
            ->assertJsonPath('error.seatFree', true)->assertJsonPath('error.message', 'This person is not registered for this class. A seat is free: they can register on their own phone.');
        $this->travelTo($meeting->starts_at);

        $answers = [
            $before,
            $this->scan($event, $this->codeOf($phone, $stranger), $meeting->public_id, $as)->assertStatus(422)->assertJsonPath('error.code', 'notRegistered')
                ->assertJsonPath('error.seatFree', false)->assertJsonPath('error.message', 'This person is not registered for this class.'),
            $this->scan($event, 'not a code at all', $meeting->public_id, $as)->assertStatus(422)->assertJsonPath('error.code', 'credentialNotAccepted')->assertJsonPath('error.reason', 'credentialUnknown'),
            $this->scan($event, $this->codeOf($phone, $stranger, 16), $meeting->public_id, $as)->assertStatus(422)->assertJsonPath('error.code', 'credentialNotAccepted')->assertJsonPath('error.reason', 'badgeExpired'),
        ];

        foreach ($answers as $answer) {
            $body = (string) $answer->getContent();
            $this->assertStringNotContainsString($stranger->display_name, $body, 'The answer names nobody.');
            $this->assertStringNotContainsString($stranger->public_id, $body, 'The answer gives no id.');
            $this->assertStringNotContainsString($phone['enrollment']->public_id, $body);
        }
    }

    public function test_a_code_scanned_for_a_class_the_caller_does_not_teach_is_refused_before_it_is_used(): void
    {
        $event = $this->aClass();
        $this->teacherOf($event);
        $outsider = $this->people->withSignIn();
        $this->teach($this->aClass(), [$outsider]);
        $person = $this->member(null);
        $this->registered($event, $person);
        [$meeting] = $this->meetings($event);
        $this->travelTo($meeting->starts_at);
        [, $theirs] = $this->signedIn(person: $outsider);
        [, $admin] = $this->signedIn([Permission::EventsEventSubmitAttendance, Permission::EventsEventAttendanceEdit, Permission::EventsEventCheckInDelete, Permission::EventsEventCheckInEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::EventsEventCheckInCreate, Permission::EventsEventRegistrationSearchView, Permission::EventsEventRosterView, Permission::EventsEventView, Permission::EventsCheckInSignatureRequestCreate]);
        $phone = $this->phoneOf($person);
        $code = $this->codeOf($phone, $person);

        $refused = $this->scan($event, $code, $meeting->public_id, $theirs);

        $this->assertContains($refused->getStatusCode(), [403, 404], (string) $refused->getContent());
        $this->assertSame(0, DB::table('badge_enrollment_uses')->where('badge_enrollment_id', $phone['enrollment']->id)->count(), 'The code was not used.');
        $this->scan($event, $code, $meeting->public_id, $admin)->assertStatus(201)->assertJsonPath('credentialType', 'badge');
    }

    public function test_past_the_failure_number_a_scan_and_a_tap_are_refused_to_the_minutes_end_while_another_person_goes_on(): void
    {
        $event = $this->aClass();
        $teacher = $this->teacherOf($event);
        $person = $this->member(null);
        $registration = $this->registered($event, $person);
        [$meeting] = $this->meetings($event);
        $this->travelTo($meeting->starts_at);
        [, $as] = $this->signedIn(person: $teacher);
        [, $another] = $this->signedIn([Permission::EventsEventSubmitAttendance, Permission::EventsEventAttendanceEdit, Permission::EventsEventCheckInDelete, Permission::EventsEventCheckInEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::EventsEventCheckInCreate, Permission::EventsEventRegistrationSearchView, Permission::EventsEventRosterView, Permission::EventsEventView, Permission::EventsCheckInSignatureRequestCreate]);
        $phone = $this->phoneOf($person);
        $number = $this->settings->integer(RateLimitSettings::failuresPerMinute(RateLimitClass::CheckIn));
        $checkedIn = fn (): int => $this->stored(EventCheckIn::class)->where('event_registration_id', $registration->id)->count();

        for ($guess = 1; $guess <= $number; $guess++) {
            $this->assertSame(422, $this->scan($event, 'guess '.$guess, $meeting->public_id, $as)->getStatusCode(), "Refused scan {$guess} is answered as itself.");
        }
        $held = $this->scan($event, $this->codeOf($phone, $person), $meeting->public_id, $as)->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
        $tapped = $this->checkIn($event, $registration, $meeting, $as)->assertStatus(429)->assertJsonPath('error.code', 'overLimit');

        $wait = (string) (60 - CarbonImmutable::now()->getTimestamp() % 60);
        $this->assertSame([$wait, $wait], [$held->headers->get('Retry-After'), $tapped->headers->get('Retry-After')], 'Each says the seconds to the end of the minute.');
        $this->assertSame(0, DB::table('badge_enrollment_uses')->where('badge_enrollment_id', $phone['enrollment']->id)->count(), 'The code was not looked at.');
        $this->assertSame(0, $checkedIn(), 'Nobody is checked in by a held call.');
        $this->scan($event, 'guess by another', $meeting->public_id, $another)->assertStatus(422)->assertJsonPath('error.code', 'credentialNotAccepted');

        $this->travelTo(CarbonImmutable::now()->addMinute()->startOfMinute());
        $this->checkIn($event, $registration, $meeting, $as)->assertStatus(201);
        $this->assertSame(1, $checkedIn());
        for ($guess = 1; $guess <= $number; $guess++) {
            $this->scan($event, 'again '.$guess, $meeting->public_id, $as);
        }
        $this->scan($event, 'one more', $meeting->public_id, $as)->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
    }

    public function test_a_scan_takes_a_badge_and_a_pass_and_nothing_else_a_card_and_a_text_that_was_a_printed_code_among_them(): void
    {
        $event = $this->aClass();
        $teacher = $this->teacherOf($event);
        $person = $this->member(null);
        $this->registered($event, $person);
        $cards = $this->app->make(AccessCardFixture::class);
        $number = $cards->newNumber();
        $cards->assign($person, $number);
        [$meeting] = $this->meetings($event);
        $this->travelTo($meeting->starts_at);
        [, $as] = $this->signedIn(person: $teacher);

        $this->scan($event, $number, $meeting->public_id, $as)->assertStatus(422)->assertJsonPath('error.code', 'credentialNotAccepted')->assertJsonPath('error.reason', 'credentialUnknown');
        $formerPrintedCode = 'mhc_'.substr($this->unknownId()->value.$this->unknownId()->value, 0, 43);
        $this->scan($event, $formerPrintedCode, $meeting->public_id, $as)->assertStatus(422)->assertJsonPath('error.code', 'credentialNotAccepted')->assertJsonPath('error.reason', 'credentialUnknown');

        $this->assertSame(0, $this->stored(EventCheckIn::class)->whereIn('event_registration_id', $this->stored(Registration::class)->where('event_id', $event->id)->select('id'))->count(), 'Nobody is checked in.');
    }

    public function test_a_caller_who_takes_attendance_and_is_not_shown_the_person_is_answered_as_for_nobody(): void
    {
        $event = $this->eventWithAgeLines([], $this->at(3));
        $teacher = $this->teacherOf($event);
        $guest = $this->registrations->registered($event, $this->people->person(name: 'Sample Guest One'))->registrations[0];
        $member = $this->member(null);
        $this->registered($event, $member);
        $arrived = $this->member(null);
        $tapped = $this->registered($event, $arrived);
        [$meeting] = $this->meetings($event);
        $this->travelTo($meeting->starts_at);
        [, $theirs] = $this->signedIn(person: $teacher);
        $this->checkIn($event, $tapped, $meeting, $theirs)->assertStatus(201);
        [, $blind] = $this->signedIn([Permission::EventsEventSubmitAttendance, Permission::EventsEventAttendanceEdit, Permission::EventsEventCheckInDelete, Permission::EventsEventCheckInEdit, Permission::EventsEventCheckInCreate, Permission::EventsEventRegistrationSearchView, Permission::EventsEventRosterView, Permission::EventsEventView, Permission::EventsCheckInSignatureRequestCreate]);

        $answers = [
            $this->scan($event, $this->codeOf($this->phoneOf($member), $member), $meeting->public_id, $blind),
            $this->scan($event, $this->passOf($guest), $meeting->public_id, $blind),
            $this->scan($event, $this->codeOf($this->phoneOf($arrived), $arrived), $meeting->public_id, $blind),
        ];

        foreach ($answers as $answer) {
            $answer->assertStatus(422)->assertJsonPath('error.code', 'notRegistered');
            foreach ([$member, $arrived] as $named) {
                $this->assertStringNotContainsString($named->display_name, (string) $answer->getContent());
            }
            $this->assertStringNotContainsString('Sample Guest One', (string) $answer->getContent());
        }
        $this->assertSame(1, $this->stored(EventCheckIn::class)->whereIn('event_registration_id', $this->stored(Registration::class)->where('event_id', $event->id)->select('id'))->count(), 'Only the tap checked anyone in.');
    }

    public function test_a_kept_answer_is_served_again_only_while_its_person_is_still_shown(): void
    {
        $event = $this->eventWithAgeLines([], $this->at(3));
        $this->teacherOf($event);
        $guest = $this->registrations->registered($event, $this->people->person(name: 'Sample Guest One'))->registrations[0];
        $tapped = $this->registered($event);
        [$meeting] = $this->meetings($event);
        $this->travelTo($meeting->starts_at);
        [$admin, $as] = $this->signedIn([Permission::EventsEventSubmitAttendance, Permission::EventsEventAttendanceEdit, Permission::EventsEventCheckInDelete, Permission::EventsEventCheckInEdit, Permission::EventsEventCheckInCreate, Permission::EventsEventRegistrationSearchView, Permission::EventsEventRosterView, Permission::EventsEventView, Permission::EventsCheckInSignatureRequestCreate]);
        $this->give($admin, [Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $pass = $this->passOf($guest);
        $path = '/api/v1/events/'.$event->public_id.'/checkIns';
        $scanBody = ['credential' => $pass, 'meetingId' => $meeting->public_id];
        $tapBody = ['eventRegistrationId' => $tapped->public_id, 'meetingId' => $meeting->public_id];
        $scanKey = ['Idempotency-Key' => 'scan-'.$this->unknownId()->value];
        $tapKey = ['Idempotency-Key' => 'tap-'.$this->unknownId()->value];

        $first = $this->callOperation('POST', $path, $scanBody, [...$as, ...$scanKey])->assertStatus(201)->assertJsonPath('person.name', 'Sample Guest One');
        $this->callOperation('POST', $path, $tapBody, [...$as, ...$tapKey])->assertStatus(201);
        $this->callOperation('POST', $path, $scanBody, [...$as, ...$scanKey])->assertStatus(201)->assertJsonPath('id', $first->json('id'));
        $view = $this->stored(RoleGrant::class)->where('person_id', $admin->id)->orderByDesc('id')->firstOrFail();
        $this->assertTrue($this->app->make(RoleGrantService::class)->end($view, ActedBy::system()));

        $this->callOperation('POST', $path, $scanBody, [...$as, ...$scanKey])->assertStatus(422)->assertJsonPath('error.code', 'notRegistered');
        $this->callOperation('POST', $path, $tapBody, [...$as, ...$tapKey])->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
    }

    public function test_a_pass_of_a_class_the_caller_may_not_read_names_no_class(): void
    {
        $event = $this->eventWithAgeLines([], $this->at(3));
        $teacher = $this->teacherOf($event);
        $other = $this->eventWithAgeLines([], $this->at(6));
        $elsewhere = $this->registrations->registered($other, $this->people->person(name: 'Sample Guest Two'))->registrations[0];
        // No operation takes a published class back to a draft; the row is written so to hold a class the caller may not read.
        $other->published_at = null;
        $this->assertTrue(DB::transaction(static fn (): bool => $other->save()));
        [$meeting] = $this->meetings($event);
        $this->travelTo($meeting->starts_at);
        [, $as] = $this->signedIn(person: $teacher);
        [, $readsAll] = $this->signedIn([Permission::EventsEventSubmitAttendance, Permission::EventsEventAttendanceEdit, Permission::EventsEventCheckInDelete, Permission::EventsEventCheckInEdit, Permission::EventsEventView, Permission::EventsEventPublisherView, Permission::EventsEventCheckInCreate, Permission::EventsEventRegistrationSearchView, Permission::EventsEventRosterView, Permission::EventsCheckInSignatureRequestCreate]);
        $pass = $this->passOf($elsewhere);

        $this->scan($event, $pass, $meeting->public_id, $as)->assertStatus(422)->assertJsonPath('error.code', 'registrationNotValid')
            ->assertJsonPath('error.message', 'This pass is for another class.');
        $this->assertStringStartsWith('This pass is for another class, Sample class for ages, on ', (string) $this->scan($event, $pass, $meeting->public_id, $readsAll)->assertStatus(422)->json('error.message'));
    }

    public function test_a_kept_answer_is_not_served_once_its_registration_names_another_person(): void
    {
        $event = $this->eventWithAgeLines([], $this->at(3));
        $teacher = $this->teacherOf($event);
        $merged = $this->people->person(name: 'Sample Guest One');
        $kept = $this->people->person(name: 'Sample Guest Two');
        $guest = $this->registrations->registered($event, $merged)->registrations[0];
        [$meeting] = $this->meetings($event);
        $this->travelTo($meeting->starts_at);
        [, $as] = $this->signedIn(person: $teacher);
        $key = ['Idempotency-Key' => 'scan-'.$this->unknownId()->value];
        $body = ['credential' => $this->passOf($guest), 'meetingId' => $meeting->public_id];
        $path = '/api/v1/events/'.$event->public_id.'/checkIns';
        $this->callOperation('POST', $path, $body, [...$as, ...$key])->assertStatus(201)->assertJsonPath('person.name', 'Sample Guest One');

        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $merged));

        $this->callOperation('POST', $path, $body, [...$as, ...$key])->assertStatus(409)->assertJsonPath('error.code', 'alreadyCheckedIn')
            ->assertJsonPath('error.checkIn.person.name', 'Sample Guest Two');
    }

    public function test_a_kept_answer_whose_people_cannot_be_read_is_not_served(): void
    {
        $event = $this->eventWithAgeLines([], $this->at(3));
        $teacher = $this->teacherOf($event);
        $guest = $this->registrations->registered($event, $this->people->person(name: 'Sample Guest One'))->registrations[0];
        [$meeting] = $this->meetings($event);
        $this->travelTo($meeting->starts_at);
        [, $as] = $this->signedIn(person: $teacher);
        $key = 'scan-'.$this->unknownId()->value;
        $body = ['credential' => $this->passOf($guest), 'meetingId' => $meeting->public_id];
        $path = '/api/v1/events/'.$event->public_id.'/checkIns';
        $this->callOperation('POST', $path, $body, [...$as, 'Idempotency-Key' => $key])->assertStatus(201);

        $this->assertSame(1, $this->app->make(WorkingStore::class)->write(WorkingTable::IdempotencyKeys, static fn (Builder $rows): int => $rows
            ->where('operation_id', 'checkInRegistration')->where('key', $key)->update(['answered_reaches' => '[{"personId":"not whole"}]'])));

        $this->callOperation('POST', $path, $body, [...$as, 'Idempotency-Key' => $key])->assertStatus(409)->assertJsonPath('error.code', 'alreadyCheckedIn');
    }

    public function test_the_failures_of_refused_scans_stand_after_the_refused_calls_rollback_in_the_database_store(): void
    {
        LimiterStore::use($this->app, 'database');
        $this->settings->set(RateLimitSettings::failuresPerMinute(RateLimitClass::CheckIn), 2);
        $event = $this->aClass();
        $teacher = $this->teacherOf($event);
        [$meeting] = $this->meetings($event);
        $this->travelTo($meeting->starts_at);
        [, $as] = $this->signedIn(person: $teacher);

        $this->scan($event, 'guess one', $meeting->public_id, $as)->assertStatus(422);
        $this->scan($event, 'guess two', $meeting->public_id, $as)->assertStatus(422);
        $this->scan($event, 'guess three', $meeting->public_id, $as)->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
    }

    public function test_a_badge_of_a_revoked_phone_is_refused_and_a_person_on_the_waiting_list_is_said_to_hold_no_seat(): void
    {
        $event = $this->aClass(courseId: $this->ground->membersCourse($this->money(0), 1)->id);
        $teacher = $this->teacherOf($event);
        $revoked = $this->member(null);
        $this->registered($event, $revoked);
        $waiting = $this->member(null);
        [, $theirs] = $this->signedIn(person: $waiting);
        $this->callOperation('POST', '/api/v1/events/'.$event->public_id.'/waitlistEntries', ['quantity' => 1], [...$theirs, 'Idempotency-Key' => 'join-'.$this->unknownId()->value])->assertStatus(201);
        $old = $this->phoneOf($revoked);
        $this->app->make(BadgeEnrollments::class)->revoke($old['enrollment']);
        [$meeting] = $this->meetings($event);
        $this->travelTo($meeting->starts_at);
        [, $as] = $this->signedIn(person: $teacher);
        [, $blind] = $this->signedIn([Permission::EventsEventSubmitAttendance, Permission::EventsEventAttendanceEdit, Permission::EventsEventCheckInDelete, Permission::EventsEventCheckInEdit, Permission::EventsEventCheckInCreate, Permission::EventsEventRegistrationSearchView, Permission::EventsEventRosterView, Permission::EventsEventView, Permission::EventsCheckInSignatureRequestCreate]);
        $phone = $this->phoneOf($waiting);

        $this->scan($event, $this->codeOf($old, $revoked), $meeting->public_id, $as)->assertStatus(422)->assertJsonPath('error.code', 'credentialNotAccepted')->assertJsonPath('error.reason', 'enrollmentRevoked');
        $this->scan($event, $this->codeOf($phone, $waiting, 2), $meeting->public_id, $as)->assertStatus(422)->assertJsonPath('error.code', 'registrationNotValid')
            ->assertJsonPath('error.message', 'This person is on the waiting list for this class and holds no seat.');
        $this->scan($event, $this->codeOf($phone, $waiting), $meeting->public_id, $blind)->assertStatus(422)->assertJsonPath('error.code', 'notRegistered');
    }

    public function test_a_check_in_by_badge_leaves_the_notice_of_a_new_phone_for_the_next_badge_in_at_a_reader(): void
    {
        $event = $this->aClass();
        $teacher = $this->teacherOf($event);
        $person = $this->member(null);
        $this->registered($event, $person);
        [$meeting] = $this->meetings($event);
        $this->travelTo($meeting->starts_at);
        [, $as] = $this->signedIn(person: $teacher);
        $phone = $this->phoneOf($person);
        $checkedIn = $this->codeOf($phone, $person, 2);
        $this->scan($event, $checkedIn, $meeting->public_id, $as)->assertStatus(201);
        $atReader = fn (string $code): ScannedCredential => DB::transaction(fn (): ScannedCredential => $this->app->make(CredentialScan::class)->scan($code, now()->toDateTimeImmutable()));

        $same = $atReader($checkedIn);
        $older = $atReader($this->codeOf($phone, $person, 3));
        $next = $atReader($this->codeOf($phone, $person, 1));
        $after = $atReader($this->codeOf($phone, $person, 0));

        $this->assertSame([AccessReason::BadgeReplayed, null], [$same->refusal, $same->notice], 'The code that checked them in is used.');
        $this->assertSame([AccessReason::BadgeReplayed, null], [$older->refusal, $older->notice], 'An older code is used too.');
        $this->assertSame([null, AccessNotice::NewPhoneEnrolled], [$next->refusal, $next->notice]);
        $this->assertSame([null, null], [$after->refusal, $after->notice], 'The notice is told once.');
    }

    public function test_a_personal_token_is_counted_apart_from_its_person(): void
    {
        $this->settings->set(RateLimitSettings::perSource(RateLimitClass::CheckIn), 3);
        $event = $this->aClass();
        $teacher = $this->teacherOf($event);
        $registration = $this->registered($event);
        [$meeting] = $this->meetings($event);
        $this->travelTo($meeting->starts_at);
        [, $personal] = $this->signedInWithPersonalToken(person: $teacher);
        [, $as] = $this->signedIn(person: $teacher);

        foreach ([1, 2, 3] as $call) {
            $this->assertNotSame(429, $this->checkIn($event, $registration, $meeting, $personal)->status());
        }
        $this->checkIn($event, $registration, $meeting, $personal)->assertStatus(429)->assertJsonPath('error.code', 'overLimit');

        $this->assertNotSame(429, $this->checkIn($event, $registration, $meeting, $as)->status(), 'The person signed in is a source of their own.');
    }

    public function test_a_refused_scan_writes_a_log_line_of_its_own_with_its_code_and_reason(): void
    {
        $event = $this->aClass();
        $teacher = $this->teacherOf($event);
        [$meeting] = $this->meetings($event);
        $this->travelTo($meeting->starts_at);
        [, $as] = $this->signedIn(person: $teacher);

        $this->scan($event, 'not a code at all', $meeting->public_id, $as)->assertStatus(422);

        $lines = array_values(array_filter($this->log->entries(), static fn (array $entry): bool => $entry['message'] === 'Scan refused at a check-in'));
        $this->assertCount(1, $lines);
        $this->assertSame('warning', $lines[0]['level']);
        $this->assertSame(['eventId' => $event->public_id, 'code' => 'credentialNotAccepted', 'reason' => 'credentialUnknown'], ApiTestCase::withoutTags($lines[0]['context']));
    }

    public function test_one_way_is_sent_never_both_and_never_neither(): void
    {
        $event = $this->aClass();
        $registration = $this->registered($event);
        [$meeting] = $this->meetings($event);
        $this->travelTo($meeting->starts_at);
        [, $as] = $this->signedIn([Permission::EventsEventSubmitAttendance, Permission::EventsEventAttendanceEdit, Permission::EventsEventCheckInDelete, Permission::EventsEventCheckInEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::EventsEventCheckInCreate, Permission::EventsEventRegistrationSearchView, Permission::EventsEventRosterView, Permission::EventsEventView, Permission::EventsCheckInSignatureRequestCreate]);
        $path = '/api/v1/events/'.$event->public_id.'/checkIns';

        $this->callOperation('POST', $path, ['meetingId' => $meeting->public_id], $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->callOperation('POST', $path, ['meetingId' => $meeting->public_id, 'eventRegistrationId' => $registration->public_id, 'credential' => 'a code'], $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->callOperation('POST', $path, ['meetingId' => $meeting->public_id, 'credential' => 'a code', 'late' => true], $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
    }

    public function test_nothing_of_what_was_scanned_is_in_any_table_log_line_or_answer(): void
    {
        // The six refusals before the last scan reach the failure number, so the last is held.
        $this->settings->set(RateLimitSettings::failuresPerMinute(RateLimitClass::CheckIn), 6);
        $event = $this->eventWithAgeLines([], $this->at(3));
        $other = $this->eventWithAgeLines([], $this->at(5));
        $teacher = $this->teacherOf($event);
        $guest = $this->registrations->registered($event, $this->people->person(name: 'Sample Guest One'))->registrations[0];
        $elsewhere = $this->registrations->registered($other, $this->people->person(name: 'Sample Guest Two'))->registrations[0];
        $person = $this->member(null);
        $this->registered($event, $person);
        $stranger = $this->member(null);
        [$meeting] = $this->meetings($event);
        $this->travelTo($meeting->starts_at);
        [, $as] = $this->signedIn(person: $teacher);
        $pass = $this->passOf($guest);
        $phone = $this->phoneOf($person);
        $badge = $this->codeOf($phone, $person, 2);
        $replayed = $badge;
        $expired = $this->codeOf($phone, $person, 16);
        $notRegistered = $this->codeOf($this->phoneOf($stranger), $stranger);
        $otherClass = $this->passOf($elsewhere);
        $unknown = 'mhp_'.bin2hex(random_bytes(16));
        $paused = $this->codeOf($phone, $person, 1);

        $answers = [];
        $statuses = [];
        foreach ([$pass, $badge, $pass, $replayed, $expired, $notRegistered, $otherClass, $unknown, $paused] as $text) {
            $answer = $this->callOperation('POST', '/api/v1/events/'.$event->public_id.'/checkIns', ['credential' => $text, 'meetingId' => $meeting->public_id], [...$as, 'Idempotency-Key' => 'scan-'.$this->unknownId()->value]);
            $answers[] = (string) $answer->getContent();
            $statuses[] = $answer->getStatusCode().' '.($answer->json('error.code') ?? '');
        }

        $this->assertSame(['201 ', '201 ', '409 alreadyCheckedIn', '422 credentialNotAccepted', '422 credentialNotAccepted', '422 notRegistered', '422 registrationNotValid', '422 credentialNotAccepted', '429 overLimit'], $statuses, 'Every answer the operation gives is searched.');
        $this->assertGreaterThan(0, DB::table('idempotency_keys')->where('operation_id', 'checkInRegistration')->count(), 'A kept row is searched too.');
        $this->assertSame(2, $this->stored(EventCheckIn::class)->whereIn('event_registration_id', $this->stored(Registration::class)->where('event_id', $event->id)->select('id'))->count());
        $logged = json_encode($this->log->entries(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        /** @var list<string> $tables */
        $tables = DB::table('information_schema.tables')->where('table_schema', DB::raw('current_schema()'))->where('table_type', 'BASE TABLE')->orderBy('table_name')->pluck('table_name')->all();
        $this->assertContains('audit_entries', $tables);
        $this->assertContains('idempotency_keys', $tables);
        foreach ([$pass, $badge, $expired, $notRegistered, $otherClass, $unknown, $paused] as $text) {
            $this->assertStringNotContainsString($text, $logged, 'No log line holds it.');
            foreach ($answers as $answer) {
                $this->assertStringNotContainsString($text, $answer, 'No answer holds it.');
            }
            foreach ($tables as $table) {
                $this->assertFalse(TableText::anyHolds([$table], $text), "Nothing in {$table} holds it.");
            }
        }
    }

    /**
     * A person with a sign-in who teaches a class.
     *
     * @param  Event  $event  The class.
     */
    private function teacherOf(Event $event): Person
    {
        $teacher = $this->people->withSignIn();
        $this->teach($event, [$teacher]);

        return $teacher;
    }

    /**
     * A phone enrolled for a person's badge, through the badges part's own service. A phone is set up
     * before the class it is shown at, so where the test has moved its clock ahead to the class's day it
     * is enrolled at the real time, and the clock is then put back where the test had it: an enrollment made
     * ahead of the real time would be met by a later test of the run that revokes every phone at the
     * real time, and refused there as revoked before it was made.
     *
     * @param  Person  $person  Whose it is.
     * @return array{key: PhoneKey, enrollment: BadgeEnrollment}
     */
    private function phoneOf(Person $person): array
    {
        $key = PhoneKey::make();
        $moved = CarbonImmutable::now();
        $ahead = $moved > new \DateTimeImmutable;
        if ($ahead) {
            $this->travelBack();
        }
        $enrollment = $this->app->make(BadgeEnrollments::class)->enroll($person, $key->publicKey(), 'Sample phone');
        if ($ahead) {
            $this->travelTo($moved);
        }
        $this->assertInstanceOf(BadgeEnrollment::class, $enrollment);

        return ['key' => $key, 'enrollment' => $enrollment];
    }

    /**
     * A badge's code a phone made some seconds before now, as it shows it.
     *
     * @param  array{key: PhoneKey, enrollment: BadgeEnrollment}  $phone  The phone.
     * @param  Person  $person  Whose badge it is.
     * @param  int  $secondsAgo  How long ago it was made.
     */
    private function codeOf(array $phone, Person $person, int $secondsAgo = 1): string
    {
        return $phone['key']->code($person->public_id, $phone['enrollment']->public_id, now()->getTimestamp() - $secondsAgo);
    }

    /**
     * The text of a new pass issued for a nonmember's registration.
     *
     * @param  Registration  $registration  The registration.
     */
    private function passOf(Registration $registration): string
    {
        return $this->app->make(ClassPasses::class)->issue($registration)->text();
    }

    /**
     * Scan a code at a meeting of a class, as a caller.
     *
     * @param  Event  $event  The class.
     * @param  string  $code  What was scanned.
     * @param  string  $meetingId  The meeting's id.
     * @param  array<string, string>  $as  The caller's headers.
     * @param  array<string, mixed>  $more  Any other fields of the body.
     * @return TestResponse<Response>
     */
    private function scan(Event $event, string $code, string $meetingId, array $as, array $more = []): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/events/'.$event->public_id.'/checkIns', ['credential' => $code, 'meetingId' => $meetingId, ...$more], $as);
    }
}
