<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\Certifications\ClassCertifications;
use App\Contracts\SignIn\SignInSessions;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\IdentityChecks\IdentityDocumentType;
use App\Enums\Requirements\RequirementType;
use App\Enums\SignIn\SignInFactor;
use App\Http\Requests\Registrations\SetRegistrationCompletionRequest;
use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationGrant;
use App\Models\Certifications\CertificationHolding;
use App\Models\Events\Event;
use App\Models\IdentityChecks\IdentityCheck;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Certifications\Certifications;
use App\Services\IdentityChecks\IdentityChecks;
use App\Services\People\PersonPrivatePhotos;
use App\Support\ActedBy;
use App\Support\Certifications\CertificationChange;
use App\Support\Refusal;
use App\Support\Requirements\RequirementToSet;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Once;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;
use Tests\Support\FakeActorContext;
use Tests\Support\Files\LocalStorageInTest;

/**
 * A class whose course grants a certification with requirements (docs/design.md CERT-15, MEM-18, EVT-9, EVT-10,
 * EVT-11, MEM-13), here the ID check. Its roster has no ID check step: an ID check is recorded, and a private
 * photo kept, on the person's own page by an admin whose role gives it, and never by an instructor of the class,
 * their personal token, a key, an admin who only takes attendance, a guardian or the person themselves. The two
 * paths of the step that was are not found for every caller. A mark of completion is refused `requirementsNotMet`,
 * naming what is missing, until every requirement of the course's certifications is met, however and wherever it
 * was recorded, a mark after submission by an admin who manages events among it; attendance is not submitted
 * while a person marked completed lacks one, naming only the registrations the caller is given; a person who
 * holds the certification already is asked nothing, and a refresher class renews what is held whatever its list
 * asks. Who lacks a requirement is read in a fixed number of statements however many people are asked about.
 */
