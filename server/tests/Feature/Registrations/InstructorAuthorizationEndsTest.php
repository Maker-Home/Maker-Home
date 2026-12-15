<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\SignIn\SignInSessionRepository;
use App\Enums\Catalogue\Permission;
use App\Enums\InstructorPay\PaidHours;
use App\Enums\InstructorPay\PayArrangementType;
use App\Enums\SignIn\SignInFactor;
use App\Http\Requests\PagedListRequest;
use App\Http\Requests\TimeEntries\StartTimeEntryRequest;
use App\Models\People\Person;
use App\Models\Registrations\CheckIn;
use App\Models\Registrations\Registration;
use App\Models\Sessions\Session;
use App\Services\InstructorPay\PayArrangements;
use App\Services\Registrations\CheckIns;
use App\Services\Sessions\SessionDays;
use App\Services\Sessions\SessionInstructors;
use App\Support\ActedBy;
use App\Support\InstructorPay\PayTerms;
use App\Support\Registrations\RegistrationSettings;
use App\Support\Sessions\SessionSettings;
use App\Support\Settings\SettingChecks;
use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Where a session's attendance is never submitted, its instructors' reach over it ends the organization's
 * number of days after it ends, three to begin with (docs/design.md EVT-11, SEC-2, SEC-10):
 * the critical test set, since this is who may do what. One second before, an instructor reads the roster,
 * checks a person in, marks one, makes and lists walk-in codes and submits
 * the attendance; from then on each is answered as for an instructor once attendance is submitted and the
 * class is over, refused naming the permission, and Start session with it. An admin who manages sessions still takes and
 * submits it. Attendance submitted in time behaves as before. The class's answer tells its instructor when
 * it closed, and the setting has a floor of one day and stays above the days after which attendance is
 * due.
 */
final class InstructorAuthorizationEndsTest extends AttendanceTestCase
{
    /** The form requests the operations bind, forgotten after each call. */
    private const array FORM_REQUESTS = [PagedListRequest::class, StartTimeEntryRequest::class];

