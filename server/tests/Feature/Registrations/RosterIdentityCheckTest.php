<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\SignIn\SignInSessions;
use App\Enums\Catalogue\Permission;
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
use App\Support\Certifications\CertificationChange;
use App\Support\IntegrationKeys\MadeKey;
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
 * whether the person's check is still needed and when their latest was made, and nothing more of it; the
 * class's own answer says its roster has the step. A mark that would say the person earned such a
 * certification is refused naming it until the check is on record, a course that grants two asks it only
 * of the one, and a person who holds it already is asked nothing. An instructor of the class, or an admin
 * who takes attendance, records the check and keeps the orientation photo at the roster; an instructor of
 * another class, an admin not given the person, a person with no live second factor, a personal token and
 * a key are not, nor is a registration of a class with no such step. The photo keeps every rule of the
 * person's own operation, and a roster of thirty costs the statements of a roster of three.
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
        $this->assertSame(['needed' => true, 'checkedAt' => null], $this->rowOf($event, $registration, $as)['identityCheck']);
        $this->callOperation('GET', '/api/v1/events/'.$event->public_id, headers: $as)->assertStatus(200)->assertJsonPath('asksIdentityCheck', true);
        [, $member] = $this->signedIn(person: $this->member(null));
        $this->assertArrayNotHasKey('asksIdentityCheck', (array) $this->callOperation('GET', '/api/v1/events/'.$event->public_id, headers: $member)->json());

        $recorded = $this->record($registration, $as)->assertStatus(201);

        $this->assertSame(['needed', 'checkedAt'], array_keys((array) $recorded->json()), 'The answer is the step and nothing more.');
        $this->assertFalse($recorded->json('needed'));
        $check = $this->stored(IdentityCheck::class)->where('person_id', $person->id)->sole();
        $this->assertSame([IdentityDocumentType::Passport, $teacher->id], [$check->document_type, $check->checked_by_person_id]);
        $row = $this->rowOf($event, $registration, $as);
        $this->assertSame(['needed', 'checkedAt'], array_keys($row['identityCheck']), 'The row says no more of the check: not its type and not who checked.');
        $this->assertSame([false, $recorded->json('checkedAt')], [$row['identityCheck']['needed'], $row['identityCheck']['checkedAt']]);
        $this->mark($registration, $as)->assertStatus(200)->assertJsonPath('identityCheck.needed', false);
        $this->travelTo($meeting->ends_at->addMinute());
        $this->callOperation('POST', '/api/v1/events/'.$event->public_id.'/attendanceSubmission', headers: $this->live($teacher))->assertStatus(200);
        $this->assertSame(1, $this->stored(CertificationHolding::class)->where('person_id', $person->id)->where('certification_id', $required->id)->count(), 'Submission grants it.');
    }

    public function test_a_course_that_grants_two_asks_the_check_only_of_the_one_that_requires_it(): void
    {
        [$event, $required] = $this->orientation();
        $plain = $this->certificationOf($this->courseOf($event));
        $registration = $this->registered($event);
        [$meeting] = $this->meetings($event);
        $this->travelTo($meeting->starts_at);
        [, $as] = $this->signedIn([Permission::EventsAttendanceTake, Permission::MembersPersonView]);
        $this->checkIn($event, $registration, $meeting, $as)->assertStatus(201);

        $this->mark($registration, $as, [$plain->public_id])->assertStatus(200);
        $refused = $this->mark($registration, $as)->assertStatus(422)->assertJsonPath('error.code', 'identityCheckNeeded');

        $this->assertSame([$required->public_id], array_column((array) $refused->json('error.certifications'), 'id'), 'Only the one that requires it is named.');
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

        $this->mark($registration, $as)->assertStatus(200)->assertJsonPath('identityCheck', ['needed' => false, 'checkedAt' => null]);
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
        [, $admin] = $this->signedIn([Permission::EventsAttendanceTake, Permission::MembersPersonView]);
        [, $blind] = $this->signedIn([Permission::EventsAttendanceTake]);
        $maker = $this->people->person();
        $this->give($maker, [Permission::SystemIntegrationKeyManage, Permission::MembersPersonView]);
        $key = DB::transaction(fn (): MadeKey => $this->app->make(IntegrationKeyService::class)->make('Roster key '.$this->unknownId()->value, [Permission::EventsAttendanceTake, Permission::MembersPersonView], null, null, $maker->publicId()));
        [, $personal] = $this->signedIn(scope: TokenScope::PersonalToken, person: $teacher);
        $count = fn (): int => $this->stored(IdentityCheck::class)->where('person_id', $registration->person_id)->count();
        $unknown = $this->callOperation('POST', '/api/v1/eventRegistrations/'.$this->unknownId()->value.'/identityCheck', ['documentType' => 'passport'], [...$admin, 'Idempotency-Key' => 'id-'.$this->unknownId()->value])->assertStatus(404);

        foreach (['an instructor of another class of the course' => $this->live($other), 'an admin not given the person' => $blind] as $who => $as) {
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
        $this->assertSame(2, $count(), 'An admin who takes attendance records another, as a person may have several.');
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
        $this->photo($registration, $as, self::png(3, 3))->assertStatus(204);

        $this->assertNotNull($first);
        $this->assertNotSame($first->public_id, $this->app->make(PersonOrientationPhotos::class)->fileOf($person)?->public_id, 'The new one is kept in place of the one before.');
        $this->assertSame(1, $this->stored(PersonOrientationPhoto::class)->where('person_id', $person->id)->count());
        $this->callOperationWithBody('PUT', '/api/v1/eventRegistrations/'.$registration->public_id.'/orientationPhoto', 'not a picture', 'image/png', $as)->assertStatus(422)->assertJsonPath('error.code', 'fileRefused');
        $this->photo($own, $as)->assertStatus(422)->assertJsonPath('error.code', 'ownRecord');
        $this->assertSame(0, $this->stored(PersonOrientationPhoto::class)->where('person_id', $teacher->id)->count());
        $entries = DB::table('audit_entries')->where('operation_id', 'setRegistrationOrientationPhoto')->where('record_type', 'personOrientationPhoto')->pluck('actor_person_id')->all();
        $this->assertGreaterThanOrEqual(2, count($entries), 'Each keeping is audited.');
        $this->assertSame([$teacher->public_id], array_values(array_unique($entries)), 'As the instructor who kept it.');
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
                }
            }
            $as = $this->live($teacher);
            $path = '/api/v1/events/'.$event->public_id.'/registrations?limit=50';
            $this->callOperation('GET', $path, headers: $as)->assertStatus(200)->assertJsonCount($size, 'items');
            DB::flushQueryLog();
            DB::enableQueryLog();
            try {
                $this->callOperation('GET', $path, headers: $as)->assertStatus(200);
                $costs[] = count(DB::getQueryLog());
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
     * @return TestResponse<Response>
     */
    private function record(Registration $registration, array $as): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/eventRegistrations/'.$registration->public_id.'/identityCheck', ['documentType' => 'passport'], [...$as, 'Idempotency-Key' => 'id-'.$this->unknownId()->value]);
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