final class ClassRequirementsTest extends AttendanceTestCase
{
    use LocalStorageInTest;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->useLocalStorageRoot();
        $this->placeLocalStorage();
    }

    public function test_the_paths_of_the_roster_step_are_not_found_for_every_caller(): void
    {
        [$event] = $this->orientation();
        $teacher = $this->member(null);
        $this->teach($event, [$teacher]);
        $registration = $this->registered($event);
        [, $admin] = $this->signedIn([Permission::MembersIdentityCheckCreate, Permission::MembersPrivatePhotoEdit, Permission::EventsEventSubmitAttendance, Permission::EventsEventAttendanceEdit, Permission::EventsEventCheckInDelete, Permission::EventsEventCheckInEdit, Permission::EventsEventPurchaseView, Permission::EventsEventRegistrationView, Permission::EventsEventWaitlistEntryView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::EventsEventCheckInCreate, Permission::EventsEventRegistrationSearchView, Permission::EventsEventRosterView, Permission::EventsEventView, Permission::EventsCheckInSignatureRequestCreate]);

        foreach (['an instructor of the class' => $this->live($teacher), 'an admin who holds both' => $admin, 'nobody signed in' => []] as $who => $as) {
            $this->callOperationFromRead('POST', '/api/v1/eventRegistrations/'.$registration->public_id.'/identityCheck', ['documentType' => 'passport'], [...$as, 'Idempotency-Key' => 'id-'.$this->unknownId()->value])->assertStatus(404);
            $this->callOperationWithBody('PUT', '/api/v1/eventRegistrations/'.$registration->public_id.'/privatePhoto', self::png(), 'image/png', $as)->assertStatus(404);
            $this->assertSame(0, $this->stored(IdentityCheck::class)->where('person_id', $registration->person_id)->count(), "{$who} records nothing.");
        }
        $this->assertNull($this->app->make(PersonPrivatePhotos::class)->fileOf($this->personOf($registration)));
    }

    public function test_only_a_role_records_a_check_or_keeps_an_private_photo_for_a_person_on_a_roster(): void
    {
        [$event] = $this->orientation();
        $teacher = $this->member(null);
        $this->teach($event, [$teacher]);
        $registration = $this->registered($event);
        $person = $this->personOf($registration);
        [, $personal] = $this->signedInWithPersonalToken(person: $teacher);
        [, $taker] = $this->signedIn([Permission::EventsEventSubmitAttendance, Permission::EventsEventAttendanceEdit, Permission::EventsEventCheckInDelete, Permission::EventsEventCheckInEdit, Permission::EventsEventCheckInCreate, Permission::EventsEventRegistrationSearchView, Permission::EventsEventRosterView, Permission::EventsEventView, Permission::EventsCheckInSignatureRequestCreate]);
        ['guardian' => $guardian, 'minor' => $minor] = $this->people->guardianAndMinor();
        [, $asGuardian] = $this->signedIn(person: $guardian);
        [, $asPerson] = $this->signedIn(person: $person);
        $refused = [
            'an instructor of the class, second factor live' => [$this->live($teacher), $person],
            'their personal token' => [$personal, $person],
            'an admin who only takes attendance' => [$taker, $person],
            'a guardian of the person' => [$asGuardian, $minor],
            'the person themselves' => [$asPerson, $person],
        ];

        foreach ($refused as $who => [$as, $subject]) {
            $this->assertSame(403, $this->recordCheck($subject, $as)->status(), "{$who} records no check.");
            $this->assertSame(403, $this->keepPhoto($subject, $as)->status(), "{$who} keeps no private photo.");
        }
        foreach ([$person, $minor] as $subject) {
            $this->assertSame(0, $this->stored(IdentityCheck::class)->where('person_id', $subject->id)->count());
            $this->assertNull($this->app->make(PersonPrivatePhotos::class)->fileOf($subject));
        }
        [, $admin] = $this->signedIn([Permission::MembersIdentityCheckCreate, Permission::MembersPrivatePhotoEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $this->recordCheck($person, $admin)->assertStatus(201);
        $this->keepPhoto($person, $admin)->assertStatus(200);
        $this->assertSame(1, $this->stored(IdentityCheck::class)->where('person_id', $person->id)->count(), 'A role gives the check.');
        $this->assertNotNull($this->app->make(PersonPrivatePhotos::class)->fileOf($person), 'A role gives the photo.');
    }

    public function test_a_mark_is_refused_until_an_admin_records_the_check_and_the_roster_says_nothing_of_it(): void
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

        $refused = $this->mark($registration, $as)->assertStatus(422)->assertJsonPath('error.code', 'requirementsNotMet');

        $this->assertSame('You can\'t mark this person completed until they have: an ID check.', $refused->json('error.message'));
        $this->assertSame([['id' => $required->public_id, 'name' => $required->name, 'unmetRequirements' => [['type' => 'identityCheck', 'document' => null, 'accepts' => null]]]], ApiTestCase::withoutTags($refused->json('error.certifications')));
        $this->assertArrayNotHasKey('identityCheck', $this->rowOf($event, $registration, $as));
        $this->assertArrayNotHasKey('asksIdentityCheck', (array) $this->callOperation('GET', '/api/v1/events/'.$event->public_id, headers: $as)->assertStatus(200)->json());
        [, $admin] = $this->signedIn([Permission::MembersIdentityCheckCreate, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $this->recordCheck($person, $admin)->assertStatus(201);
        $this->mark($registration, $as)->assertStatus(200);
        $this->travelTo($meeting->ends_at->addMinute());
        $this->submit($event, $this->live($teacher))->assertStatus(200);
        $this->assertSame(1, $this->stored(CertificationHolding::class)->where('person_id', $person->id)->where('certification_id', $required->id)->count(), 'Submission grants it.');
    }

    public function test_a_mark_names_only_the_one_whose_requirements_are_not_met_whatever_it_names(): void
    {
        [$event, $required] = $this->orientation();
        $plain = $this->certificationOf($this->courseOf($event));
        $registration = $this->registered($event);
        [$meeting] = $this->meetings($event);
        $this->travelTo($meeting->starts_at);
        [, $as] = $this->signedIn([Permission::EventsEventSubmitAttendance, Permission::EventsEventAttendanceEdit, Permission::EventsEventCheckInDelete, Permission::EventsEventCheckInEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::EventsEventCheckInCreate, Permission::EventsEventRegistrationSearchView, Permission::EventsEventRosterView, Permission::EventsEventView, Permission::EventsCheckInSignatureRequestCreate]);
        $this->checkIn($event, $registration, $meeting, $as)->assertStatus(201);

        foreach (['the one that asks nothing' => [$plain->public_id], 'nothing' => [], 'all' => null] as $which => $earned) {
            $refused = $this->mark($registration, $as, $earned)->assertStatus(422)->assertJsonPath('error.code', 'requirementsNotMet');
            $this->assertSame([$required->public_id], array_column((array) $refused->json('error.certifications'), 'id'), "A mark naming {$which} is refused, naming only the one whose requirements are not met.");
        }
        $this->assertNull($this->stored(Registration::class)->whereKey($registration->id)->sole()->completed_at, 'Completed means every requirement met.');
    }

    public function test_a_check_recorded_earlier_at_a_class_still_counts_for_a_later_grant(): void
    {
        [$event, $required] = $this->orientation();
        $person = $this->member(null);
        $registration = $this->registered($event, $person);
        $checker = $this->member(null);
        $this->app->make(IdentityChecks::class)->record($person, IdentityDocumentType::Passport, ActedBy::person($checker));
        [$meeting] = $this->meetings($event);
        $this->travelTo($meeting->starts_at);
        $teacher = $this->member(null);
        $this->teach($event, [$teacher]);
        $as = $this->live($teacher);
        $this->checkIn($event, $registration, $meeting, $as)->assertStatus(201);

        $this->mark($registration, $as)->assertStatus(200);

        $this->travelTo($meeting->ends_at->addMinute());
        $this->submit($event, $this->live($teacher))->assertStatus(200);
        $this->assertSame(1, $this->stored(CertificationHolding::class)->where('person_id', $person->id)->where('certification_id', $required->id)->count());
    }

    public function test_a_person_who_holds_it_already_is_asked_nothing(): void
    {
        [$event, $required] = $this->orientation();
        $person = $this->member(null);
        $this->assertTrue(DB::transaction(fn (): bool|Refusal => $this->app->make(CertificationHoldings::class)->grantFromImport($person, $required, now()->subYear()->format('Y-m-d'))));
        $registration = $this->registered($event, $person);
        [$meeting] = $this->meetings($event);
        $this->travelTo($meeting->starts_at);
        [, $as] = $this->signedIn([Permission::EventsEventSubmitAttendance, Permission::EventsEventAttendanceEdit, Permission::EventsEventCheckInDelete, Permission::EventsEventCheckInEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::EventsEventCheckInCreate, Permission::EventsEventRegistrationSearchView, Permission::EventsEventRosterView, Permission::EventsEventView, Permission::EventsCheckInSignatureRequestCreate]);
        $this->checkIn($event, $registration, $meeting, $as)->assertStatus(201);

        $this->mark($registration, $as)->assertStatus(200);
    }

    public function test_attendance_is_not_submitted_while_a_person_marked_completed_lacks_a_requirement_naming_each(): void
    {
        $event = $this->aClass();
        $certification = $this->certificationOf($this->courseOf($event));
        $teacher = $this->member(null);
        $this->teach($event, [$teacher]);
        $people = [$this->member(null), $this->member(null)];
        $registrations = array_map(fn (Person $person): Registration => $this->registered($event, $person), $people);
        [$meeting] = $this->meetings($event);
        $this->travelTo($meeting->starts_at);
        $as = $this->live($teacher);
        foreach ($registrations as $registration) {
            $this->checkIn($event, $registration, $meeting, $as)->assertStatus(201);
            $this->mark($registration, $as)->assertStatus(200);
        }
        $this->assertInstanceOf(Certification::class, $this->app->make(Certifications::class)->change($certification, new CertificationChange(requirements: [new RequirementToSet(RequirementType::IdentityCheck)])));
        $this->travelTo($meeting->ends_at->addMinute());
        [, $blind] = $this->signedIn([Permission::EventsEventSubmitAttendance, Permission::EventsEventAttendanceEdit, Permission::EventsEventCheckInDelete, Permission::EventsEventCheckInEdit, Permission::EventsEventCheckInCreate, Permission::EventsEventRegistrationSearchView, Permission::EventsEventRosterView, Permission::EventsEventView, Permission::EventsCheckInSignatureRequestCreate]);

        $both = $this->submit($event, $this->live($teacher))->assertStatus(422)->assertJsonPath('error.code', 'requirementsNotMet');

        $this->assertSame('You can\'t submit attendance while people marked completed are missing what this class\'s certification requires. Clear the marks, or ask an admin.', $both->json('error.message'));
        $this->assertCount(2, (array) $both->json('error.registrations'));
        $this->assertCount(2, (array) $this->submit($event, $blind)->assertStatus(422)->json('error.registrations'), 'Each registration names its person to a caller who may submit attendance.');
        $checker = $this->member(null);
        $this->app->make(IdentityChecks::class)->record($people[0], IdentityDocumentType::Passport, ActedBy::person($checker));
        $one = $this->submit($event, $this->live($teacher))->assertStatus(422);
        $this->assertSame('You can\'t submit attendance while a person marked completed is missing what this class\'s certification requires. Clear the mark, or ask an admin.', $one->json('error.message'));
        $this->assertSame([['id' => $registrations[1]->public_id, 'person' => ['id' => $people[1]->public_id, 'name' => $people[1]->display_name]]], ApiTestCase::withoutTags($one->json('error.registrations')));
        $this->assertNull($this->stored(Event::class)->whereKey($event->id)->sole()->attendance_submitted_at, 'Nothing is submitted.');
        $this->app->make(IdentityChecks::class)->record($people[1], IdentityDocumentType::IdCard, ActedBy::person($checker));
        $this->submit($event, $this->live($teacher))->assertStatus(200);
        $this->assertSame(2, $this->stored(CertificationHolding::class)->where('certification_id', $certification->id)->count(), 'Submission grants it.');
    }

    public function test_the_class_path_grants_nothing_while_a_requirement_is_not_met(): void
    {
        [$event, $required] = $this->orientation();
        $person = $this->member(null);
        $by = $this->member(null);
        $grants = $this->app->make(ClassCertifications::class);

        $refused = DB::transaction(fn (): true|Refusal => $grants->grantForClass($person, $required->id, $event->id, ActedBy::person($by)));

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(RefusalCode::RequirementsNotMet, $refused->code);
        $this->app->make(IdentityChecks::class)->record($person, IdentityDocumentType::Passport, ActedBy::person($by));
        $this->assertTrue(DB::transaction(fn (): true|Refusal => $grants->grantForClass($person, $required->id, $event->id, ActedBy::person($by))));
    }

    public function test_who_lacks_a_requirement_is_read_in_a_fixed_number_of_statements(): void
    {
        [$event] = $this->orientation();
        $course = $this->courseOf($event);
        $checker = $this->member(null);
        $certifications = $this->app->make(ClassCertifications::class);
        $costs = [];
        foreach ([3, 30] as $size) {
            $keys = [];
            foreach (range(1, $size) as $index) {
                $person = $this->member(null);
                if ($index % 2 === 0) {
                    $this->app->make(IdentityChecks::class)->record($person, IdentityDocumentType::IdCard, ActedBy::person($checker));
                }
                $keys[] = $person->id;
            }
            DB::flushQueryLog();
            DB::enableQueryLog();
            try {
                $lacking = $certifications->lackingRequirements($course->id, $keys);
                $costs[] = count(DB::getQueryLog());
            } finally {
                DB::disableQueryLog();
                DB::flushQueryLog();
            }
            $this->assertSame(array_values(array_filter($keys, static fn (int $key): bool => array_search($key, $keys, true) % 2 === 0)), $lacking, 'Those without a check, in the order given.');
        }

        $this->assertSame($costs[0], $costs[1]);
    }

    public function test_a_mark_after_submission_is_checked_and_granted_once_met(): void
    {
        [$event, $required] = $this->orientation();
        $person = $this->member(null);
        $registration = $this->registered($event, $person);
        [$meeting] = $this->meetings($event);
        $this->travelTo($meeting->starts_at);
        [, $manager] = $this->signedIn([Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit, Permission::EventsEventSubmitAttendance, Permission::EventsEventAttendanceEdit, Permission::EventsEventCheckInDelete, Permission::EventsEventCheckInEdit, Permission::EventsEventPurchaseView, Permission::EventsEventRegistrationView, Permission::EventsEventWaitlistEntryView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::EventsEventCheckInCreate, Permission::EventsEventRegistrationSearchView, Permission::EventsEventRosterView, Permission::EventsEventView, Permission::EventsCheckInSignatureRequestCreate]);
        $this->checkIn($event, $registration, $meeting, $manager)->assertStatus(201);
        $this->travelTo($meeting->ends_at->addMinute());
        [, $manager] = $this->signedIn([Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit, Permission::EventsEventSubmitAttendance, Permission::EventsEventAttendanceEdit, Permission::EventsEventCheckInDelete, Permission::EventsEventCheckInEdit, Permission::EventsEventPurchaseView, Permission::EventsEventRegistrationView, Permission::EventsEventWaitlistEntryView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::EventsEventCheckInCreate, Permission::EventsEventRegistrationSearchView, Permission::EventsEventRosterView, Permission::EventsEventView, Permission::EventsCheckInSignatureRequestCreate]);
        $this->submit($event, $manager)->assertStatus(200);

        $this->mark($registration, $manager)->assertStatus(422)->assertJsonPath('error.code', 'requirementsNotMet');

        $this->assertSame(0, $this->stored(CertificationHolding::class)->where('person_id', $person->id)->count());
        $this->app->make(IdentityChecks::class)->record($person, IdentityDocumentType::Passport, ActedBy::person($this->member(null)));
        $this->mark($registration, $manager)->assertStatus(200);
        $this->assertSame(1, $this->stored(CertificationHolding::class)->where('person_id', $person->id)->where('certification_id', $required->id)->count(), 'The mark after submission grants it.');
    }

    public function test_a_refresher_class_renews_what_is_held_with_a_requirement_unmet(): void
    {
        $event = $this->aClass();
        $refreshed = $this->certificationOf($this->courseOf($event), refresher: true, validityDays: 30);
        $person = $this->member(null);
        $this->assertTrue(DB::transaction(fn (): bool|Refusal => $this->app->make(CertificationHoldings::class)->grantFromImport($person, $refreshed, now()->format('Y-m-d'))));
        $this->assertInstanceOf(Certification::class, $this->app->make(Certifications::class)->change($refreshed, new CertificationChange(requirements: [new RequirementToSet(RequirementType::IdentityCheck)])));
        $registration = $this->registered($event, $person);
        [$meeting] = $this->meetings($event);
        $this->travelTo($meeting->starts_at);
        [, $as] = $this->signedIn([Permission::EventsEventSubmitAttendance, Permission::EventsEventAttendanceEdit, Permission::EventsEventCheckInDelete, Permission::EventsEventCheckInEdit, Permission::EventsEventPurchaseView, Permission::EventsEventRegistrationView, Permission::EventsEventWaitlistEntryView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::EventsEventCheckInCreate, Permission::EventsEventRegistrationSearchView, Permission::EventsEventRosterView, Permission::EventsEventView, Permission::EventsCheckInSignatureRequestCreate]);
        $this->checkIn($event, $registration, $meeting, $as)->assertStatus(201);
        $this->mark($registration, $as)->assertStatus(200);
        $this->travelTo($meeting->ends_at->addMinute());
        [, $as] = $this->signedIn([Permission::EventsEventSubmitAttendance, Permission::EventsEventAttendanceEdit, Permission::EventsEventCheckInDelete, Permission::EventsEventCheckInEdit, Permission::EventsEventPurchaseView, Permission::EventsEventRegistrationView, Permission::EventsEventWaitlistEntryView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::EventsEventCheckInCreate, Permission::EventsEventRegistrationSearchView, Permission::EventsEventRosterView, Permission::EventsEventView, Permission::EventsCheckInSignatureRequestCreate]);

        $this->submit($event, $as)->assertStatus(200);

        $holding = $this->stored(CertificationHolding::class)->where('person_id', $person->id)->where('certification_id', $refreshed->id)->sole();
        $this->assertSame(2, $this->stored(CertificationGrant::class)->where('certification_holding_id', $holding->id)->count(), 'The refresher renews it, asking nothing.');
    }

    /**
     * Call an operation, forgetting the form request of a mark after it.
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
        $this->app->forgetInstance(SetRegistrationCompletionRequest::class);

        return $response;
    }

    /**
     * Call an operation with a body of bytes, as the base does, acting again as the tests' person after it.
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
        $this->actors->actAs(FakeActorContext::person());

        return $response;
    }

    /**
     * A class of a new course that grants a certification whose own list asks the ID check.
     *
     * @return array{0: Event, 1: Certification}
     */
    private function orientation(): array
    {
        $event = $this->aClass();
        $made = $this->app->make(Certifications::class)->change($this->certificationOf($this->courseOf($event)), new CertificationChange(requirements: [new RequirementToSet(RequirementType::IdentityCheck)]));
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
     * The person a registration names.
     *
     * @param  Registration  $registration  The registration.
     */
    private function personOf(Registration $registration): Person
    {
        return $this->stored(Person::class)->whereKey($registration->person_id)->sole();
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
        return $this->callOperationFromRead('PUT', '/api/v1/eventRegistrations/'.$registration->public_id.'/completion', $certificationIds === null ? [] : ['certificationIds' => $certificationIds], $as);
    }

    /**
     * Record a person's ID check on their own page, under a key of its own.
     *
     * @param  Person  $person  The person.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    private function recordCheck(Person $person, array $as): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/people/'.$person->public_id.'/identityChecks', ['documentType' => IdentityDocumentType::Passport->value], [...$as, 'Idempotency-Key' => 'id-'.$this->unknownId()->value]);
    }

    /**
     * Keep a person's private photo on their own page.
     *
     * @param  Person  $person  The person.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    private function keepPhoto(Person $person, array $as): TestResponse
    {
        return $this->callOperationWithBody('PUT', '/api/v1/people/'.$person->public_id.'/privatePhoto', self::png(), 'image/png', $this->withTagOf('/api/v1/people/'.$person->public_id, $as));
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
        return $this->callOperationFromRead('POST', '/api/v1/events/'.$event->public_id.'/submitAttendance', headers: [...$as, 'Idempotency-Key' => 'submit-'.$this->unknownId()->value]);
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
     * A small PNG picture of two by two pixels.
     */
    private static function png(): string
    {
        $chunk = static fn (string $type, string $data): string => pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));

        return "\x89PNG\r\n\x1A\n".$chunk('IHDR', pack('NNCCCCC', 2, 2, 8, 2, 0, 0, 0)).$chunk('IDAT', (string) gzcompress(str_repeat("\0".str_repeat("\xFF\x80\x00", 2), 2))).$chunk('IEND', '');
    }
}