    /**
     * Call an operation, as the base class does, forgetting the form requests the call bound.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path, with any query.
     * @param  ?array<string, mixed>  $body  The JSON body; null sends none.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    #[\Override]
    protected function callOperation(string $method, string $uri, ?array $body = null, array $headers = []): TestResponse
    {
        $response = parent::callOperation($method, $uri, $body, $headers);
        foreach (self::FORM_REQUESTS as $formRequest) {
            $this->app->forgetInstance($formRequest);
        }

        return $response;
    }

    public function test_each_closed_thing_is_open_to_an_instructor_one_second_before_the_end_and_closed_after_it_and_an_admin_still_takes_it(): void
    {
        [$session, $teacher] = $this->taughtClass();
        $closes = $this->closesAt($session);

        $this->travelTo(CarbonImmutable::instance($closes)->subSecond());
        $as = $this->live($teacher);
        foreach ($this->operations($session, $teacher) as $name => [$call, $status]) {
            $this->answered($call($as), $status, $name.', one second before the end');
        }
        $this->assertArrayNotHasKey('teachingClosedAt', (array) $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $as)->json());

        $this->travelTo(CarbonImmutable::instance($closes));
        $as = $this->live($teacher);
        $before = $this->stored(CheckIn::class)->count();
        foreach ($this->operations($session, $teacher) as $name => [$call]) {
            $this->answered($call($as), 403, $name.', from the end')->assertJsonPath('error.code', 'permissionMissing');
        }
        $this->submit($session, $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertSame($before, $this->stored(CheckIn::class)->count(), 'Nothing is written once it is closed.');
        $read = $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $as)->assertStatus(200);
        $read->assertJsonPath('teachingClosedAt', self::iso($closes));
        $this->assertArrayNotHasKey('attendanceSubmittedAt', (array) $read->json());
        $listed = $this->callOperation('GET', '/api/v1/sessions?from='.$this->days($session->starts_at).'&until='.$this->days($session->starts_at).'&instructorId='.$teacher->public_id, headers: $as)->assertStatus(200);
        $this->assertSame([self::iso($closes)], array_column(array_filter((array) $listed->json('items'), static fn (array $item): bool => $item['id'] === $session->public_id), 'teachingClosedAt'), 'The calendar still lists the class the person teaches, and says it closed.');

        [, $manager] = $this->signedIn([Permission::EventsSessionCancel, Permission::EventsSessionCreate, Permission::EventsSessionEdit, Permission::EventsSessionPublish, Permission::EventsSessionRepeat, Permission::EventsSessionAreaView, Permission::EventsSessionChangeRequestListView, Permission::EventsSessionPublisherEdit, Permission::EventsSessionSubmitAttendance, Permission::EventsAttendanceEdit, Permission::EventsCheckInDelete, Permission::EventsCheckInEdit, Permission::EventsSessionPurchaseView, Permission::EventsRegistrationView, Permission::EventsSessionWaitlistEntryView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::EventsCheckInCreate, Permission::EventsRegistrationSearchView, Permission::EventsRosterView, Permission::EventsSessionView, Permission::EventsCheckInSignatureRequestCreate], person: $this->member(null));
        $this->assertArrayNotHasKey('teachingClosedAt', (array) $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $manager)->json(), 'Told to its instructors alone.');
        foreach ($this->operations($session, $teacher, false) as $name => [$call, $status]) {
            $this->answered($call($manager), $status, $name.', for an admin who manages events');
        }
        $this->submit($session, $manager)->assertStatus(200);
    }

    public function test_attendance_submitted_before_the_end_behaves_as_before_and_the_class_never_says_it_closed(): void
    {
        [$session, $teacher] = $this->taughtClass();
        $closes = $this->closesAt($session);
        $this->travelTo(CarbonImmutable::instance($closes)->subSecond());
        $as = $this->live($teacher);
        $this->submit($session, $as)->assertStatus(200);
        foreach ($this->operations($session, $teacher) as $name => [$call]) {
            $this->answered($call($as), 403, $name.', submitted and over')->assertJsonPath('error.code', 'permissionMissing');
        }

        $this->travelTo(CarbonImmutable::instance($closes)->addDay());
        $as = $this->live($teacher);
        $this->assertArrayNotHasKey('teachingClosedAt', (array) $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $as)->assertStatus(200)->json());
    }

    public function test_the_days_are_the_settings_with_a_floor_of_one_and_above_the_days_attendance_is_due(): void
    {
        $checks = $this->app->make(SettingChecks::class);
        $this->assertSame('This setting is a whole number of at least 1.', $checks->problem(SessionSettings::INSTRUCTOR_DAYS_AFTER_END, 0));
        $this->assertNotNull($checks->problem(SessionSettings::EARLY_CHECK_IN_MINUTES, 0));
        $this->assertNull($checks->problem(SessionSettings::INSTRUCTOR_DAYS_AFTER_END, 3));
        $this->assertSame('The days after a class that its instructors can take attendance are more than the days after which attendance is due, sessionAttendanceDueDays, which is 2.', $checks->problem(SessionSettings::INSTRUCTOR_DAYS_AFTER_END, 2), 'Else the one notice that attendance is due tells no instructor.');
        $this->assertSame('The days after which attendance is due are fewer than the days after a class that its instructors can take attendance, sessionInstructorDaysAfterEnd, which is 3.', $checks->problem(RegistrationSettings::ATTENDANCE_DUE_DAYS, 3));
        $this->assertNull($checks->problem(RegistrationSettings::ATTENDANCE_DUE_DAYS, 2));

        $this->settings->set(SessionSettings::INSTRUCTOR_DAYS_AFTER_END, 1);
        [$session, $teacher] = $this->taughtClass();
        $this->travelTo($session->ends_at->addDay()->subSecond());
        $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id.'/registrations', headers: $this->live($teacher))->assertStatus(200);
        $this->travelTo($session->ends_at->addDay());
        $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id.'/registrations', headers: $this->live($teacher))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
    }

    /**
     * A timed session whose program grants a certification, its instructor, a member, and two people
     * registered; the clock is left where it was.
     *
     * @return array{0: Session, 1: Person}
     */
    private function taughtClass(): array
    {
        $session = $this->aClass();
        $this->certificationOf($this->programOf($session));
        $this->assertTrue($this->app->make(PayArrangements::class)->setForSession($session, new PayTerms(PayArrangementType::Hourly, $this->money(2500), hours: PaidHours::Taught), null));
        // A member, in the audience of the class for members, so the calendar lists it to them.
        $teacher = $this->member(null);
        $this->teach($session, [$teacher]);
        $this->registered($session);
        $this->registered($session);

        return [$session, $teacher];
    }

    /**
     * When the class closes to its instructors.
     *
     * @param  Session  $session  The class.
     */
    private function closesAt(Session $session): \DateTimeImmutable
    {

        return $this->app->make(SessionInstructors::class)->getAuthorizationEndsAt($session->ends_at);
    }

