<?php

declare(strict_types=1);

namespace Tests\Feature\Sessions;

use App\Contracts\Authorizer;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Relationship;
use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationHolding;
use App\Models\People\Person;
use App\Models\Permissions\RoleGrant;
use App\Models\Programs\Program;
use App\Models\Sessions\Session;
use App\Models\Sessions\SessionInstructor;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Permissions\PermissionFunction;
use App\Services\Programs\Programs;
use App\Services\Sessions\SessionInstructors;
use App\Support\ActedBy;
use App\Support\RateLimits\RateLimitSettings;
use App\Support\Sessions\ProgramDetails;
use Carbon\CarbonImmutable;
use Database\Fixtures\SessionFixture;
use Illuminate\Support\Facades\DB;

/**
 * An instructor of a program schedules a session of it themselves (docs/design.md EVT-11, POR-12, EVT-1, EVT-25,
 * CERT-11, PRM-15, SEC-2), through `scheduleClass` and the relationship `programInstructor`: a person on the
 * program's list makes a session of it, published at once, with themselves its one instructor, that carries
 * nothing but its start, its end, its areas and what its program states; a person on another program's list, on none,
 * taken off it, or whose holding was revoked or expired, is refused; it holds only with a live second factor,
 * never for a personal token or a key, and no role gives it; and the relationship reaches nothing but
 * scheduling. A double booking is warned of until the caller says to go on. What an instructor schedules is
 * bounded: the program's length stands, a class is otherwise at most twelve hours, and it starts at
 * most a year ahead, and a person schedules a set number of classes a day.
 */
