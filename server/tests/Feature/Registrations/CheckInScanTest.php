<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Models\Badges\BadgeEnrollment;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Models\Registrations\EventCheckIn;
use App\Models\Registrations\Registration;
use App\Services\Badges\BadgeEnrollments;
use App\Services\Events\EventDays;
use App\Services\Registrations\ClassPasses;
use App\Support\RateLimits\RateLimitSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Badges\PhoneKey;
use Tests\Support\MemoryLogger;
use Tests\Support\TableText;

/**
 * Checking a person in by the code they show (docs/design.md EVT-9, POR-12, EVT-33, ACC-5, ACC-25,
 * SEC-10), each answer of the teacher card's table with a real badge code, signed as a phone signs one,
 * and a real class pass: a person registered is checked in and the check-in keeps the type scanned; a
 * second code of the same person answers that they are checked in; a canceled registration and a pass of
 * another class are not valid and say which; a person not registered and a code not taken name nobody; a
 * class the caller does not teach is refused before the code is used; codes that belong to nobody are
 * capped for the caller while a person's code is still answered; and nothing of what was scanned is in any
 * table, log line or answer.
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
            ->assertJsonPath('person.name', $person->name)->assertJsonPath('late', false);
        $this->assertNotNull($made->json('checkedInAt'));
        $this->assertSame(1, $this->hooksOf('registration.checkedIn', $registration->public_id));
        $again = $this->scan($event, $this->codeOf($phone, $person, 1), $meeting->public_id, $as)->assertStatus(409);
        $again->assertJsonPath('error.code', 'alreadyCheckedIn')->assertJsonPath('error.checkIn.id', $made->json('id'))->assertJsonPath('error.checkIn.person.name', $person->name);
        $this->assertNotNull($again->json('error.checkIn.checkedInAt'), 'The time they were checked in shows.');
        $this->scan($event, $code, $meeting->public_id, $as)->assertStatus(422)->assertJsonPath('error.code', 'credentialNotAccepted')->assertJsonPath('error.reason', 'badgeReplayed');
        $this->assertSame(1, $this->stored(EventCheckIn::class)->where('event_registration_id', $registration->id)->count());
        $this->checkIn($event, $tapped, $meeting, $as)->assertStatus(201)->assertJsonPath('credentialType', null);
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
        $this->travelTo($meeting->starts_at);
        [, $as] = $this->signedIn(person: $teacher);
        $phone = $this->phoneOf($stranger);

        $answers = [
            $this->scan($event, $this->codeOf($phone, $stranger), $meeting->public_id, $as)->assertStatus(422)->assertJsonPath('error.code', 'notRegistered')->assertJsonPath('error.seatFree', true),
            $this->scan($event, 'not a code at all', $meeting->public_id, $as)->assertStatus(422)->assertJsonPath('error.code', 'credentialNotAccepted')->assertJsonPath('error.reason', 'credentialUnknown'),
            $this->scan($event, $this->codeOf($phone, $stranger, 16), $meeting->public_id, $as)->assertStatus(422)->assertJsonPath('error.code', 'credentialNotAccepted')->assertJsonPath('error.reason', 'badgeExpired'),
        ];

        foreach ($answers as $answer) {
            $body = (string) $answer->getContent();
            $this->assertStringNotContainsString($stranger->name, $body, 'The answer names nobody.');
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
        [, $admin] = $this->signedIn([Permission::EventsAttendanceTake, Permission::MembersPersonView]);
        $phone = $this->phoneOf($person);
        $code = $this->codeOf($phone, $person);

        $refused = $this->scan($event, $code, $meeting->public_id, $theirs);

        $this->assertContains($refused->getStatusCode(), [403, 404], (string) $refused->getContent());
        $this->assertSame(0, DB::table('badge_enrollment_uses')->where('badge_enrollment_id', $phone['enrollment']->id)->count(), 'The code was not used.');
        $this->scan($event, $code, $meeting->public_id, $admin)->assertStatus(201)->assertJsonPath('credentialType', 'badge');
    }

    public function test_codes_that_belong_to_nobody_are_capped_for_the_caller_and_a_persons_code_is_still_answered(): void
    {
        $this->settings->set(RateLimitSettings::unknownCodesPerHour(RateLimitClass::CheckIn), 2);
        $event = $this->aClass();
        $teacher = $this->teacherOf($event);
        $person = $this->member(null);
        $this->registered($event, $person);
        [$meeting] = $this->meetings($event);
        $this->travelTo($meeting->starts_at);
        [, $as] = $this->signedIn(person: $teacher);

        $this->scan($event, 'guess one', $meeting->public_id, $as)->assertStatus(422)->assertJsonPath('error.code', 'credentialNotAccepted');
        $this->scan($event, 'guess two', $meeting->public_id, $as)->assertStatus(422)->assertJsonPath('error.code', 'credentialNotAccepted');
        $this->scan($event, 'guess three', $meeting->public_id, $as)->assertStatus(429)->assertJsonPath('error.code', 'overLimit');

        $this->scan($event, $this->codeOf($this->phoneOf($person), $person), $meeting->public_id, $as)->assertStatus(201);
        [, $another] = $this->signedIn([Permission::EventsAttendanceTake, Permission::MembersPersonView]);
        $this->scan($event, 'guess four', $meeting->public_id, $another)->assertStatus(422)->assertJsonPath('error.code', 'credentialNotAccepted');
    }

    public function test_one_way_is_sent_never_both_and_never_neither(): void
    {
        $event = $this->aClass();
        $registration = $this->registered($event);
        [$meeting] = $this->meetings($event);
        $this->travelTo($meeting->starts_at);
        [, $as] = $this->signedIn([Permission::EventsAttendanceTake, Permission::MembersPersonView]);
        $path = '/api/v1/events/'.$event->public_id.'/checkIns';

        $this->callOperation('POST', $path, ['meetingId' => $meeting->public_id], $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->callOperation('POST', $path, ['meetingId' => $meeting->public_id, 'eventRegistrationId' => $registration->public_id, 'credential' => 'a code'], $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->callOperation('POST', $path, ['meetingId' => $meeting->public_id, 'credential' => 'a code', 'late' => true], $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
    }

    public function test_nothing_of_what_was_scanned_is_in_any_table_log_line_or_answer(): void
    {
        $event = $this->eventWithAgeLines([], $this->at(3));
        $teacher = $this->teacherOf($event);
        $guest = $this->registrations->registered($event, $this->people->person(name: 'Sample Guest One'))->registrations[0];
        $person = $this->member(null);
        $this->registered($event, $person);
        [$meeting] = $this->meetings($event);
        $this->travelTo($meeting->starts_at);
        [, $as] = $this->signedIn(person: $teacher);
        $pass = $this->passOf($guest);
        $badge = $this->codeOf($this->phoneOf($person), $person);
        $unknown = 'mhp_'.bin2hex(random_bytes(16));

        $answers = [];
        foreach ([$pass, $badge, $unknown, $pass] as $text) {
            $answers[] = (string) $this->scan($event, $text, $meeting->public_id, $as)->getContent();
        }

        $this->assertSame(2, $this->stored(EventCheckIn::class)->whereIn('event_registration_id', $this->stored(Registration::class)->where('event_id', $event->id)->select('id'))->count());
        $logged = json_encode($this->log->entries(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        /** @var list<string> $tables */
        $tables = DB::table('information_schema.tables')->where('table_schema', DB::raw('current_schema()'))->where('table_type', 'BASE TABLE')->orderBy('table_name')->pluck('table_name')->all();
        $this->assertContains('audit_entries', $tables);
        $this->assertContains('idempotency_keys', $tables);
        foreach ([$pass, $badge, $unknown] as $text) {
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
     * A phone enrolled for a person's badge, through the badges part's own service.
     *
     * @param  Person  $person  Whose it is.
     * @return array{key: PhoneKey, enrollment: BadgeEnrollment}
     */
    private function phoneOf(Person $person): array
    {
        $key = PhoneKey::make();
        $enrollment = $this->app->make(BadgeEnrollments::class)->enroll($person, $key->publicKey(), 'Sample phone');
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
     * @return TestResponse<Response>
     */
    private function scan(Event $event, string $code, string $meetingId, array $as): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/events/'.$event->public_id.'/checkIns', ['credential' => $code, 'meetingId' => $meetingId], $as);
    }
}
