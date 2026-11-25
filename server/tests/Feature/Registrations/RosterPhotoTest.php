<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\SignIn\SignInSessions;
use App\Enums\Catalogue\Permission;
use App\Enums\Events\EventRegistration;
use App\Enums\SignIn\SignInFactor;
use App\Models\Courses\Course;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Models\Files\StoredFile;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Models\Registrations\Registration;
use App\Services\Courses\CourseInstructors;
use App\Services\Events\EventBook;
use App\Services\Events\EventInstructors;
use App\Services\People\PersonPhotos;
use App\Services\People\PersonPrivatePhotos;
use App\Services\Permissions\RoleGrantService;
use App\Services\Registrations\AttendanceSubmissions;
use App\Support\ActedBy;
use App\Support\Files\FileRefused;
use App\Support\Permissions\StartingRoles;
use App\Support\Refusal;
use Database\Fixtures\EventFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Files\LocalStorageInTest;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * The photos a class's roster and its page are given (docs/design.md POR-12, MEM-13, EVT-11, PRM-15,
 * SEC-10). The roster's photo of a person is their private photo, or where there is none the one they
 * gave, given to an admin who reads the roster and to an instructor of that class, only for a
 * registration confirmed, and the list says of each row whether it is given. It is the one way an
 * instructor is given a person's photo, and only while their second factor is live and never with a
 * personal token, and gives them nothing else of the event: not its purchases, its waiting list or its
 * access records, which the events role reads. An instructor of another class of the same course, one taken off the class, another
 * member, an adult of the person's household and a guardian are refused exactly as for an id that names
 * nobody, and a visitor is refused, and so is an instructor once their right over the class has ended. A
 * caller who does not teach the class is given only a person whose name they may see, and each read of an
 * private photo is recorded. A class's page says of each person named on it whether they gave a
 * photo, and gives it, never their private photo, to every caller who may read the class whole.
 */