    /**
     * What an instructor's reach over the class gives, each with the status a caller who may do it is
     * answered: the roster's two reads, a check-in, a mark, a walk-in code made and its
     * list, and Start session, which its own rule refuses so long after it started.
     *
     * @param  Session  $session  The class, over.
     * @param  Person  $teacher  Its instructor, whose Start session is pressed.
     * @param  bool  $instructorsOwn  Whether what is given by being an instructor of the class alone, and by
     *                                no role of taking attendance, is included: the walk-in codes and
     *                                Start session.
     * @return array<string, array{0: \Closure(array<string, string>): TestResponse<Response>, 1: int}>
     */
    private function operations(Session $session, Person $teacher, bool $instructorsOwn = true): array
    {
        [$first, $second] = array_values($this->stored(Registration::class)->where('session_id', $session->id)->orderBy('id')->get()->all());
        $checkIns = $this->app->make(CheckIns::class);
        $checkIn = $checkIns->at($first) ?? $checkIns->checkIn($session, $first, false, true, ActedBy::system());
        $this->assertInstanceOf(CheckIn::class, $checkIn);
        $operations = [
            'listSessionRegistrations' => [fn (array $as): TestResponse => $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id.'/registrations', headers: $as), 200],
            'listSessionCheckIns' => [fn (array $as): TestResponse => $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id.'/checkIns', headers: $as), 200],
            'checkInRegistration' => [function (array $as) use ($session, $second): TestResponse {
                $response = $this->checkIn($session, $second, $as);
                if ($response->getStatusCode() === 201) {
                    $this->callOperationFromRead('DELETE', '/api/v1/checkIns/'.$response->json('id'), headers: $as)->assertStatus(204);
                }

                return $response;
            }, 201],
            'changeCheckIn' => [fn (array $as): TestResponse => $this->callOperationFromRead('PATCH', '/api/v1/checkIns/'.$checkIn->public_id, ['late' => true], $as), 200],
            'markRegistrationNoShow' => [fn (array $as): TestResponse => $this->callOperationFromRead('PUT', '/api/v1/registrations/'.$second->public_id.'/noShow', headers: $as), 200],
        ];
        if ($instructorsOwn) {
            $operations = [...$operations, ...[
                'createWalkInCode' => [fn (array $as): TestResponse => $this->callOperationFromRead('POST', '/api/v1/sessions/'.$session->public_id.'/walkInCodes', null, [...$as, 'Idempotency-Key' => 'walk-in-'.$this->unknownId()->value]), 201],
                'listWalkInCodes' => [fn (array $as): TestResponse => $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id.'/walkInCodes', headers: $as), 200],
            ]];
            $operations['startTimeEntry'] = [fn (array $as): TestResponse => $this->callOperationFromRead('POST', '/api/v1/sessions/'.$session->public_id.'/timeEntries/'.$teacher->public_id.'/start', ['allowEarly' => true], $as), 422];
        }

        return $operations;
    }

    /**
     * A person signed in with a second factor just proven, so the relationship `instructor` holds and an
     * act that asks a reauthentication is taken.
     *
     * @param  Person  $person  The person.
     * @return array<string, string> The header that names them.
     */
    private function live(Person $person): array
    {
        $made = $this->callers->signedIn($person);
        $this->app->make(SignInSessionRepository::class)->verifyFactor($made['session'], SignInFactor::AuthenticatorCode);

        return $made['headers'];
    }

    /**
     * Submit a session's attendance, under a key of its own.
     *
     * @param  Session  $session  The class.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    private function submit(Session $session, array $as): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/sessions/'.$session->public_id.'/submitAttendance', headers: [...$as, 'Idempotency-Key' => 'submit-'.$this->unknownId()->value]);
    }

    /**
     * The organization's day a moment falls on, as the calendar takes it.
     *
     * @param  \DateTimeInterface  $moment  The moment.
     */
    private function days(\DateTimeInterface $moment): string
    {
        return $this->app->make(SessionDays::class)->dayOf($moment);
    }

    /**
     * A moment as the API writes it.
     *
     * @param  \DateTimeInterface  $moment  The moment.
     */
    private static function iso(\DateTimeInterface $moment): string
    {
        return CarbonImmutable::instance(\DateTimeImmutable::createFromInterface($moment))->utc()->format('Y-m-d\TH:i:s\Z');
    }
}
