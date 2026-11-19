<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\Certifications\ClassCertifications;
use App\Contracts\SignIn\SignInSessions;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Enums\EventGround\RegistrationState;
use App\Enums\IdentityChecks\IdentityDocumentType;
use App\Enums\SignIn\SignInFactor;
use App\Http\Requests\Registrations\RecordRegistrationIdentityCheckRequest;
use App\Http\Requests\Registrations\SetRegistrationCompletionRequest;
use App\Http\Requests\Registrations\SetRegistrationOrientationPhotoRequest;
use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationHolding;
use App\Models\Events\Event;
use App\Models\Files\StoredFile;
use App\Models\IdentityChecks\IdentityCheck;
use App\Models\People\Person;
use App\Models\People\PersonOrientationPhoto;
use App\Models\Registrations\Registration;
use App\Services\Audit\MigrationWindow;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Certifications\Certifications;
use App\Services\IdentityChecks\IdentityChecks;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\People\PersonOrientationPhotos;
use App\Services\People\PersonPhotos;
use App\Support\Certifications\CertificationChange;
use App\Support\Files\FileRefused;
use App\Support\IntegrationKeys\MadeKey;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Once;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\FakeActorContext;
use Tests\Support\Files\LocalStorageInTest;

/**
 * The ID check step of a class's roster (docs/design.md CERT-15, MEM-18, EVT-10, EVT-11, MEM-13, SEC-10).
 * Where a certification the class's course grants requires an ID check, each row of the roster says
 * whether the person's check is still needed, when their latest was made and whether they have an
 * orientation photo, and nothing more; the class's own answer says its roster has the step. Only a check of
 * a government ID answers it. A mark is refused naming the certification that requires the check until the
 * check is on record, whatever the mark names, and a person who holds it already is asked nothing.
 * Attendance is not submitted while a person marked completed has no check, and the class's own grant asks
 * it too. An instructor of the class, or an admin who holds the permission of its own through a role,
 * records the check and sets the orientation photo at the roster, an instructor only where the person has
 * none; an admin who only takes attendance, an instructor of another class, an admin not given the person,
 * a person with no live second factor, a personal token and a key do neither, nor does anyone for a
 * registration of a class with no such step, and a bad body tells a caller not given the person nothing.
 * The photo keeps every rule of the person's own operation, and a roster of thirty costs the statements of
 * a roster of three.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class RosterIdentityCheckTest extends AttendanceTestCase
{
    use LocalStorageInTest;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->useLocalStorageRoot();
        $this->placeLocalStorage();
    }

    public function test_a_mark_is_refused_until_the_check_is_recorded_at_the_roster_and_submission_then_grants_it(): void
    {
        [$event, $required] = $this->orientation();
        $teacher = $this->member(null);
        $this->teach($event, [$teacher]);
        $person = $this->member(null);
        $registration = $this->registered($event, $person);
        [$meeting] = $this->meetings($event);
        $this->travelTo($meeting->starts_at);
        $as = $this->live($teacher);
        $this->checkIn($event, $registration, $meeting, $as)->assertStatus(201);

        $refused = $this->mark($registration, $as)->assertStatus(422)->assertJsonPath('error.code', 'identityCheckNeeded');

        $this->assertSame([['id' => $required->public_id, 'name' => $required->name]], $refused->json('error.certifications'));
        $this->assertSame(['needed' => true, 'checkedAt' => null, 'hasOrientationPhoto' => false], $this->rowOf($event, $registration, $as)['identityCheck']);
        $this->callOperation('GET', '/api/v1/events/'.$event->public_id, headers: $as)->assertStatus(200)->assertJsonPath('asksIdentityCheck', true);
        [, $member] = $this->signedIn(person: $this->member(null));
        $this->assertArrayNotHasKey('asksIdentityCheck', (array) $this->callOperation('GET', '/api/v1/events/'.$event->public_id, headers: $member)->json());

        $recorded = $this->record($registration, $as)->assertStatus(201);

        $this->assertSame(['needed', 'checkedAt', 'hasOrientationPhoto'], array_keys((array) $recorded->json()), 'The answer is the step and nothing more.');
        $this->assertFalse($recorded->json('needed'));
        $check = $this->stored(IdentityCheck::class)->where('person_id', $person->id)->sole();
        $this->assertSame([IdentityDocumentType::Passport, $teacher->id], [$check->document_type, $check->checked_by_person_id]);
        $row = $this->rowOf($event, $registration, $as);
        $this->assertSame(['needed', 'checkedAt', 'hasOrientationPhoto'], array_keys($row['identityCheck']), 'The row says no more of the check: not its type and not who checked.');
        $this->assertSame([false, $recorded->json('checkedAt')], [$row['identityCheck']['needed'], $row['identityCheck']['checkedAt']]);
        $this->mark($registration, $as)->assertStatus(200)->assertJsonPath('identityCheck.needed', false);
        $this->travelTo($meeting->ends_at->addMinute());
        $this->callOperation('POST', '/api/v1/events/'.$event->public_id.'/attendanceSubmission', headers: $this->live($teacher))->assertStatus(200);
        $this->assertSame(1, $this->stored(CertificationHolding::class)->where('person_id', $person->id)->where('certification_id', $required->id)->count(), 'Submission grants it.');
    }

    public function test_a_class_whose_course_grants_one_that_requires_it_completes_nobody_unchecked_whatever_the_mark_names(): void
    {
        [$event, $required] = $this->orientation();
        $plain = $this->certificationOf($this->courseOf($event));
        $registration = $this->registered($event);
        [$meeting] = $this->meetings($event);
        $this->travelTo($meeting->starts_at);
        [, $as] = $this->signedIn([Permission::EventsAttendanceTake, Permission::MembersIdentityCheckRecord, Permission::MembersPersonView]);
        $this->checkIn($event, $registration, $meeting, $as)->assertStatus(201);

        foreach (['the one that asks nothing' => [$plain->public_id], 'nothing' => [], 'all' => null] as $which => $earned) {
            $refused = $this->mark($registration, $as, $earned)->assertStatus(422)->assertJsonPath('error.code', 'identityCheckNeeded');
            $this->assertSame([$required->public_id], array_column((array) $refused->json('error.certifications'), 'id'), "A mark naming {$which} is refused, naming only the one that requires the check.");
        }
        $this->assertNull($this->stored(Registration::class)->whereKey($registration->id)->sole()->completed_at, 'Completed means checked.');
        $this->record($registration, $as)->assertStatus(201);
        $this->mark($registration, $as, [])->assertStatus(200);
    }

    public function test_a_person_who_holds_it_already_is_asked_nothing(): void
    {
        [$event, $required] = $this->orientation();
        $person = $this->member(null);
        $this->assertInstanceOf(CertificationHolding::class, DB::transaction(fn (): mixed => $this->app->make(CertificationHoldings::class)->grantFromImport($person, $required, now()->subYear()->format('Y-m-d')) ? $this->stored(CertificationHolding::class)->where('person_id', $person->id)->sole() : null));
        $registration = $this->registered($event, $person);
        [$meeting] = $this->meetings($event);
        $this->travelTo($meeting->starts_at);
        [, $as] = $this->signedIn([Permission::EventsAttendanceTake, Permission::MembersPersonView]);
        $this->checkIn($event, $registration, $meeting, $as)->assertStatus(201);

        $this->mark($registration, $as)->assertStatus(200)->assertJsonPath('identityCheck', ['needed' => false, 'checkedAt' => null, 'hasOrientationPhoto' => false]);
    }

    public function test_a_class_whose_course_grants_none_that_requires_it_has_no_step(): void
    {
        $event = $this->aClass();
        $this->certificationOf($this->courseOf($event));
        $teacher = $this->member(null);
        $this->teach($event, [$teacher]);
        $registration = $this->registered($event);
        [$meeting] = $this->meetings($event);
        $this->travelTo($meeting->starts_at);
        $as = $this->live($teacher);
        $this->checkIn($event, $registration, $meeting, $as)->assertStatus(201);

        $this->assertNull($this->rowOf($event, $registration, $as)['identityCheck']);
        $this->callOperation('GET', '/api/v1/events/'.$event->public_id, headers: $as)->assertStatus(200)->assertJsonPath('asksIdentityCheck', false);
        $this->mark($registration, $as)->assertStatus(200);
        $unknown = $this->callOperation('POST', '/api/v1/eventRegistrations/'.$this->unknownId()->value.'/identityCheck', ['documentType' => 'passport'], [...$as, 'Idempotency-Key' => 'id-'.$this->unknownId()->value])->assertStatus(404);
        $this->assertSame($unknown->getContent(), $this->record($registration, $as)->assertStatus(404)->getContent());
        $this->photo($registration, $as)->assertStatus(404);
        $this->assertSame(0, $this->stored(IdentityCheck::class)->where('person_id', $registration->person_id)->count());
    }

    public function test_who_records_the_check_and_a_repeat_records_one(): void
    {
        [$event] = $this->orientation();
        $sibling = $this->aClass(days: 5, courseId: $this->courseOf($event)->public_id);
        $teacher = $this->people->withSignIn();
        $this->teach($event, [$teacher]);
        $other = $this->people->withSignIn();
        $this->teach($sibling, [$other]);
        $registration = $this->registered($event);
        [, $admin] = $this->signedIn([Permission::MembersIdentityCheckRecord, Permission::MembersPersonView]);
        [, $taker] = $this->signedIn([Permission::EventsAttendanceTake, Permission::EventsRosterView, Permission::MembersPersonView]);
        [, $blind] = $this->signedIn([Permission::EventsAttendanceTake]);
        $maker = $this->people->person();
        $this->give($maker, [Permission::SystemIntegrationKeyManage, Permission::MembersPersonView]);
        $key = DB::transaction(fn (): MadeKey => $this->app->make(IntegrationKeyService::class)->make('Roster key '.$this->unknownId()->value, [Permission::EventsAttendanceTake, Permission::MembersPersonView], null, null, $maker->publicId()));
        [, $personal] = $this->signedIn(scope: TokenScope::PersonalToken, person: $teacher);
        $count = fn (): int => $this->stored(IdentityCheck::class)->where('person_id', $registration->person_id)->count();
        $unknown = $this->callOperation('POST', '/api/v1/eventRegistrations/'.$this->unknownId()->value.'/identityCheck', ['documentType' => 'passport'], [...$admin, 'Idempotency-Key' => 'id-'.$this->unknownId()->value])->assertStatus(404);

        foreach (['an instructor of another class of the course' => $this->live($other), 'an admin not given the person' => $blind, 'an admin who only takes attendance' => $taker] as $who => $as) {
            $this->assertSame($unknown->getContent(), $this->record($registration, $as)->assertStatus(404)->getContent(), "{$who} is answered as for an id that names nothing.");
        }
        $this->record($registration, $this->callers->signedIn($teacher, secondFactor: false)['headers'])->assertStatus(403)->assertJsonPath('error.code', 'secondFactorNeeded');
        $this->assertNotSame(201, $this->record($registration, $personal)->status(), 'A personal token carries no relationship.');
        $this->assertSame(403, $this->record($registration, ['MH-Integration-Key' => $key->text->text()])->status(), 'A key holds no relationship.');
        $this->assertSame(0, $count());
        $headers = [...$this->live($teacher), 'Idempotency-Key' => 'id-'.$this->unknownId()->value];
        $first = $this->callOperation('POST', '/api/v1/eventRegistrations/'.$registration->public_id.'/identityCheck', ['documentType' => 'passport'], $headers)->assertStatus(201);
        $this->assertSame($first->getContent(), $this->callOperation('POST', '/api/v1/eventRegistrations/'.$registration->public_id.'/identityCheck', ['documentType' => 'passport'], $headers)->assertStatus(201)->getContent());
        $this->assertSame(1, $count(), 'A repeat with the same key records one.');
        $this->record($registration, $admin)->assertStatus(201);
        $this->assertSame(2, $count(), 'An admin who holds the permission through a role records another, as a person may have several.');
    }

    public function test_the_orientation_photo_is_kept_at_the_roster_by_the_rules_of_the_persons_own(): void
    {
        [$event] = $this->orientation();
        $teacher = $this->member(null);
        $this->teach($event, [$teacher]);
        $person = $this->member(null);
        $registration = $this->registered($event, $person);
        $own = $this->registered($event, $teacher);
        $as = $this->live($teacher);

        $this->photo($registration, $as)->assertStatus(204);
        $first = $this->app->make(PersonOrientationPhotos::class)->fileOf($person);
        $this->assertNotNull($first);
        $this->assertSame($teacher->id, $this->stored(PersonOrientationPhoto::class)->where('person_id', $person->id)->sole()->taken_by_person_id, 'Who took it is kept.');
        $exists = $this->photo($registration, $as, self::png(3, 3))->assertStatus(409)->assertJsonPath('error.code', 'orientationPhotoExists');
        $this->assertStringContainsString('has an orientation photo already', (string) $exists->json('error.message'));
        $this->assertSame($first->public_id, $this->app->make(PersonOrientationPhotos::class)->fileOf($person)?->public_id, 'An instructor sets one only where there is none.');
        [$replacer, $admin] = $this->signedIn([Permission::MembersOrientationPhotoSet, Permission::MembersPersonView]);
        // The clock stands still in a test: the admin's replacement comes a minute after the instructor's photo.
        $this->travelTo(CarbonImmutable::now()->addMinute());
        $this->photo($registration, $admin, self::png(3, 3))->assertStatus(204);
        $this->assertSame($replacer->id, $this->stored(PersonOrientationPhoto::class)->where('person_id', $person->id)->sole()->taken_by_person_id, 'A replacement keeps who took it in place of the one before.');

        $this->assertNotSame($first->public_id, $this->app->make(PersonOrientationPhotos::class)->fileOf($person)?->public_id, 'An admin who holds it through a role keeps the new one in place of the one before.');
        $this->assertSame(1, $this->stored(PersonOrientationPhoto::class)->where('person_id', $person->id)->count());
        $this->callOperationWithBody('PUT', '/api/v1/eventRegistrations/'.$registration->public_id.'/orientationPhoto', 'not a picture', 'image/png', $as)->assertStatus(422)->assertJsonPath('error.code', 'fileRefused');
        $this->photo($own, $as)->assertStatus(422)->assertJsonPath('error.code', 'ownRecord');
        $this->assertSame(0, $this->stored(PersonOrientationPhoto::class)->where('person_id', $teacher->id)->count());
        $entries = DB::table('audit_entries')->where('operation_id', 'setRegistrationOrientationPhoto')->where('record_type', 'personOrientationPhoto')->pluck('actor_person_id')->all();
        $this->assertGreaterThanOrEqual(2, count($entries), 'Each keeping is audited.');
        $this->assertContains($teacher->public_id, $entries, 'As the instructor who kept it.');
    }

    public function test_who_sets_the_orientation_photo_at_the_roster(): void
    {
        [$event] = $this->orientation();
        $teacher = $this->people->withSignIn();
        $this->teach($event, [$teacher]);
        $registration = $this->registered($event);
        $person = $this->stored(Person::class)->whereKey($registration->person_id)->sole();
        [, $taker] = $this->signedIn([Permission::EventsAttendanceTake, Permission::EventsRosterView, Permission::MembersPersonView]);
        [, $blind] = $this->signedIn([Permission::MembersOrientationPhotoSet]);
        [, $personal] = $this->signedIn(scope: TokenScope::PersonalToken, person: $teacher);
        $maker = $this->people->person();
        $this->give($maker, [Permission::SystemIntegrationKeyManage, Permission::EventsAttendanceTake, Permission::MembersPersonView]);
        $key = DB::transaction(fn (): MadeKey => $this->app->make(IntegrationKeyService::class)->make('Photo key '.$this->unknownId()->value, [Permission::EventsAttendanceTake, Permission::MembersPersonView], null, null, $maker->publicId()));
        $unknown = $this->callOperationWithBody('PUT', '/api/v1/eventRegistrations/'.$this->unknownId()->value.'/orientationPhoto', self::png(2, 2), 'image/png', $this->live($teacher))->assertStatus(404);

        foreach (['an admin who only takes attendance' => $taker, 'an admin not given the person' => $blind] as $who => $as) {
            $this->assertSame($unknown->getContent(), $this->photo($registration, $as)->assertStatus(404)->getContent(), "{$who} is answered as for an id that names nothing.");
        }
        $this->photo($registration, $personal)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->photo($registration, ['MH-Integration-Key' => $key->text->text()])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->photo($registration, $this->callers->signedIn($teacher, secondFactor: false)['headers'])->assertStatus(403)->assertJsonPath('error.code', 'secondFactorNeeded');
        $this->assertNull($this->app->make(PersonOrientationPhotos::class)->fileOf($person));
        [, $admin] = $this->signedIn([Permission::MembersOrientationPhotoSet, Permission::MembersPersonView]);
        $this->photo($registration, $admin)->assertStatus(204);
        $this->assertNotNull($this->app->make(PersonOrientationPhotos::class)->fileOf($person), 'An admin who holds it through a role sets it.');
    }

    public function test_a_check_of_an_address_alone_leaves_the_check_needed(): void
    {
        [$event] = $this->orientation();
        $teacher = $this->member(null);
        $this->teach($event, [$teacher]);
        $registration = $this->registered($event);
        [$meeting] = $this->meetings($event);
        $this->travelTo($meeting->starts_at);
        $as = $this->live($teacher);
        $this->checkIn($event, $registration, $meeting, $as)->assertStatus(201);

        $this->record($registration, $as, IdentityDocumentType::ProofOfAddress)->assertStatus(201)->assertJsonPath('needed', true)->assertJsonPath('checkedAt', null);

        $this->assertSame(['needed' => true, 'checkedAt' => null, 'hasOrientationPhoto' => false], $this->rowOf($event, $registration, $as)['identityCheck']);
        $this->mark($registration, $as)->assertStatus(422)->assertJsonPath('error.code', 'identityCheckNeeded');
        $this->record($registration, $as, IdentityDocumentType::IdCard)->assertStatus(201)->assertJsonPath('needed', false);
        $this->mark($registration, $as)->assertStatus(200);
    }

    public function test_attendance_is_not_submitted_while_a_person_marked_completed_has_no_check(): void
    {
        $event = $this->aClass();
        $certification = $this->certificationOf($this->courseOf($event));
        $teacher = $this->member(null);
        $this->teach($event, [$teacher]);
        $person = $this->member(null);
        $registration = $this->registered($event, $person);
        [$meeting] = $this->meetings($event);
        $this->travelTo($meeting->starts_at);
        $as = $this->live($teacher);
        $this->checkIn($event, $registration, $meeting, $as)->assertStatus(201);
        $this->mark($registration, $as)->assertStatus(200);
        $this->assertInstanceOf(Certification::class, $this->app->make(Certifications::class)->change($certification, new CertificationChange(requiresIdCheck: true)));
        $this->travelTo($meeting->ends_at->addMinute());
        [, $blind] = $this->signedIn([Permission::EventsAttendanceTake]);

        $refused = $this->submit($event, $this->live($teacher))->assertStatus(422)->assertJsonPath('error.code', 'identityCheckNeeded');

        $this->assertSame([['id' => $registration->public_id, 'person' => ['id' => $person->public_id, 'name' => $person->display_name]]], $refused->json('error.registrations'));
        $this->assertNull($this->submit($event, $blind)->assertStatus(422)->json('error.registrations'), 'A person the caller is not given is not named.');
        $this->assertNull($this->stored(Event::class)->whereKey($event->id)->sole()->attendance_submitted_at, 'Nothing is submitted.');
        $this->record($registration, $this->live($teacher))->assertStatus(201);
        $this->submit($event, $this->live($teacher))->assertStatus(200);
        $this->assertSame(1, $this->stored(CertificationHolding::class)->where('person_id', $person->id)->where('certification_id', $certification->id)->count(), 'Submission grants it.');
    }

    public function test_the_class_path_grants_nothing_without_the_check(): void
    {
        [$event, $required] = $this->orientation();
        $person = $this->member(null);
        $by = $this->member(null);
        $grants = $this->app->make(ClassCertifications::class);

        $refused = DB::transaction(fn (): true|Refusal => $grants->grantForClass($person, $required->id, $event->id, $by));

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(RefusalCode::IdentityCheckNeeded, $refused->code);
        $this->assertSame(0, $this->stored(CertificationHolding::class)->where('person_id', $person->id)->count());
        $this->app->make(IdentityChecks::class)->record($person, IdentityDocumentType::Passport, $by);
        $this->assertTrue(DB::transaction(fn (): true|Refusal => $grants->grantForClass($person, $required->id, $event->id, $by)));
    }

    public function test_a_bad_body_from_a_caller_not_given_the_person_is_answered_as_for_an_id_that_names_nothing(): void
    {
        [$event] = $this->orientation();
        $registration = $this->registered($event);
        [, $blind] = $this->signedIn([Permission::EventsAttendanceTake, Permission::MembersOrientationPhotoSet]);
        $calls = [
            'the ID check' => fn (string $id): TestResponse => $this->callOperation('POST', '/api/v1/eventRegistrations/'.$id.'/identityCheck', ['documentType' => 'nope'], [...$blind, 'Idempotency-Key' => 'id-'.$this->unknownId()->value]),
            'the mark' => fn (string $id): TestResponse => $this->callOperation('PUT', '/api/v1/eventRegistrations/'.$id.'/completion', ['certificationIds' => 'nope'], $blind),
            'the photo' => fn (string $id): TestResponse => $this->callOperationWithBody('PUT', '/api/v1/eventRegistrations/'.$id.'/orientationPhoto', '', 'image/png', $blind),
        ];

        foreach ($calls as $which => $call) {
            $unknown = $call($this->unknownId()->value)->assertStatus(404);
            $this->assertSame($unknown->getContent(), $call($registration->public_id)->assertStatus(404)->getContent(), "{$which} tells nobody that the registration exists.");
        }
    }

    public function test_on_a_persons_own_page_a_caller_whose_role_does_not_give_it_is_told_the_permission_is_missing(): void
    {
        [$event] = $this->orientation();
        $teacher = $this->member(null);
        $this->teach($event, [$teacher]);
        $registration = $this->registered($event);
        $personId = $this->stored(Person::class)->whereKey($registration->person_id)->sole()->public_id;
        [, $events] = $this->signedIn([Permission::EventsAttendanceTake, Permission::EventsRosterView, Permission::MembersPersonView]);
        $callers = ['a role that gives neither' => $events, 'an instructor of the class' => $this->live($teacher)];
        $calls = [
            Permission::MembersIdentityCheckRecord->value => fn (string $id, array $as): TestResponse => $this->callOperation('POST', '/api/v1/people/'.$id.'/identityChecks', ['documentType' => IdentityDocumentType::Passport->value], [...$as, 'Idempotency-Key' => 'id-'.$this->unknownId()->value]),
            Permission::MembersOrientationPhotoSet->value => fn (string $id, array $as): TestResponse => $this->callOperationWithBody('PUT', '/api/v1/people/'.$id.'/orientationPhoto', self::png(2, 2), 'image/png', $as),
        ];

        foreach ($callers as $who => $as) {
            foreach ($calls as $permission => $call) {
                $real = $call($personId, $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', $permission);
                $this->assertSame($real->getContent(), $call($this->unknownId()->value, $as)->assertStatus(403)->getContent(), "{$who}, {$permission}: refused ahead of the path.");
            }
        }
    }

    public function test_the_step_says_whether_the_person_has_an_orientation_photo(): void
    {
        [$event] = $this->orientation();
        $teacher = $this->member(null);
        $this->teach($event, [$teacher]);
        $registration = $this->registered($event);
        $person = $this->stored(Person::class)->whereKey($registration->person_id)->sole();
        $as = $this->live($teacher);
        $this->givenPhoto($person);

        $this->assertFalse($this->rowOf($event, $registration, $as)['identityCheck']['hasOrientationPhoto'], 'A photo the person gave is not an orientation photo.');
        $this->assertTrue($this->rowOf($event, $registration, $as)['hasPhoto']);
        $this->photo($registration, $as)->assertStatus(204);

        $this->assertTrue($this->rowOf($event, $registration, $as)['identityCheck']['hasOrientationPhoto']);
        $this->record($registration, $as)->assertStatus(201)->assertJsonPath('hasOrientationPhoto', true);
    }

    public function test_neither_step_is_taken_for_the_callers_own_registration_or_one_the_roster_does_not_hold(): void
    {
        [$event] = $this->orientation($this->ground->membersCourse($this->money(3000), 10)->id);
        $teacher = $this->member(null);
        $this->teach($event, [$teacher]);
        [$admin] = $this->signedIn([Permission::EventsRegistrationManage]);
        $own = $this->registrations->byAdmin($event, $teacher, $admin);
        $unpaid = $this->registrations->byAdmin($event, $this->member(null), $admin, withoutCharge: false);
        $canceled = $this->registrations->byAdmin($event, $this->member(null), $admin);
        $this->registrations->canceled($canceled, $admin);
        $this->assertSame([RegistrationState::Confirmed, RegistrationState::AwaitingPayment, RegistrationState::Canceled], [$own->state(), $unpaid->state(), $this->stored(Registration::class)->whereKey($canceled->id)->sole()->state()]);
        $as = $this->live($teacher);

        $this->record($own, $as)->assertStatus(422)->assertJsonPath('error.code', 'ownRecord');
        $unknown = $this->callOperation('POST', '/api/v1/eventRegistrations/'.$this->unknownId()->value.'/identityCheck', ['documentType' => 'passport'], [...$as, 'Idempotency-Key' => 'id-'.$this->unknownId()->value])->assertStatus(404);
        foreach (['awaiting payment' => $unpaid, 'canceled' => $canceled] as $which => $registration) {
            $this->assertSame($unknown->getContent(), $this->record($registration, $as)->assertStatus(404)->getContent(), "A registration {$which} is answered as one that is not there.");
            $this->photo($registration, $as)->assertStatus(404);
            $this->assertSame(0, $this->stored(IdentityCheck::class)->where('person_id', $registration->person_id)->count());
        }
        $this->assertSame(0, $this->stored(IdentityCheck::class)->where('person_id', $teacher->id)->count());
    }

    #[Group('slow')]
    public function test_a_roster_of_thirty_costs_the_statements_of_a_roster_of_three(): void
    {
        $costs = [];
        foreach ([3, 30] as $size) {
            [$event] = $this->orientation($this->ground->membersCourse($this->money(0), 40)->id);
            $teacher = $this->people->withSignIn();
            $this->teach($event, [$teacher]);
            $checker = $this->people->person();
            foreach (range(1, $size) as $index) {
                $registration = $this->registered($event);
                if ($index % 2 === 0) {
                    $this->app->make(IdentityChecks::class)->record($this->stored(Person::class)->whereKey($registration->person_id)->sole(), IdentityDocumentType::IdCard, $checker);
                } else {
                    $this->orientationPhotoOf($this->stored(Person::class)->whereKey($registration->person_id)->sole());
                }
            }
            $as = $this->live($teacher);
            $path = '/api/v1/events/'.$event->public_id.'/registrations?limit=50';
            $this->callOperation('GET', $path, headers: $as)->assertStatus(200)->assertJsonCount($size, 'items');
            DB::flushQueryLog();
            DB::enableQueryLog();
            try {
                $read = $this->callOperation('GET', $path, headers: $as)->assertStatus(200);
                $costs[] = count(DB::getQueryLog());
                $this->assertSame(intdiv($size + 1, 2), count(array_filter(array_column(array_column((array) $read->json('items'), 'identityCheck'), 'hasOrientationPhoto'))), 'Each person with an orientation photo is told.');
            } finally {
                DB::disableQueryLog();
                DB::flushQueryLog();
            }
        }

        $this->assertSame($costs[0], $costs[1]);
    }

    public function test_while_the_column_is_pending_the_roster_has_no_step_and_a_mark_is_made_as_before(): void
    {
        [$event] = $this->orientation();
        $registration = $this->registered($event);
        [$meeting] = $this->meetings($event);
        $this->travelTo($meeting->starts_at);
        [, $as] = $this->signedIn([Permission::EventsAttendanceTake, Permission::EventsRegistrationViewAll, Permission::MembersPersonView]);
        $this->checkIn($event, $registration, $meeting, $as)->assertStatus(201);

        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                DB::statement('ALTER TABLE certifications DROP COLUMN requires_id_check');
            });

            $this->assertNull($this->rowOf($event, $registration, $as)['identityCheck']);
            $this->mark($registration, $as)->assertStatus(200);
        } finally {
            DB::rollBack();
        }
    }

    /**
     * Call an operation, forgetting this test's form requests after it.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path.
     * @param  ?array<string, mixed>  $body  The JSON body; null for none.
     * @param  array<string, string>  $headers  The headers.
     * @return TestResponse<Response>
     */
    #[\Override]
    protected function callOperation(string $method, string $uri, ?array $body = null, array $headers = []): TestResponse
    {
        $response = parent::callOperation($method, $uri, $body, $headers);
        $this->forgetRequests();

        return $response;
    }

    /**
     * Call an operation with a body of bytes, as the base does, forgetting this test's form requests after it.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path.
     * @param  string  $body  The body.
     * @param  string  $contentType  What it is said to be.
     * @param  array<string, string>  $headers  The headers.
     * @return TestResponse<Response>
     */
    #[\Override]
    protected function callOperationWithBody(string $method, string $uri, string $body, string $contentType, array $headers = []): TestResponse
    {
        Once::flush();
        $response = parent::callOperationWithBody($method, $uri, $body, $contentType, $headers);
        $this->forgetRequests();
        $this->actors->actAs(FakeActorContext::person());

        return $response;
    }

    /**
     * Forget the form requests of the operations this test calls.
     */
    private function forgetRequests(): void
    {
        foreach ([RecordRegistrationIdentityCheckRequest::class, SetRegistrationOrientationPhotoRequest::class, SetRegistrationCompletionRequest::class] as $formRequest) {
            $this->app->forgetInstance($formRequest);
        }
    }

    /**
     * A class of a new course that grants a certification requiring an ID check.
     *
     * @param  ?string  $courseId  The id of its course; a new one of ten seats when null.
     * @return array{0: Event, 1: Certification}
     */
    private function orientation(?string $courseId = null): array
    {
        $event = $this->aClass(courseId: $courseId);
        $certifications = $this->app->make(Certifications::class);
        $made = $certifications->change($this->certificationOf($this->courseOf($event)), new CertificationChange(requiresIdCheck: true));
        $this->assertInstanceOf(Certification::class, $made);

        return [$event, $made];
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
     * Mark a registration completed.
     *
     * @param  Registration  $registration  The registration.
     * @param  array<string, string>  $as  The caller's headers.
     * @param  ?list<string>  $certificationIds  What was earned; null for all.
     * @return TestResponse<Response>
     */
    private function mark(Registration $registration, array $as, ?array $certificationIds = null): TestResponse
    {
        return $this->callOperation('PUT', '/api/v1/eventRegistrations/'.$registration->public_id.'/completion', $certificationIds === null ? [] : ['certificationIds' => $certificationIds], $as);
    }

    /**
     * Record a registration's ID check at the roster, under a key of its own.
     *
     * @param  Registration  $registration  The registration.
     * @param  array<string, string>  $as  The caller's headers.
     * @param  IdentityDocumentType  $type  The type of document.
     * @return TestResponse<Response>
     */
    private function record(Registration $registration, array $as, IdentityDocumentType $type = IdentityDocumentType::Passport): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/eventRegistrations/'.$registration->public_id.'/identityCheck', ['documentType' => $type->value], [...$as, 'Idempotency-Key' => 'id-'.$this->unknownId()->value]);
    }

    /**
     * Submit a class's attendance, under a key of its own.
     *
     * @param  Event  $event  The class.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    private function submit(Event $event, array $as): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/events/'.$event->public_id.'/attendanceSubmission', headers: [...$as, 'Idempotency-Key' => 'submit-'.$this->unknownId()->value]);
    }

    /**
     * Keep a person's orientation photo through the service.
     *
     * @param  Person  $person  The person.
     */
    private function orientationPhotoOf(Person $person): void
    {
        $this->keptPicture(fn (\SplFileObject $file): StoredFile|FileRefused|Refusal => $this->app->make(PersonOrientationPhotos::class)->put($person, $file));
    }

    /**
     * Keep the photo a person gives through the service.
     *
     * @param  Person  $person  The person.
     */
    private function givenPhoto(Person $person): void
    {
        $this->keptPicture(fn (\SplFileObject $file): StoredFile|FileRefused|Refusal => $this->app->make(PersonPhotos::class)->put($person, $file));
    }

    /**
     * Keep a small PNG picture.
     *
     * @param  \Closure(\SplFileObject): (StoredFile|FileRefused|Refusal)  $keep  How it is kept.
     */
    private function keptPicture(\Closure $keep): void
    {
        $file = new \SplTempFileObject;
        $file->fwrite(self::png(2, 2));
        $file->rewind();
        $this->assertInstanceOf(StoredFile::class, DB::transaction(static fn (): StoredFile|FileRefused|Refusal => $keep($file)));
    }

    /**
     * Keep a registration's orientation photo at the roster.
     *
     * @param  Registration  $registration  The registration.
     * @param  array<string, string>  $as  The caller's headers.
     * @param  ?string  $picture  The bytes; a small PNG when null.
     * @return TestResponse<Response>
     */
    private function photo(Registration $registration, array $as, ?string $picture = null): TestResponse
    {
        return $this->callOperationWithBody('PUT', '/api/v1/eventRegistrations/'.$registration->public_id.'/orientationPhoto', $picture ?? self::png(2, 2), 'image/png', $as);
    }

    /**
     * A registration's row of its roster, as the caller reads it.
     *
     * @param  Event  $event  The class.
     * @param  Registration  $registration  The registration.
     * @param  array<string, string>  $as  The caller's headers.
     * @return array<string, mixed>
     */
    private function rowOf(Event $event, Registration $registration, array $as): array
    {
        foreach ((array) $this->callOperation('GET', '/api/v1/events/'.$event->public_id.'/registrations', headers: $as)->assertStatus(200)->json('items') as $item) {
            if (is_array($item) && ($item['id'] ?? null) === $registration->public_id) {
                return $item;
            }
        }
        $this->fail('The registration is on the roster.');
    }

    /**
     * A small PNG picture.
     *
     * @param  int  $width  Its width in pixels.
     * @param  int  $height  Its height in pixels.
     */
    private static function png(int $width, int $height): string
    {
        $chunk = static fn (string $type, string $data): string => pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));

        return "\x89PNG\r\n\x1A\n".$chunk('IHDR', pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0)).$chunk('IDAT', (string) gzcompress(str_repeat("\0".str_repeat("\xFF\x80\x00", $width), $height))).$chunk('IEND', '');
    }
}