final class RosterPhotoTest extends RegistrationsTestCase
{
    use LocalStorageInTest;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->useLocalStorageRoot();
        $this->placeLocalStorage();
    }

    public function test_an_admin_who_reads_the_roster_is_given_the_private_photo_or_else_the_one_given_and_the_list_says_which(): void
    {
        [$event] = $this->twoClasses();
        [$admin, $as] = $this->signedIn([Permission::EventsEventPurchaseView, Permission::EventsEventRegistrationView, Permission::EventsEventWaitlistEntryView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::EventsEventRosterView]);
        [$both, $givenOnly, $none, $unpaid] = [$this->people->person(), $this->people->person(), $this->people->person(), $this->people->person()];
        $privatePhoto = $this->privatePhoto($both);
        $this->givenPhoto($both);
        $given = $this->givenPhoto($givenOnly);
        $this->privatePhoto($unpaid);
        $rows = [];
        foreach ([$both, $givenOnly, $none] as $person) {
            $rows[$person->id] = $this->registrations->byAdmin($event, $person, $admin);
        }
        $rows[$unpaid->id] = $this->registrations->byAdmin($event, $unpaid, $admin, withoutCharge: false);

        $this->assertSame($privatePhoto, $this->photoOf($rows[$both->id], $as)->assertStatus(200)->streamedContent());
        $this->assertSame($given, $this->photoOf($rows[$givenOnly->id], $as)->assertStatus(200)->streamedContent());
        $this->photoOf($rows[$none->id], $as)->assertStatus(404);
        $this->photoOf($rows[$unpaid->id], $as)->assertStatus(404);
        $listed = [];
        foreach ((array) $this->callOperation('GET', '/api/v1/events/'.$event->public_id.'/registrations', headers: $as)->assertStatus(200)->json('items') as $item) {
            $listed[$item['id']] = $item['hasPhoto'];
        }
        $this->assertSame([true, true, false, false], [$listed[$rows[$both->id]->public_id], $listed[$rows[$givenOnly->id]->public_id], $listed[$rows[$none->id]->public_id], $listed[$rows[$unpaid->id]->public_id]]);
    }

    public function test_an_instructor_of_the_class_is_given_it_for_a_registration_confirmed_and_for_none_canceled_or_waiting_to_be_paid(): void
    {
        [$event] = $this->twoClasses();
        [$admin] = $this->signedIn([Permission::EventsEventPurchaseDelete, Permission::EventsEventRegistrationCreate, Permission::EventsEventRegistrationCancel]);
        $teacher = $this->people->withSignIn();
        $this->teach($event, [$teacher]);
        $as = $this->live($teacher);
        [$confirmed, $unpaid, $canceled] = [$this->people->person(), $this->people->person(), $this->people->person()];
        $picture = $this->privatePhoto($confirmed);
        $this->privatePhoto($unpaid);
        $this->privatePhoto($canceled);
        $ofConfirmed = $this->registrations->byAdmin($event, $confirmed, $admin);
        $ofUnpaid = $this->registrations->byAdmin($event, $unpaid, $admin, withoutCharge: false);
        $ofCanceled = $this->registrations->byAdmin($event, $canceled, $admin);
        $this->registrations->canceled($ofCanceled, $admin);

        $this->assertSame($picture, $this->photoOf($ofConfirmed, $as)->assertStatus(200)->streamedContent());
        // The instructor reaches the registrations of their own class, so one with no photo for them is not found;
        // an id of none they do not reach, holding no key for every registration, and it is refused.
        $this->callOperation('GET', '/api/v1/eventRegistrations/'.$this->unknownId()->value.'/photo', headers: $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        foreach (['waiting to be paid' => $ofUnpaid, 'canceled' => $ofCanceled] as $which => $registration) {
            $this->photoOf($registration, $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        }
        foreach (['privatePhoto', 'photo'] as $tail) {
            // The person's own reads give it to the instructor of a class the person is registered for, their student.
            $this->callOperation('GET', '/api/v1/people/'.$confirmed->public_id.'/'.$tail, headers: $as)->assertStatus($tail === 'privatePhoto' ? 200 : 404);
        }
    }

    public function test_an_instructor_of_another_class_one_taken_off_another_member_a_household_adult_and_a_guardian_are_not_given_it(): void
    {
        [$event, $sibling] = $this->twoClasses();
        [$admin] = $this->signedIn([Permission::EventsEventPurchaseDelete, Permission::EventsEventRegistrationCreate, Permission::EventsEventRegistrationCancel]);
        ['adult' => $adult, 'payer' => $payer] = $this->fixture->family();
        ['guardian' => $guardian, 'minor' => $minor] = $this->people->guardianAndMinor(16);
        $this->privatePhoto($adult);
        $this->privatePhoto($minor);
        $ofAdult = $this->registrations->byAdmin($event, $adult, $admin);
        $ofMinor = $this->registrations->byAdmin($event, $minor, $admin);
        $other = $this->people->withSignIn();
        $this->teach($sibling, [$other]);
        $leaving = $this->people->withSignIn();
        $this->teach($event, [$leaving]);
        $asLeaving = $this->live($leaving);
        $this->photoOf($ofAdult, $asLeaving)->assertStatus(200);
        $this->teach($event, [$this->people->person()]);

        $callers = [
            'an instructor of another class of the course' => [$this->live($other), $ofAdult],
            'an instructor taken off the class' => [$asLeaving, $ofAdult],
            'another member' => [$this->live($this->people->withSignIn()), $ofAdult],
            'the payer of the household' => [$this->live($payer), $ofAdult],
            'a guardian' => [$this->live($guardian), $ofMinor],
        ];
        foreach ($callers as $who => [$as, $registration]) {
            $unknown = $this->callOperation('GET', '/api/v1/eventRegistrations/'.$this->unknownId()->value.'/photo', headers: $as)->assertStatus(403);
            $refused = $this->photoOf($registration, $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
            $this->assertSame(array_diff_key((array) $unknown->json('error'), ['requestId' => true]), array_diff_key((array) $refused->json('error'), ['requestId' => true]), "{$who} is refused exactly as for an id that names nobody.");
        }
        $this->photoOf($ofAdult, [])->assertStatus(401);
    }

    public function test_an_instructor_reads_the_photo_but_not_the_purchases_waiting_list_or_access_records_which_the_events_role_reads(): void
    {
        [$event] = $this->twoClasses();
        [$admin] = $this->signedIn([Permission::EventsEventPurchaseDelete, Permission::EventsEventRegistrationCreate, Permission::EventsEventRegistrationCancel]);
        $teacher = $this->people->withSignIn();
        $this->teach($event, [$teacher]);
        $asTeacher = $this->live($teacher);
        $person = $this->people->person();
        $picture = $this->privatePhoto($person);
        $registration = $this->registrations->byAdmin($event, $person, $admin);
        $eventsAdmin = $this->people->withSignIn();
        $asEventsAdmin = $this->live($eventsAdmin);
        $role = $this->stored(Role::class)->where('starting_key', StartingRoles::keyOf(StartingRoles::EVENTS))->sole();
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->give($eventsAdmin, $role, null, ActedBy::system()));
        $asMember = $this->live($this->people->withSignIn());
        $lists = ['purchases', 'waitlistEntries', 'accessRecords'];

        $this->assertSame($picture, $this->photoOf($registration, $asTeacher)->assertStatus(200)->streamedContent());
        $this->assertSame($picture, $this->photoOf($registration, $asEventsAdmin)->assertStatus(200)->streamedContent());
        foreach ($lists as $list) {
            $path = '/api/v1/events/'.$event->public_id.'/'.$list;
            $asMemberAnswer = $this->callOperation('GET', $path, headers: $asMember);
            $this->assertSame([403, 'permissionMissing'], [$asMemberAnswer->status(), $asMemberAnswer->json('error.code')], $list);
            $asTeacherAnswer = $this->callOperation('GET', $path, headers: $asTeacher);
            $this->assertSame([$asMemberAnswer->status(), $asMemberAnswer->json('error.code'), $asMemberAnswer->json('error.permission')], [$asTeacherAnswer->status(), $asTeacherAnswer->json('error.code'), $asTeacherAnswer->json('error.permission')], "An instructor is answered for {$list} as any member is.");
            $this->callOperation('GET', $path, headers: $asEventsAdmin)->assertStatus(200);
        }
    }

    public function test_an_instructor_is_given_it_only_with_a_live_second_factor_and_never_with_a_personal_token(): void
    {
        [$event] = $this->twoClasses();
        [$admin] = $this->signedIn([Permission::EventsEventPurchaseDelete, Permission::EventsEventRegistrationCreate, Permission::EventsEventRegistrationCancel]);
        $teacher = $this->people->withSignIn();
        $this->teach($event, [$teacher]);
        $person = $this->people->person();
        $this->privatePhoto($person);
        $registration = $this->registrations->byAdmin($event, $person, $admin);

        $this->photoOf($registration, $this->callers->signedIn($teacher, secondFactor: false)['headers'])->assertStatus(403)->assertJsonPath('error.code', 'secondFactorNeeded');
        [, $personal] = $this->signedInWithPersonalToken(person: $teacher);
        $this->assertNotSame(200, $this->photoOf($registration, $personal)->status());
        $this->photoOf($registration, $this->live($teacher))->assertStatus(200);
    }

    public function test_a_class_page_gives_each_instructors_own_photo_to_whoever_reads_it_whole_and_never_the_private_photo(): void
    {
        [$event] = $this->twoClasses();
        $givingTeacher = $this->people->person();
        $orientedTeacher = $this->people->person();
        $notTeaching = $this->people->person();
        $given = $this->givenPhoto($givingTeacher);
        $this->privatePhoto($givingTeacher);
        $this->privatePhoto($orientedTeacher);
        $this->givenPhoto($notTeaching);
        $this->teach($event, [$givingTeacher, $orientedTeacher]);
        $forMembers = $this->membersClass(price: 0);
        $this->teach($forMembers, [$givingTeacher]);
        [, $asMember] = $this->signedIn(person: $this->member());

        $instructors = [];
        foreach ((array) $this->callOperation('GET', '/api/v1/events/'.$event->public_id)->assertStatus(200)->json('instructors') as $instructor) {
            $instructors[$instructor['id']] = $instructor['hasPhoto'];
        }
        $this->assertSame([true, false], [$instructors[$givingTeacher->public_id], $instructors[$orientedTeacher->public_id]], 'Whether each gave a photo; the private photo counts for nothing here.');
        $this->assertSame($given, $this->instructorPhoto($event, $givingTeacher, [])->assertStatus(200)->streamedContent(), 'A visitor is given it.');
        $this->instructorPhoto($event, $orientedTeacher, [])->assertStatus(404);
        $this->instructorPhoto($event, $notTeaching, [])->assertStatus(404);
        $this->instructorPhoto($forMembers, $givingTeacher, [])->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->assertSame($given, $this->instructorPhoto($forMembers, $givingTeacher, $asMember)->assertStatus(200)->streamedContent(), 'A member reads a class for members whole.');
    }

    public function test_a_caller_who_does_not_teach_the_class_is_given_only_a_person_whose_name_they_may_see_and_each_read_of_an_private_photo_is_recorded(): void
    {
        [$event] = $this->twoClasses();
        [$admin] = $this->signedIn([Permission::EventsEventPurchaseDelete, Permission::EventsEventRegistrationCreate, Permission::EventsEventRegistrationCancel]);
        [$oriented, $giving] = [$this->people->person(), $this->people->person()];
        $this->privatePhoto($oriented);
        $this->givenPhoto($giving);
        $ofOriented = $this->registrations->byAdmin($event, $oriented, $admin);
        $ofGiving = $this->registrations->byAdmin($event, $giving, $admin);
        [, $blind] = $this->signedIn([Permission::EventsEventPurchaseView, Permission::EventsEventRegistrationView, Permission::EventsEventWaitlistEntryView, Permission::EventsEventRosterView]);
        [, $sees] = $this->signedIn([Permission::EventsEventPurchaseView, Permission::EventsEventRegistrationView, Permission::EventsEventWaitlistEntryView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::EventsEventRosterView]);
        $teacher = $this->people->withSignIn();
        $this->teach($event, [$teacher]);
        $reads = fn (Person $person): int => DB::table('audit_entries')->where('type', 'sensitiveRead')->where('record_public_id', $person->public_id)->where('operation_id', 'readEventRegistrationPhoto')->count();

        $unknown = $this->callOperation('GET', '/api/v1/eventRegistrations/'.$this->unknownId()->value.'/photo', headers: $blind)->assertStatus(403);
        $refused = $this->photoOf($ofOriented, $blind)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', Permission::MembersPersonView->value);
        $this->assertSame(array_diff_key((array) $unknown->json('error'), ['requestId' => true]), array_diff_key((array) $refused->json('error'), ['requestId' => true]), 'A person whose name the caller may not see is refused exactly as an id that names nobody.');
        $this->assertSame(0, $reads($oriented));
        $this->photoOf($ofOriented, $sees)->assertStatus(200);
        $this->assertSame(1, $reads($oriented), 'An admin\'s read of a private photo is recorded.');
        $this->photoOf($ofOriented, $this->live($teacher))->assertStatus(200);
        $this->assertSame(2, $reads($oriented), 'An instructor\'s read of it is recorded too.');
        $this->photoOf($ofGiving, $sees)->assertStatus(200);
        $this->assertSame(0, $reads($giving), 'The photo a person gave is no private photo.');
    }

    public function test_the_roster_photo_is_not_given_once_the_instructors_right_over_the_class_has_ended(): void
    {
        [$event] = $this->twoClasses();
        [$admin] = $this->signedIn([Permission::EventsEventPurchaseDelete, Permission::EventsEventRegistrationCreate, Permission::EventsEventRegistrationCancel]);
        $teacher = $this->people->withSignIn();
        $this->teach($event, [$teacher]);
        $person = $this->people->person();
        $this->privatePhoto($person);
        $registration = $this->registrations->byAdmin($event, $person, $admin);
        $meeting = $this->stored(EventMeeting::class)->where('event_id', $event->id)->sole();
        $this->travelTo($meeting->ends_at->addMinute());
        $this->photoOf($registration, $this->live($teacher))->assertStatus(200);

        $this->assertInstanceOf(Event::class, DB::transaction(fn (): Event|Refusal => $this->app->make(AttendanceSubmissions::class)->submit($event, ActedBy::person($teacher))));

        $this->photoOf($registration, $this->live($teacher))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
    }

    public function test_a_class_page_gives_the_photo_of_each_person_named_on_it_and_of_nobody_else(): void
    {
        [$submitted, $canceled] = $this->twoClasses();
        $named = $this->people->person();
        $given = $this->givenPhoto($named);
        $meetup = $this->events->event('A meetup', [$this->category], EventFixture::area($this->ground->area()), $this->at(4), ['registration' => EventRegistration::None]);
        $draft = $this->events->event('A draft', [$this->category], EventFixture::area($this->ground->area()), $this->at(5), publish: false);
        $private = $this->events->event('A private one', [$this->category], EventFixture::area($this->ground->area()), $this->at(6), ['private' => true], publish: false);
        foreach ([$meetup, $draft, $private] as $event) {
            $this->assertTrue($this->app->make(EventInstructors::class)->set($event, [$named]));
        }
        $this->teach($submitted, [$named]);
        $this->teach($canceled, [$named]);
        $this->assertInstanceOf(Event::class, $this->app->make(EventBook::class)->cancel($canceled, 'The room flooded.'));
        $this->travelTo($this->stored(EventMeeting::class)->where('event_id', $submitted->id)->sole()->ends_at->addMinute());
        $this->assertInstanceOf(Event::class, DB::transaction(fn (): Event|Refusal => $this->app->make(AttendanceSubmissions::class)->submit($submitted, ActedBy::person($named))));

        foreach (['an event nobody registers for here' => $meetup, 'a canceled class' => $canceled, 'a class over and submitted' => $submitted] as $which => $event) {
            $this->callOperation('GET', '/api/v1/events/'.$event->public_id)->assertStatus(200)->assertJsonPath('instructors.0.hasPhoto', true);
            $this->assertSame($given, $this->instructorPhoto($event, $named, [])->assertStatus(200)->streamedContent(), "The page of {$which} and its photo agree.");
        }
        $this->instructorPhoto($draft, $named, [])->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->instructorPhoto($private, $named, [])->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->assertTrue($this->app->make(EventInstructors::class)->set($meetup, []));
        $this->instructorPhoto($meetup, $named, [])->assertStatus(404);
    }

    public function test_an_admin_and_a_key_that_read_every_event_fetch_the_photo_of_who_teaches_a_draft_and_a_member_is_refused_as_before(): void
    {
        $named = $this->people->person();
        $given = $this->givenPhoto($named);
        $draft = $this->events->event('A draft', [$this->category], EventFixture::area($this->ground->area()), $this->at(5), publish: false);
        $this->assertTrue($this->app->make(EventInstructors::class)->set($draft, [$named]));
        [, $reader] = $this->signedIn([Permission::EventsEventView, Permission::EventsEventPublisherView]);
        $key = KeysAlone::headers(KeysAlone::make($this->app, $this->people, [Permission::EventsEventView, Permission::EventsEventPublisherView]));
        [, $member] = $this->signedIn(person: $this->stored(Person::class)->whereKey($this->fixture->inGoodStanding()->person_id)->firstOrFail());

        foreach (['an admin' => $reader, 'a key' => $key] as $who => $headers) {
            $this->assertSame($given, $this->instructorPhoto($draft, $named, $headers)->assertStatus(200)->streamedContent(), $who);
        }
        $notNamed = $this->instructorPhoto($draft, $this->people->person(), $member)->assertStatus(404);
        $refused = $this->instructorPhoto($draft, $named, $member)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->assertSame(array_diff_key((array) $notNamed->json('error'), ['requestId' => true]), array_diff_key((array) $refused->json('error'), ['requestId' => true]), 'A member is answered in the same words as for a person not named on it.');
    }

    /**
     * Two classes of one course, open to everyone, a week apart.
     *
     * @return array{0: Event, 1: Event}
     */
    private function twoClasses(): array
    {
        $course = $this->ground->twoPriceCourse($this->money(3000), $this->money(4500), $this->money(0));
        $area = $this->ground->area();

        return [
            $this->events->twoPriceClass($area, $this->category, $course, $this->at(10)),
            $this->events->twoPriceClass($area, $this->category, $course, $this->at(17)),
        ];
    }

    /**
     * Set who teaches a class, as the events part sets it, each put on the class's course's list first.
     *
     * @param  Event  $event  The class.
     * @param  list<Person>  $people  Who teaches it.
     */
    private function teach(Event $event, array $people): void
    {
        $course = $this->stored(Course::class)->whereKey($event->course_id)->firstOrFail();
        foreach ($people as $person) {
            $this->assertTrue($this->app->make(CourseInstructors::class)->add(null, $course, $person));
        }
        $this->assertTrue($this->app->make(EventInstructors::class)->set($event, $people));
    }

    /**
     * A person signed in with a second factor just proven, so the relationship `instructor` holds.
     *
     * @param  Person  $person  The person.
     * @return array<string, string> The header that names them.
     */
    private function live(Person $person): array
    {
        $made = $this->callers->signedIn($person);
        $this->app->make(SignInSessions::class)->prove($made['session'], SignInFactor::AuthenticatorCode);

        return $made['headers'];
    }

    /**
     * Read the roster's photo of a registration.
     *
     * @param  Registration  $registration  The registration.
     * @param  array<string, string>  $headers  The caller's.
     * @return TestResponse<Response>
     */
    private function photoOf(Registration $registration, array $headers): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/eventRegistrations/'.$registration->public_id.'/photo', headers: $headers);
    }

    /**
     * Read the photo of an instructor of an event.
     *
     * @param  Event  $event  The event.
     * @param  Person  $person  The instructor.
     * @param  array<string, string>  $headers  The caller's; none for a visitor.
     * @return TestResponse<Response>
     */
    private function instructorPhoto(Event $event, Person $person, array $headers): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/events/'.$event->public_id.'/instructors/'.$person->public_id.'/photo', headers: $headers);
    }

    /**
     * Keep a private photo for a person through the service.
     *
     * @param  Person  $person  The person.
     * @return string Its bytes.
     */
    private function privatePhoto(Person $person): string
    {
        return $this->kept(fn (\SplFileObject $file): StoredFile|FileRefused|Refusal => $this->app->make(PersonPrivatePhotos::class)->put($person, $file));
    }

    /**
     * Keep the photo a person gives through the service.
     *
     * @param  Person  $person  The person.
     * @return string Its bytes.
     */
    private function givenPhoto(Person $person): string
    {
        return $this->kept(fn (\SplFileObject $file): StoredFile|FileRefused|Refusal => $this->app->make(PersonPhotos::class)->put($person, $file));
    }

    /**
     * Keep a small PNG picture of bytes of its own.
     *
     * @param  \Closure(\SplFileObject): (StoredFile|FileRefused|Refusal)  $keep  How it is kept.
     * @return string Its bytes.
     */
    private function kept(\Closure $keep): string
    {
        $chunk = static fn (string $type, string $data): string => pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
        $bytes = "\x89PNG\r\n\x1A\n".$chunk('IHDR', pack('NNCCCCC', 2, 2, 8, 2, 0, 0, 0)).$chunk('IDAT', (string) gzcompress(str_repeat("\0".str_repeat("\xFF\x80\x00", 2), 2))).$chunk('IEND', '').random_bytes(600);
        $file = new \SplTempFileObject;
        $file->fwrite($bytes);
        $file->rewind();
        $this->assertInstanceOf(StoredFile::class, DB::transaction(static fn (): StoredFile|FileRefused|Refusal => $keep($file)));

        return $bytes;
    }
}
