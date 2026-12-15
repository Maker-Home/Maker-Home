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
use App\Models\People\Person;
use App\Models\Permissions\RoleGrant;
use App\Models\Registrations\CheckIn;
use App\Models\Registrations\Registration;
use App\Models\Sessions\Session;
use App\Services\Access\CredentialScan;
use App\Services\Audit\WorkingStore;
use App\Services\Badges\BadgeEnrollments;
use App\Services\Permissions\RoleGrantService;
use App\Services\Registrations\SessionPasses;
use App\Services\Sessions\SessionDays;
use App\Support\Access\ScannedCredential;
use App\Support\ActedBy;
use App\Support\RateLimits\RateLimitSettings;
use App\Support\Sessions\SessionSettings;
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
 * phone signs one, and a real session pass: a person registered is checked in and the check-in keeps the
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
        $this->swap(LoggerInterface::class, $this->log);
    }

    public function test_a_badge_of_a_person_registered_checks_them_in_and_a_new_code_of_theirs_answers_that_they_are(): void
    {
        $session = $this->aClass();
        $teacher = $this->teacherOf($session);
        $person = $this->member(null);
        $registration = $this->registered($session, $person);
        $tapped = $this->registered($session);
        $this->travelTo($session->starts_at);
        [, $as] = $this->signedIn(person: $teacher);
        $phone = $this->phoneOf($person);
        $code = $this->codeOf($phone, $person, 2);

        $made = $this->scan($session, $code, $as)->assertStatus(201);

        $made->assertJsonPath('registrationId', $registration->public_id)->assertJsonPath('credentialType', 'badge')
            ->assertJsonPath('person.name', $person->display_name)->assertJsonPath('late', false);
        $this->assertNotNull($made->json('checkedInAt'));
        $this->assertSame(1, $this->hooksOf('registration.checkedIn', $registration->public_id));
        $again = $this->scan($session, $this->codeOf($phone, $person, 1), $as)->assertStatus(409);
        $again->assertJsonPath('error.code', 'alreadyCheckedIn')->assertJsonPath('error.checkIn.id', $made->json('id'))->assertJsonPath('error.checkIn.person.name', $person->display_name);
        $this->assertNotNull($again->json('error.checkIn.checkedInAt'), 'The time they were checked in shows.');
        $this->scan($session, $code, $as)->assertStatus(422)->assertJsonPath('error.code', 'credentialNotAccepted')->assertJsonPath('error.reason', 'badgeReplayed');
        $this->assertSame(1, $this->stored(CheckIn::class)->where('registration_id', $registration->id)->count());
        $this->checkIn($session, $tapped, $as)->assertStatus(201)->assertJsonPath('credentialType', null);
    }

    public function test_a_scan_too_early_is_warned_of_leaves_the_code_unused_and_is_taken_with_allow_early(): void
    {
        $session = $this->aClass();
        $teacher = $this->teacherOf($session);
        $person = $this->member(null);
        $registration = $this->registered($session, $person);
        $this->travelTo($session->starts_at->subMinutes(SessionSettings::DEFAULT_EARLY_CHECK_IN_MINUTES)->subSecond());
        [, $as] = $this->signedIn(person: $teacher);
        $code = $this->codeOf($this->phoneOf($person), $person, 2);

        $this->scan($session, $code, $as)->assertStatus(409)->assertJsonPath('error.code', 'tooEarly');
        $this->assertSame(0, $this->stored(CheckIn::class)->where('registration_id', $registration->id)->count());
        $this->scan($session, $code, $as, ['allowEarly' => true])->assertStatus(201)->assertJsonPath('registrationId', $registration->public_id)->assertJsonPath('credentialType', 'badge');
    }

    public function test_a_pass_checks_in_its_nonmember_and_a_pass_of_another_class_or_a_canceled_registration_says_which(): void
    {
        $session = $this->sessionWithAgeLines([], $this->at(3));
        $other = $this->sessionWithAgeLines([], $this->at(5));
        $teacher = $this->teacherOf($session);
        $guest = $this->registrations->registered($session, $this->people->person(name: 'Sample Guest One'))->registrations[0];
        $elsewhere = $this->registrations->registered($other, $this->people->person(name: 'Sample Guest Two'))->registrations[0];
        $member = $this->member(null);
        $canceled = $this->registered($session, $member);
        $this->registrations->canceled($canceled, $this->people->person());
        $this->travelTo($session->starts_at);
        [, $as] = $this->signedIn(person: $teacher);

        $this->scan($session, $this->passOf($guest), $as)->assertStatus(201)
            ->assertJsonPath('registrationId', $guest->public_id)->assertJsonPath('credentialType', 'sessionPass')->assertJsonPath('person.name', 'Sample Guest One');
        $this->scan($session, $this->passOf($elsewhere), $as)->assertStatus(422)->assertJsonPath('error.code', 'registrationNotValid')
            ->assertJsonPath('error.message', 'This pass is for another class, Sample class for ages, on '.$this->app->make(SessionDays::class)->local($other->starts_at)->format('l, F j').'.');
        $this->scan($session, $this->codeOf($this->phoneOf($member), $member), $as)->assertStatus(422)
            ->assertJsonPath('error.code', 'registrationNotValid')->assertJsonPath('error.message', 'That registration was canceled.');
        $this->assertSame(0, $this->stored(CheckIn::class)->whereIn('registration_id', [$elsewhere->id, $canceled->id])->count(), 'Nobody else is checked in.');
    }

    public function test_a_person_not_registered_and_a_code_not_taken_name_nobody(): void
    {
        $session = $this->aClass();
        $teacher = $this->teacherOf($session);
        $stranger = $this->member(null);
        $this->travelTo($session->starts_at->subHour());
        [, $as] = $this->signedIn(person: $teacher);
        $phone = $this->phoneOf($stranger);
        $before = $this->scan($session, $this->codeOf($phone, $stranger, 3), $as)->assertStatus(422)->assertJsonPath('error.code', 'notRegistered')
            ->assertJsonPath('error.seatFree', true)->assertJsonPath('error.message', 'This person is not registered for this class. A seat is free: they can register on their own phone.');
        $this->travelTo($session->starts_at);

        $responses = [
            $before,
            $this->scan($session, $this->codeOf($phone, $stranger), $as)->assertStatus(422)->assertJsonPath('error.code', 'notRegistered')
                ->assertJsonPath('error.seatFree', false)->assertJsonPath('error.message', 'This person is not registered for this class.'),
            $this->scan($session, 'not a code at all', $as)->assertStatus(422)->assertJsonPath('error.code', 'credentialNotAccepted')->assertJsonPath('error.reason', 'credentialUnknown'),
            $this->scan($session, $this->codeOf($phone, $stranger, 16), $as)->assertStatus(422)->assertJsonPath('error.code', 'credentialNotAccepted')->assertJsonPath('error.reason', 'badgeExpired'),
        ];

        foreach ($responses as $response) {
            $body = (string) $response->getContent();
            $this->assertStringNotContainsString($stranger->display_name, $body, 'The answer names nobody.');
            $this->assertStringNotContainsString($stranger->public_id, $body, 'The answer gives no id.');
            $this->assertStringNotContainsString($phone['enrollment']->public_id, $body);
        }
    }

    public function test_a_code_scanned_for_a_class_the_caller_does_not_teach_is_refused_before_it_is_used(): void
    {
        $session = $this->aClass();
        $this->teacherOf($session);
        $outsider = $this->people->withSignIn();
        $this->teach($this->aClass(), [$outsider]);
        $person = $this->member(null);
        $this->registered($session, $person);
        $this->travelTo($session->starts_at);
        [, $theirs] = $this->signedIn(person: $outsider);
        [, $admin] = $this->signedIn([Permission::EventsSessionSubmitAttendance, Permission::EventsAttendanceEdit, Permission::EventsCheckInDelete, Permission::EventsCheckInEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::EventsCheckInCreate, Permission::EventsRegistrationSearchView, Permission::EventsRosterView, Permission::EventsSessionView, Permission::EventsCheckInSignatureRequestCreate]);
        $phone = $this->phoneOf($person);
        $code = $this->codeOf($phone, $person);

        $refused = $this->scan($session, $code, $theirs);

        $this->assertContains($refused->getStatusCode(), [403, 404], (string) $refused->getContent());
        $this->assertSame(0, DB::table('badge_enrollment_uses')->where('badge_enrollment_id', $phone['enrollment']->id)->count(), 'The code was not used.');
        $this->scan($session, $code, $admin)->assertStatus(201)->assertJsonPath('credentialType', 'badge');
    }

    public function test_past_the_failure_number_a_scan_and_a_tap_are_refused_to_the_minutes_end_while_another_person_goes_on(): void
    {
        $session = $this->aClass();
        $teacher = $this->teacherOf($session);
        $person = $this->member(null);
        $registration = $this->registered($session, $person);
        $this->travelTo($session->starts_at);
        [, $as] = $this->signedIn(person: $teacher);
        [, $another] = $this->signedIn([Permission::EventsSessionSubmitAttendance, Permission::EventsAttendanceEdit, Permission::EventsCheckInDelete, Permission::EventsCheckInEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::EventsCheckInCreate, Permission::EventsRegistrationSearchView, Permission::EventsRosterView, Permission::EventsSessionView, Permission::EventsCheckInSignatureRequestCreate]);
        $phone = $this->phoneOf($person);
        $number = $this->settings->integer(RateLimitSettings::failuresPerMinute(RateLimitClass::CheckIn));
        $checkedIn = fn (): int => $this->stored(CheckIn::class)->where('registration_id', $registration->id)->count();

        for ($guess = 1; $guess <= $number; $guess++) {
            $this->assertSame(422, $this->scan($session, 'guess '.$guess, $as)->getStatusCode(), "Refused scan {$guess} is answered as itself.");
        }
        $held = $this->scan($session, $this->codeOf($phone, $person), $as)->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
        $tapped = $this->checkIn($session, $registration, $as)->assertStatus(429)->assertJsonPath('error.code', 'overLimit');

        $wait = (string) (60 - CarbonImmutable::now()->getTimestamp() % 60);
        $this->assertSame([$wait, $wait], [$held->headers->get('Retry-After'), $tapped->headers->get('Retry-After')], 'Each says the seconds to the end of the minute.');
        $this->assertSame(0, DB::table('badge_enrollment_uses')->where('badge_enrollment_id', $phone['enrollment']->id)->count(), 'The code was not looked at.');
        $this->assertSame(0, $checkedIn(), 'Nobody is checked in by a held call.');
        $this->scan($session, 'guess by another', $another)->assertStatus(422)->assertJsonPath('error.code', 'credentialNotAccepted');

        $this->travelTo(CarbonImmutable::now()->addMinute()->startOfMinute());
        $this->checkIn($session, $registration, $as)->assertStatus(201);
        $this->assertSame(1, $checkedIn());
        for ($guess = 1; $guess <= $number; $guess++) {
            $this->scan($session, 'again '.$guess, $as);
        }
        $this->scan($session, 'one more', $as)->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
    }

    public function test_a_scan_takes_a_badge_and_a_pass_and_nothing_else_a_card_and_a_text_that_was_a_printed_code_among_them(): void
    {
        $session = $this->aClass();
        $teacher = $this->teacherOf($session);
        $person = $this->member(null);
        $this->registered($session, $person);
        $cards = $this->app->make(AccessCardFixture::class);
        $number = $cards->newNumber();
        $cards->assign($person, $number);
        $this->travelTo($session->starts_at);
        [, $as] = $this->signedIn(person: $teacher);

        $this->scan($session, $number, $as)->assertStatus(422)->assertJsonPath('error.code', 'credentialNotAccepted')->assertJsonPath('error.reason', 'credentialUnknown');
        $formerPrintedCode = 'mhc_'.substr($this->unknownId()->value.$this->unknownId()->value, 0, 43);
        $this->scan($session, $formerPrintedCode, $as)->assertStatus(422)->assertJsonPath('error.code', 'credentialNotAccepted')->assertJsonPath('error.reason', 'credentialUnknown');

        $this->assertSame(0, $this->stored(CheckIn::class)->whereIn('registration_id', $this->stored(Registration::class)->where('session_id', $session->id)->select('id'))->count(), 'Nobody is checked in.');
    }

    public function test_a_caller_who_takes_attendance_and_reads_the_roster_checks_in_whoever_is_registered_whatever_they_may_see_of_them(): void
    {
        $session = $this->sessionWithAgeLines([], $this->at(3));
        $teacher = $this->teacherOf($session);
        $guest = $this->registrations->registered($session, $this->people->person(name: 'Sample Guest One'))->registrations[0];
        $member = $this->member(null);
        $this->registered($session, $member);
        $arrived = $this->member(null);
        $tapped = $this->registered($session, $arrived);
        $this->travelTo($session->starts_at);
        [, $theirs] = $this->signedIn(person: $teacher);
        $this->checkIn($session, $tapped, $theirs)->assertStatus(201);
        [, $blind] = $this->signedIn([Permission::EventsSessionSubmitAttendance, Permission::EventsAttendanceEdit, Permission::EventsCheckInDelete, Permission::EventsCheckInEdit, Permission::EventsCheckInCreate, Permission::EventsRegistrationSearchView, Permission::EventsRosterView, Permission::EventsSessionView, Permission::EventsCheckInSignatureRequestCreate]);

        $responses = [
            $this->scan($session, $this->codeOf($this->phoneOf($member), $member), $blind),
            $this->scan($session, $this->passOf($guest), $blind),
        ];

        foreach ($responses as $response) {
            $response->assertStatus(201);
        }
        $this->assertSame(['Sample Guest One'], [$responses[1]->json('person.name')], 'A check-in names its person to a reader of the roster.');
        $this->assertSame(3, $this->stored(CheckIn::class)->whereIn('registration_id', $this->stored(Registration::class)->where('session_id', $session->id)->select('id'))->count(), 'Each is checked in, beside the tap.');
    }

    public function test_a_kept_answer_is_served_again_only_while_the_caller_may_still_check_people_in(): void
    {
        $session = $this->sessionWithAgeLines([], $this->at(3));
        $this->teacherOf($session);
        $guest = $this->registrations->registered($session, $this->people->person(name: 'Sample Guest One'))->registrations[0];
        $tapped = $this->registered($session);
        $this->travelTo($session->starts_at);
        [$admin, $as] = $this->signedIn([Permission::EventsSessionSubmitAttendance, Permission::EventsAttendanceEdit, Permission::EventsCheckInDelete, Permission::EventsCheckInEdit, Permission::EventsCheckInCreate, Permission::EventsRegistrationSearchView, Permission::EventsRosterView, Permission::EventsSessionView, Permission::EventsCheckInSignatureRequestCreate]);
        $this->grantPermissionsTo($admin, [Permission::MembersPersonView, Permission::MembersPersonPhotoView]);
        $pass = $this->passOf($guest);
        $path = '/api/v1/sessions/'.$session->public_id.'/checkIns';
        $scanBody = ['credential' => $pass];
        $tapBody = ['registrationId' => $tapped->public_id];
        $scanKey = ['Idempotency-Key' => 'scan-'.$this->unknownId()->value];
        $tapKey = ['Idempotency-Key' => 'tap-'.$this->unknownId()->value];

        $first = $this->callOperation('POST', $path, $scanBody, [...$as, ...$scanKey])->assertStatus(201)->assertJsonPath('person.name', 'Sample Guest One');
        $this->callOperation('POST', $path, $tapBody, [...$as, ...$tapKey])->assertStatus(201);
        $this->callOperation('POST', $path, $scanBody, [...$as, ...$scanKey])->assertStatus(201)->assertJsonPath('id', $first->json('id'));
        foreach ($this->stored(RoleGrant::class)->where('person_id', $admin->id)->get() as $grant) {
            $this->assertTrue($this->app->make(RoleGrantService::class)->end($grant, ActedBy::system()));
        }

        $this->callOperation('POST', $path, $scanBody, [...$as, ...$scanKey])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('POST', $path, $tapBody, [...$as, ...$tapKey])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
    }

    public function test_a_pass_of_a_class_the_caller_may_not_read_names_no_class(): void
    {
        $session = $this->sessionWithAgeLines([], $this->at(3));
        $teacher = $this->teacherOf($session);
        $other = $this->sessionWithAgeLines([], $this->at(6));
        $elsewhere = $this->registrations->registered($other, $this->people->person(name: 'Sample Guest Two'))->registrations[0];
        // No operation takes a published session back to a draft; the row is written so to hold a class the caller may not read.
        $other->published_at = null;
        $this->assertTrue(DB::transaction(static fn (): bool => $other->save()));
        $this->travelTo($session->starts_at);
        [, $as] = $this->signedIn(person: $teacher);
        [, $readsAll] = $this->signedIn([Permission::EventsSessionSubmitAttendance, Permission::EventsAttendanceEdit, Permission::EventsCheckInDelete, Permission::EventsCheckInEdit, Permission::EventsSessionView, Permission::EventsSessionPublisherView, Permission::EventsCheckInCreate, Permission::EventsRegistrationSearchView, Permission::EventsRosterView, Permission::EventsCheckInSignatureRequestCreate]);
        $pass = $this->passOf($elsewhere);

        $this->scan($session, $pass, $as)->assertStatus(422)->assertJsonPath('error.code', 'registrationNotValid')
            ->assertJsonPath('error.message', 'This pass is for another class.');
        $this->assertStringStartsWith('This pass is for another class, Sample class for ages, on ', (string) $this->scan($session, $pass, $readsAll)->assertStatus(422)->json('error.message'));
    }

    public function test_a_kept_answer_is_not_served_once_its_registration_names_another_person(): void
    {
        $session = $this->sessionWithAgeLines([], $this->at(3));
        $teacher = $this->teacherOf($session);
        $merged = $this->people->person(name: 'Sample Guest One');
        $kept = $this->people->person(name: 'Sample Guest Two');
        $guest = $this->registrations->registered($session, $merged)->registrations[0];
        $this->travelTo($session->starts_at);
        [, $as] = $this->signedIn(person: $teacher);
        $key = ['Idempotency-Key' => 'scan-'.$this->unknownId()->value];
        $body = ['credential' => $this->passOf($guest)];
        $path = '/api/v1/sessions/'.$session->public_id.'/checkIns';
        $this->callOperation('POST', $path, $body, [...$as, ...$key])->assertStatus(201)->assertJsonPath('person.name', 'Sample Guest One');

        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $merged));

        $this->callOperation('POST', $path, $body, [...$as, ...$key])->assertStatus(409)->assertJsonPath('error.code', 'alreadyCheckedIn')
            ->assertJsonPath('error.checkIn.person.name', 'Sample Guest Two');
    }

    public function test_a_kept_answer_whose_people_cannot_be_read_is_not_served(): void
    {
        $session = $this->sessionWithAgeLines([], $this->at(3));
        $teacher = $this->teacherOf($session);
        $guest = $this->registrations->registered($session, $this->people->person(name: 'Sample Guest One'))->registrations[0];
        $this->travelTo($session->starts_at);
        [, $as] = $this->signedIn(person: $teacher);
        $key = 'scan-'.$this->unknownId()->value;
        $body = ['credential' => $this->passOf($guest)];
        $path = '/api/v1/sessions/'.$session->public_id.'/checkIns';
        $this->callOperation('POST', $path, $body, [...$as, 'Idempotency-Key' => $key])->assertStatus(201);

        $this->assertSame(1, $this->app->make(WorkingStore::class)->write(WorkingTable::IdempotencyKeys, static fn (Builder $rows): int => $rows
            ->where('operation_id', 'checkInRegistration')->where('key', $key)->update(['response_authorizations' => '[{"personId":"not whole"}]'])));

        $this->callOperation('POST', $path, $body, [...$as, 'Idempotency-Key' => $key])->assertStatus(409)->assertJsonPath('error.code', 'alreadyCheckedIn');
    }

    public function test_the_failures_of_refused_scans_stand_after_the_refused_calls_rollback_in_the_database_store(): void
    {
        LimiterStore::use($this->app, 'database');
        $this->settings->set(RateLimitSettings::failuresPerMinute(RateLimitClass::CheckIn), 2);
        $session = $this->aClass();
        $teacher = $this->teacherOf($session);
        $this->travelTo($session->starts_at);
        [, $as] = $this->signedIn(person: $teacher);

        $this->scan($session, 'guess one', $as)->assertStatus(422);
        $this->scan($session, 'guess two', $as)->assertStatus(422);
        $this->scan($session, 'guess three', $as)->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
    }

    public function test_a_badge_of_a_revoked_phone_is_refused_and_a_person_on_the_waiting_list_is_said_to_hold_no_seat(): void
    {
        $session = $this->aClass(programId: $this->ground->membersProgram($this->money(0), 1)->id);
        $teacher = $this->teacherOf($session);
        $revoked = $this->member(null);
        $this->registered($session, $revoked);
        $waiting = $this->member(null);
        [, $theirs] = $this->signedIn(person: $waiting);
        $this->callOperation('POST', '/api/v1/sessions/'.$session->public_id.'/waitlistEntries', ['quantity' => 1], [...$theirs, 'Idempotency-Key' => 'join-'.$this->unknownId()->value])->assertStatus(201);
        $old = $this->phoneOf($revoked);
        $this->app->make(BadgeEnrollments::class)->revoke($old['enrollment']);
        $this->travelTo($session->starts_at);
        [, $as] = $this->signedIn(person: $teacher);
        [, $blind] = $this->signedIn([Permission::EventsSessionSubmitAttendance, Permission::EventsAttendanceEdit, Permission::EventsCheckInDelete, Permission::EventsCheckInEdit, Permission::EventsCheckInCreate, Permission::EventsRegistrationSearchView, Permission::EventsRosterView, Permission::EventsSessionView, Permission::EventsCheckInSignatureRequestCreate]);
        $phone = $this->phoneOf($waiting);

        $this->scan($session, $this->codeOf($old, $revoked), $as)->assertStatus(422)->assertJsonPath('error.code', 'credentialNotAccepted')->assertJsonPath('error.reason', 'enrollmentRevoked');
        $this->scan($session, $this->codeOf($phone, $waiting, 2), $as)->assertStatus(422)->assertJsonPath('error.code', 'registrationNotValid')
            ->assertJsonPath('error.message', 'This person is on the waiting list for this class and holds no seat.');
        $this->scan($session, $this->codeOf($phone, $waiting), $blind)->assertStatus(422)->assertJsonPath('error.code', 'registrationNotValid');
    }

    public function test_a_check_in_by_badge_leaves_the_notice_of_a_new_phone_for_the_next_badge_in_at_a_reader(): void
    {
        $session = $this->aClass();
        $teacher = $this->teacherOf($session);
        $person = $this->member(null);
        $this->registered($session, $person);
        $this->travelTo($session->starts_at);
        [, $as] = $this->signedIn(person: $teacher);
        $phone = $this->phoneOf($person);
        $checkedIn = $this->codeOf($phone, $person, 2);
        $this->scan($session, $checkedIn, $as)->assertStatus(201);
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
        $session = $this->aClass();
        $teacher = $this->teacherOf($session);
        $registration = $this->registered($session);
        $this->travelTo($session->starts_at);
        [, $personal] = $this->signedInWithPersonalToken(person: $teacher);
        [, $as] = $this->signedIn(person: $teacher);

        foreach ([1, 2, 3] as $call) {
            $this->assertNotSame(429, $this->checkIn($session, $registration, $personal)->status());
        }
        $this->checkIn($session, $registration, $personal)->assertStatus(429)->assertJsonPath('error.code', 'overLimit');

        $this->assertNotSame(429, $this->checkIn($session, $registration, $as)->status(), 'The person signed in is a source of their own.');
    }

    public function test_a_refused_scan_writes_a_log_line_of_its_own_with_its_code_and_reason(): void
    {
        $session = $this->aClass();
        $teacher = $this->teacherOf($session);
        $this->travelTo($session->starts_at);
        [, $as] = $this->signedIn(person: $teacher);

        $this->scan($session, 'not a code at all', $as)->assertStatus(422);

        $lines = array_values(array_filter($this->log->entries(), static fn (array $entry): bool => $entry['message'] === 'Scan refused at a check-in'));
        $this->assertCount(1, $lines);
        $this->assertSame('warning', $lines[0]['level']);
        $this->assertSame(['sessionId' => $session->public_id, 'code' => 'credentialNotAccepted', 'reason' => 'credentialUnknown'], ApiTestCase::withoutTags($lines[0]['context']));
    }

    public function test_one_way_is_sent_never_both_and_never_neither(): void
    {
        $session = $this->aClass();
        $registration = $this->registered($session);
        $this->travelTo($session->starts_at);
        [, $as] = $this->signedIn([Permission::EventsSessionSubmitAttendance, Permission::EventsAttendanceEdit, Permission::EventsCheckInDelete, Permission::EventsCheckInEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::EventsCheckInCreate, Permission::EventsRegistrationSearchView, Permission::EventsRosterView, Permission::EventsSessionView, Permission::EventsCheckInSignatureRequestCreate]);
        $path = '/api/v1/sessions/'.$session->public_id.'/checkIns';

        $this->callOperation('POST', $path, ['late' => false], $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->callOperation('POST', $path, ['registrationId' => $registration->public_id, 'credential' => 'a code'], $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->callOperation('POST', $path, ['credential' => 'a code', 'late' => true], $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
    }

    public function test_nothing_of_what_was_scanned_is_in_any_table_log_line_or_answer(): void
    {
        // The six refusals before the last scan reach the failure number, so the last is held.
        $this->settings->set(RateLimitSettings::failuresPerMinute(RateLimitClass::CheckIn), 6);
        $session = $this->sessionWithAgeLines([], $this->at(3));
        $other = $this->sessionWithAgeLines([], $this->at(5));
        $teacher = $this->teacherOf($session);
        $guest = $this->registrations->registered($session, $this->people->person(name: 'Sample Guest One'))->registrations[0];
        $elsewhere = $this->registrations->registered($other, $this->people->person(name: 'Sample Guest Two'))->registrations[0];
        $person = $this->member(null);
        $this->registered($session, $person);
        $stranger = $this->member(null);
        $this->travelTo($session->starts_at);
        [, $as] = $this->signedIn(person: $teacher);
        $pass = $this->passOf($guest);
        $phone = $this->phoneOf($person);
        $badge = $this->codeOf($phone, $person, 2);
        $replayed = $badge;
        $expired = $this->codeOf($phone, $person, 16);
        $notRegistered = $this->codeOf($this->phoneOf($stranger), $stranger);
        $otherSession = $this->passOf($elsewhere);
        $unknown = 'mhp_'.bin2hex(random_bytes(16));
        $paused = $this->codeOf($phone, $person, 1);

        $responses = [];
        $statuses = [];
        foreach ([$pass, $badge, $pass, $replayed, $expired, $notRegistered, $otherSession, $unknown, $paused] as $text) {
            $response = $this->callOperation('POST', '/api/v1/sessions/'.$session->public_id.'/checkIns', ['credential' => $text], [...$as, 'Idempotency-Key' => 'scan-'.$this->unknownId()->value]);
            $responses[] = (string) $response->getContent();
            $statuses[] = $response->getStatusCode().' '.($response->json('error.code') ?? '');
        }

        $this->assertSame(['201 ', '201 ', '409 alreadyCheckedIn', '422 credentialNotAccepted', '422 credentialNotAccepted', '422 notRegistered', '422 registrationNotValid', '422 credentialNotAccepted', '429 overLimit'], $statuses, 'Every answer the operation gives is searched.');
        $this->assertGreaterThan(0, DB::table('idempotency_keys')->where('operation_id', 'checkInRegistration')->count(), 'A kept row is searched too.');
        $this->assertSame(2, $this->stored(CheckIn::class)->whereIn('registration_id', $this->stored(Registration::class)->where('session_id', $session->id)->select('id'))->count());
        $logged = json_encode($this->log->entries(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        /** @var list<string> $tables */
        $tables = DB::table('information_schema.tables')->where('table_schema', DB::raw('current_schema()'))->where('table_type', 'BASE TABLE')->orderBy('table_name')->pluck('table_name')->all();
        $this->assertContains('audit_entries', $tables);
        $this->assertContains('idempotency_keys', $tables);
        foreach ([$pass, $badge, $expired, $notRegistered, $otherSession, $unknown, $paused] as $text) {
            $this->assertStringNotContainsString($text, $logged, 'No log line holds it.');
            foreach ($responses as $response) {
                $this->assertStringNotContainsString($text, $response, 'No answer holds it.');
            }
            foreach ($tables as $table) {
                $this->assertFalse(TableText::anyHolds([$table], $text), "Nothing in {$table} holds it.");
            }
        }
    }

    /**
     * A person with a sign-in who teaches a class.
     *
     * @param  Session  $session  The class.
     */
    private function teacherOf(Session $session): Person
    {
        $teacher = $this->people->withSignIn();
        $this->teach($session, [$teacher]);

        return $teacher;
    }

    /**
     * A phone enrolled for a person's badge, through the badges part's own service. A phone is set up
     * before the class it is shown at, so where the test has moved its clock ahead to the session's day it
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
        return $this->app->make(SessionPasses::class)->issue($registration)->text();
    }

    /**
     * Scan a code at a class, as a caller.
     *
     * @param  Session  $session  The class.
     * @param  string  $code  What was scanned.
     * @param  array<string, string>  $as  The caller's headers.
     * @param  array<string, mixed>  $more  Any other fields of the body.
     * @return TestResponse<Response>
     */
    private function scan(Session $session, string $code, array $as, array $more = []): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/sessions/'.$session->public_id.'/checkIns', ['credential' => $code, ...$more], $as);
    }
}