final class SessionSchedulingTest extends SessionSchedulingTestCase
{
    public function test_an_instructor_of_the_program_schedules_a_class_published_at_once_with_themselves_its_one_instructor(): void
    {
        $program = $this->program();
        $area = $this->ground->area();
        [$teacher, $as] = $this->instructorOf($program);
        $start = $this->at(5);

        $response = $this->schedule($program, ['startsAt' => self::iso($start), 'areas' => [['areaId' => $area->id]]], $as)->assertStatus(201)
            ->assertJsonPath('title', $program->name)->assertJsonPath('place.area.id', $area->id)->assertJsonPath('instructors.0.id', $teacher->public_id);
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));

        $session = $this->stored(Session::class)->where('public_id', (string) $response->json('id'))->sole();
        $this->assertNotNull($session->published_at, 'It is published with no admin\'s step between.');
        $this->assertSame([$teacher->id], $this->stored(SessionInstructor::class)->where('session_id', $session->id)->pluck('person_id')->all());
        $this->assertSame(self::iso($start->modify('+3 hours')), self::iso($session->ends_at), 'A class sent with its start alone ends at its program\'s length.');
        $this->assertSame([[HookName::SessionPublished, ['sessionId' => $session->public_id]]], array_map(static fn (array $hook): array => [$hook[0], $hook[1]], array_values(array_filter($this->sessionHooks(), static fn (array $hook): bool => $hook[0] === HookName::SessionPublished))));
        foreach (['session' => 'created', 'sessionInstructor' => 'created'] as $record => $action) {
            $this->assertSame(1, DB::table('audit_entries')->where('record_type', $record)->where('operation_id', 'createSession')->where('actor_person_id', $teacher->public_id)->where('action', $action)->count(), $record);
        }
        $publishing = DB::table('audit_entries')->where('record_type', 'session')->where('record_public_id', $session->public_id)->where('operation_id', 'createSession')->where('actor_person_id', $teacher->public_id)->where('action', 'updated')->sole();
        $this->assertStringContainsString('"publishedAt"', (string) $publishing->changes, 'Publishing it is audited as the instructor\'s.');
    }

    public function test_an_instructor_schedules_a_class_in_two_areas_each_for_its_part(): void
    {
        $program = $this->program();
        $classroom = $this->ground->area('Classroom');
        $shop = $this->ground->area('Wood shop');
        [, $as] = $this->instructorOf($program);
        $start = $this->at(5);
        $hour = $start->modify('+1 hour');

        $this->schedule($program, ['startsAt' => self::iso($start), 'areas' => [['areaId' => $classroom->id, 'startsAt' => self::iso($start), 'endsAt' => self::iso($hour)], ['areaId' => $shop->id, 'startsAt' => self::iso($hour), 'endsAt' => self::iso($start->modify('+3 hours'))]]], $as)
            ->assertStatus(201)->assertJsonPath('place.area.id', $classroom->id)
            ->assertJsonPath('areas.0.endsAt', self::iso($hour))->assertJsonPath('areas.1.area.id', $shop->id);
    }

    public function test_a_class_scheduled_is_answered_as_its_read_with_the_facts_to_who_reads_every_event_alone_and_stamps_no_role(): void
    {
        $program = $this->program();
        $body = ['startsAt' => self::iso($this->at(5)), 'areas' => [['areaId' => $this->ground->area()->id]]];
        [$holder] = $this->instructorOf($program);
        $this->grantPermissionsTo($holder, [Permission::EventsSessionView, Permission::EventsSessionPublisherView]);
        $grant = (int) $this->stored(RoleGrant::class)->where('person_id', $holder->id)->value('id');
        $asHolder = $this->live($holder);
        [, $asTeacher] = $this->instructorOf($program);

        $made = $this->schedule($program, $body, $asHolder)->assertStatus(201);
        $this->assertFalse(DB::table('role_grant_uses')->where('role_grant_id', $grant)->exists(), 'Answering the class stamps no use of the role.');
        $taught = $this->schedule($program, ['startsAt' => self::iso($this->at(6)), 'areas' => [['areaId' => $this->ground->area()->id]]], $asTeacher)->assertStatus(201);

        $this->assertSame($this->callOperation('GET', '/api/v1/sessions/'.$made->json('id'), headers: $asHolder)->assertStatus(200)->json(), $made->json(), 'The holder is answered what the read answers them.');
        $made->assertJsonPath('state', 'published');
        $this->assertIsString($made->json('createdAt'));
        $this->assertArrayHasKey('access', (array) $made->json());
        $this->assertSame($this->callOperation('GET', '/api/v1/sessions/'.$taught->json('id'), headers: $asTeacher)->assertStatus(200)->json(), $taught->json(), 'The instructor is answered what the read answers them.');
        foreach (['state', 'private', 'onlineLink', 'createdAt', 'publishedAt', 'access', 'payArrangement', 'taxClasses', 'listings'] as $detail) {
            $taught->assertJsonMissingPath($detail);
        }
    }

    public function test_the_class_made_carries_nothing_the_body_did_not_state_but_what_its_program_states(): void
    {
        $program = $this->program();
        $area = $this->ground->area();
        [, $as] = $this->instructorOf($program);

        $id = (string) $this->schedule($program, ['startsAt' => self::iso($this->at(6)), 'areas' => [['areaId' => $area->id]]], $as)->assertStatus(201)->json('id');

        $session = $this->stored(Session::class)->where('public_id', $id)->sole();
        $this->assertSame($program->key, $session->program_id);
        $this->assertSame($area->key, $this->firstAreaKey($session));
        foreach (['title', 'description', 'audience', 'seat_limit', 'member_price_amount', 'nonmember_price_amount', 'materials_fee_amount', 'length_seconds', 'agreements_asked', 'note', 'waitlist_mode', 'first_of_run_session_id'] as $column) {
            $this->assertNull($session->getAttribute($column), $column);
        }
        $this->assertFalse($session->private);
        $this->assertSame('here', $session->registration->value);
        $this->assertSame(0, $session->guest_limit);
    }

    public function test_a_person_on_another_program_s_list_or_on_none_is_refused_naming_the_permission(): void
    {
        $program = $this->program();
        $area = $this->ground->area();
        [, $onAnother] = $this->instructorOf($this->program());
        $nobody = $this->live($this->people->withSignIn());
        $before = $this->stored(Session::class)->count();

        foreach ([$onAnother, $nobody] as $as) {
            $this->schedule($program, ['startsAt' => self::iso($this->at(5)), 'areas' => [['areaId' => $area->id]]], $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', Permission::EventsSessionCreate->value);
        }
        $this->assertSame($before, $this->stored(Session::class)->count());
    }

    public function test_a_person_taken_off_the_list_or_whose_holding_was_revoked_or_has_expired_is_refused(): void
    {
        $program = $this->program();
        $area = $this->ground->area();
        [$takenOff, $asTakenOff] = $this->instructorOf($program);
        [$revoked, $asRevoked] = $this->instructorOf($program);
        [, $asExpired] = $this->instructorOf($program);
        [, $admin] = $this->signedIn([Permission::EventsProgramCreate, Permission::EventsProgramDelete, Permission::EventsProgramEdit, Permission::EventsProgramInstructorCreate, Permission::EventsProgramInstructorDelete, Permission::EventsProgramView, Permission::CertificationsCertificationView, Permission::CertificationsCertificationCreate, Permission::CertificationsCertificationDelete, Permission::CertificationsCertificationEdit, Permission::CertificationsCertificationDocumentCreate, Permission::CertificationsCertificationHoldingCreate, Permission::CertificationsCertificationHoldingRevoke, Permission::MembersPersonView]);
        $this->callOperation('DELETE', '/api/v1/programs/'.$program->id.'/instructors/'.$takenOff->public_id, headers: $admin)->assertStatus(204);
        $holding = $this->stored(CertificationHolding::class)->where('person_id', $revoked->id)->whereNull('revoked_at')->sole();
        $this->app->make(CertificationHoldings::class)->revoke($holding, ActedBy::system(), 'Unsafe at the machine.');
        $body = ['startsAt' => self::iso($this->at(20)), 'areas' => [['areaId' => $area->id]]];

        $this->schedule($program, $body, $asTakenOff)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', Permission::EventsSessionCreate->value);
        $this->schedule($program, $body, $asRevoked)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', Permission::EventsSessionCreate->value);

        $this->callOperationFromRead('PATCH', '/api/v1/certifications/'.$this->certificationOf($program)->public_id, ['validityDays' => 10, 'renewalOpensDays' => 0], $admin)->assertStatus(200);
        $this->schedule($program, $body, $asExpired)->assertStatus(201);
        $this->travelTo(CarbonImmutable::now()->addDays(12));
        $this->schedule($program, $body, $asExpired)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', Permission::EventsSessionCreate->value);
        $this->travelBack();
    }

    public function test_without_a_live_second_factor_it_asks_for_one_and_names_no_role(): void
    {
        $program = $this->program();
        [$teacher] = $this->instructorOf($program);
        $notLive = $this->callers->signedIn($teacher, secondFactor: false)['headers'];

        $response = $this->schedule($program, ['startsAt' => self::iso($this->at(5)), 'areas' => [['areaId' => $this->ground->area()->id]]], $notLive)->assertStatus(403)->assertJsonPath('error.code', 'secondFactorNeeded');
        $this->assertStringContainsString('schedule a class of a program you teach', (string) $response->json('error.message'));
        $this->assertStringNotContainsStringIgnoringCase('role', (string) $response->json('error.message'));
    }

    public function test_a_key_makes_a_draft_as_its_permissions_allow_and_an_instructors_personal_token_reaches_the_program_as_they_do(): void
    {
        $program = $this->program();
        [$teacher] = $this->instructorOf($program);
        $body = ['startsAt' => self::iso($this->at(5)), 'place' => ['type' => 'area'], 'areas' => [['areaId' => $this->ground->area()->id]]];

        $this->assertSame('draft', $this->schedule($program, $body, $this->sessionsKey())->assertStatus(201)->json('state'), 'A key that makes every session makes a draft, as an admin does.');
        $this->assertSame($this->app->make(PermissionFunction::class)->listGrantingRelationships($this->callers->caller($teacher), Permission::EventsSessionMineCreate, $this->programRecord($program)), $this->app->make(PermissionFunction::class)->listGrantingRelationships($this->callers->personalTokenCaller($teacher), Permission::EventsSessionMineCreate, $this->programRecord($program)), 'A personal token is on the program\'s list as its person is.');
    }

    public function test_an_admin_who_makes_every_session_makes_a_draft_by_the_same_operation(): void
    {
        $program = $this->program();
        [, $admin] = $this->signedIn([Permission::EventsSessionCreate, Permission::EventsSessionView]);

        $made = $this->schedule($program, ['startsAt' => self::iso($this->at(5)), 'endsAt' => self::iso($this->at(5)->modify('+2 hours')), 'place' => ['type' => 'area'], 'areas' => [['areaId' => $this->ground->area()->id]]], $admin)->assertStatus(201);
        $this->assertSame('draft', $made->json('state'), 'An admin\'s session is a draft, published when they publish it.');
    }

    public function test_the_relationship_reaches_nothing_but_scheduling(): void
    {
        $program = $this->program();
        [$teacher, $as] = $this->instructorOf($program);
        $others = $this->sessions->event('Another class', [$this->ground->category()], self::elsewhere(), $this->at(9), ['programId' => $program->id]);
        $this->onProgramList($others, [$colleague = $this->people->person()]);
        $this->assertTrue($this->app->make(SessionInstructors::class)->set($others, [$colleague]));
        $authorizer = $this->app->make(Authorizer::class);
        $caller = $this->callers->caller($teacher);

        $this->assertTrue($authorizer->checkRecord($caller, Permission::EventsSessionMineCreate, $this->programRecord($program)));
        $this->assertSame([Relationship::ProgramInstructor], $this->app->make(PermissionFunction::class)->listGrantingRelationships($caller, Permission::EventsSessionMineCreate, $this->programRecord($program)));
        foreach ([Permission::EventsRosterView, Permission::EventsSessionSubmitAttendance, Permission::EventsAttendanceEdit, Permission::EventsCheckInDelete, Permission::EventsCheckInEdit, Permission::EventsSessionCancel, Permission::EventsSessionCreate, Permission::EventsSessionEdit, Permission::EventsSessionPublish, Permission::EventsSessionRepeat, Permission::EventsSessionAreaView, Permission::EventsSessionChangeRequestListView, Permission::EventsSessionPublisherEdit, Permission::EventsSessionView, Permission::EventsSessionPublisherView] as $permission) {
            $this->assertNotTrue($authorizer->checkRecord($caller, $permission, $others), "{$permission->value} of another's class of the program");
        }
        foreach ([Permission::EventsProgramCreate, Permission::EventsProgramDelete, Permission::EventsProgramEdit, Permission::EventsProgramInstructorCreate, Permission::EventsProgramInstructorDelete, Permission::EventsProgramView] as $permission) {
            $this->assertNotTrue($authorizer->checkRecord($caller, $permission, $this->programRecord($program)), "{$permission->value} of the program");
        }
        $this->callOperation('GET', '/api/v1/sessions/'.$others->public_id.'/registrations', headers: $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('PATCH', '/api/v1/sessions/'.$others->public_id, ['note' => 'Changed.'], $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->schedule($program, ['startsAt' => self::iso($this->at(5)), 'private' => true, 'areas' => [['areaId' => $this->ground->area()->id]]], $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', Permission::EventsSessionCreate->value);
    }

    public function test_a_double_booking_of_the_area_is_answered_until_the_caller_says_to_go_on(): void
    {
        $program = $this->program();
        $area = $this->ground->area();
        [, $as] = $this->instructorOf($program);
        $start = $this->at(7);
        $this->schedule($program, ['startsAt' => self::iso($start), 'areas' => [['areaId' => $area->id]]], $as)->assertStatus(201);
        $before = $this->stored(Session::class)->count();
        $clashing = ['startsAt' => self::iso($start->modify('+1 hour')), 'areas' => [['areaId' => $area->id]]];

        $this->schedule($program, $clashing, $as)->assertStatus(409)->assertJsonPath('error.code', 'areaClash')->assertJsonStructure(['error' => ['fields' => ['areas']]]);
        $this->assertSame($before, $this->stored(Session::class)->count(), 'Nothing is saved until the caller says to go on.');
        $this->schedule($program, [...$clashing, 'allowDoubleBooking' => true], $as)->assertStatus(201);
    }

    public function test_a_double_booking_with_a_private_use_of_the_area_gives_its_times_and_not_its_title(): void
    {
        $program = $this->program();
        $area = $this->ground->area();
        [, $as] = $this->instructorOf($program);
        $start = $this->at(7);
        $this->sessions->event('Board vote about a member', [$this->ground->category()], SessionFixture::area($area), $start, ['private' => true], publish: false);

        $words = (string) $this->schedule($program, ['startsAt' => self::iso($start->modify('+1 hour')), 'areas' => [['areaId' => $area->id]]], $as)->assertStatus(409)->json('error.message');

        $this->assertStringContainsString(' is held then by another event, from ', $words);
        $this->assertStringNotContainsString('Board vote', $words);
    }

    public function test_it_is_refused_where_making_the_class_would_be_and_for_a_start_already_past(): void
    {
        $program = $this->program();
        [, $as] = $this->instructorOf($program);
        $area = $this->ground->area();
        $before = $this->stored(Session::class)->count();

        $this->schedule($program, ['startsAt' => self::iso($this->at(-1)), 'areas' => [['areaId' => $area->id]]], $as)
            ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['startsAt']]]);
        $this->schedule($program, ['startsAt' => self::iso($this->at(4)), 'areas' => [['areaId' => $this->ground->area('Old shop', retired: true)->id]]], $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['areas.0.areaId']]]);
        $this->schedule($program, ['startsAt' => self::iso($this->at(4)), 'areas' => [['areaId' => $area->id]], 'price' => 0], $as)->assertStatus(400);
        $this->app->make(Programs::class)->retire($this->programRecord($program));
        $this->schedule($program, ['startsAt' => self::iso($this->at(4)), 'areas' => [['areaId' => $area->id]]], $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['programId']]]);
        $this->assertSame($before, $this->stored(Session::class)->count());
    }

    public function test_what_an_instructor_schedules_is_bounded_and_nothing_is_made_past_a_bound(): void
    {
        $program = $this->program();
        [, $as] = $this->instructorOf($program);
        $open = $this->program();
        DB::transaction(function () use ($open): void {
            $record = $this->programRecord($open);
            $record->length_seconds = null;
            $record->save();
        });
        [, $asOpen] = $this->instructorOf($open);
        $area = $this->ground->area()->id;
        $start = $this->at(5);
        $before = $this->stored(Session::class)->count();

        $length = (int) $program->lengthSeconds;
        $this->assertSame(10800, $length, 'The fixture\'s program is three hours long.');
        $this->schedule($program, ['startsAt' => self::iso($start), 'endsAt' => self::iso($start->modify('+60 days')), 'areas' => [['areaId' => $area]]], $as)
            ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonPath('error.fields', ['endsAt' => "A class of {$program->name} is 3 hours long."]);
        $this->schedule($open, ['startsAt' => self::iso($start), 'endsAt' => self::iso($start->modify('+12 hours +1 minute')), 'areas' => [['areaId' => $area]]], $asOpen)
            ->assertStatus(400)->assertJsonPath('error.fields', ['endsAt' => 'A class you schedule is at most twelve hours long.']);
        $this->schedule($program, ['startsAt' => self::iso($this->at(366)), 'areas' => [['areaId' => $area]]], $as)
            ->assertStatus(400)->assertJsonPath('error.fields', ['startsAt' => 'A class you schedule starts at most a year ahead.']);
        $this->assertSame($before, $this->stored(Session::class)->count(), 'Nothing is made past a bound.');

        $this->schedule($open, ['startsAt' => self::iso($start), 'endsAt' => self::iso($start->modify('+12 hours')), 'areas' => [['areaId' => $area]], 'allowDoubleBooking' => true], $asOpen)->assertStatus(201);
        $this->schedule($program, ['startsAt' => self::iso(CarbonImmutable::now()->addDays(365)), 'areas' => [['areaId' => $area]], 'allowDoubleBooking' => true], $as)->assertStatus(201);
        $exact = $this->at(20);
        $made = $this->schedule($program, ['startsAt' => self::iso($exact), 'endsAt' => self::iso($exact->modify('+'.$length.' seconds')), 'areas' => [['areaId' => $area]], 'allowDoubleBooking' => true], $as)->assertStatus(201);
        $this->assertSame(self::iso($exact->modify('+'.$length.' seconds')), self::iso(new \DateTimeImmutable((string) $made->json('endsAt'))), 'An end that is the start and the program\'s length is taken.');
    }

    public function test_a_person_schedules_a_set_number_of_classes_a_day_and_is_then_told_how_long_to_wait(): void
    {
        $this->settings->set(RateLimitSettings::perSource(RateLimitClass::SessionScheduling), 2);
        $program = $this->program();
        [, $as] = $this->instructorOf($program);
        $area = $this->ground->area()->id;
        $body = fn (int $day): array => ['startsAt' => self::iso($this->at($day)), 'areas' => [['areaId' => $area]], 'allowDoubleBooking' => true];

        $this->schedule($program, $body(5), $as)->assertStatus(201);
        $this->schedule($program, $body(6), $as)->assertStatus(201);
        $refused = $this->schedule($program, $body(7), $as)->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
        $this->assertGreaterThan(3600, (int) $refused->headers->get('Retry-After'), 'The wait is what is left of the day.');
        [, $other] = $this->instructorOf($program);
        $this->schedule($program, $body(8), $other)->assertStatus(201);
    }

    public function test_only_a_class_made_counts_against_the_day_and_a_refused_call_or_a_double_booking_warned_of_costs_nothing(): void
    {
        $this->settings->set(RateLimitSettings::perSource(RateLimitClass::SessionScheduling), 2);
        $program = $this->program();
        [, $as] = $this->instructorOf($program);
        $area = $this->ground->area()->id;
        $start = $this->at(5);
        $this->schedule($program, ['startsAt' => self::iso($start), 'areas' => [['areaId' => $area]]], $as)->assertStatus(201);

        $this->schedule($program, ['startsAt' => self::iso($this->at(-1)), 'areas' => [['areaId' => $area]]], $as)->assertStatus(400);
        $this->schedule($program, ['areas' => []], $as)->assertStatus(400);
        $clashing = ['startsAt' => self::iso($start->modify('+1 hour')), 'areas' => [['areaId' => $area]]];
        $this->schedule($program, $clashing, $as)->assertStatus(409)->assertJsonPath('error.code', 'areaClash');
        $this->schedule($program, [...$clashing, 'allowDoubleBooking' => true], $as)->assertStatus(201);

        $this->schedule($program, ['startsAt' => self::iso($this->at(9)), 'areas' => [['areaId' => $area]]], $as)->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
    }

    /**
     * The certification a program's teachers hold.
     *
     * @param  ProgramDetails  $program  The program.
     */
    private function certificationOf(ProgramDetails $program): Certification
    {
        return $this->stored(Certification::class)->whereKey($this->programRecord($program)->instructor_certification_id)->firstOrFail();
    }

    /**
     * The header of an integration key that manages events.
     *
     * @return array<string, string>
     */
    private function sessionsKey(): array
    {
        [, $admin] = $this->signedIn([Permission::SystemIntegrationKeyCreate, Permission::SystemIntegrationKeyDelete, Permission::SystemIntegrationKeyEdit, Permission::SystemIntegrationKeyReplace, Permission::EventsSessionCancel, Permission::EventsSessionCreate, Permission::EventsSessionEdit, Permission::EventsSessionPublish, Permission::EventsSessionRepeat, Permission::EventsSessionAreaView, Permission::EventsSessionChangeRequestListView, Permission::EventsSessionPublisherEdit, Permission::EventsSessionView]);
        $key = $this->callOperation('POST', '/api/v1/integrationKeys', [
            'name' => 'Key '.$this->ids->next()->value,
            'expiresAt' => CarbonImmutable::now()->addDays(30)->utc()->format('Y-m-d\TH:i:s\Z'),
            'permissions' => [Permission::EventsSessionView, Permission::EventsSessionCancel, Permission::EventsSessionCreate, Permission::EventsSessionEdit, Permission::EventsSessionPublish, Permission::EventsSessionRepeat, Permission::EventsSessionAreaView, Permission::EventsSessionChangeRequestListView, Permission::EventsSessionPublisherEdit->value],
        ], $admin)->assertStatus(201)->json('key');

        return ['MH-Integration-Key' => (string) $key];
    }
}
