<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\Authorizer;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\CredentialType;
use App\Enums\Sessions\SessionRegistration;
use App\Models\Programs\Program;
use App\Models\Registrations\WalkInCode;
use App\Models\Sessions\Session;
use App\Services\Sessions\SessionInstructors;
use App\Services\Sessions\SessionRepository;
use App\Support\Api\Caller;
use App\Support\RateLimits\RateLimitSettings;
use App\Support\Refusal;
use Tests\Support\Database\CountsStatements;

/**
 * Who may make a walk-in code: an instructor of the class with a live second factor, with an instructor of another
 * class, a role alone, a personal token, a key and a person taken off the class refused, and every press for a class
 * canceled, a draft, private or submitted refused (EVT-40, EVT-11, PRM-12, PRM-15, SEC-2, SEC-7).
 */
final class WalkInCodePermissionsTest extends WalkInCodesTestCase
{
    use CountsStatements;

    public function test_a_page_of_four_codes_of_four_instructors_costs_the_statements_of_one_for_an_instructor_of_the_class(): void
    {
        [$session, $teacher] = $this->taughtClass();
        $makers = [$this->people->withSignIn(), $this->people->withSignIn(), $this->people->withSignIn(), $this->people->withSignIn()];
        $this->teach($session, [$teacher, ...$makers]);
        $this->press($session, $this->signedIn(person: $makers[0])[1])->assertStatus(201);
        [, $as] = $this->signedIn(person: $teacher);
        $page = fn (int $limit): \Closure => fn (): mixed => $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id.'/walkInCodes?limit='.$limit, headers: $as)->assertStatus(200);
        $page(1)()->assertJsonCount(1, 'items');
        $one = $this->statementCount($page(1));
        foreach (array_slice($makers, 1) as $maker) {
            $this->press($session, $this->signedIn(person: $maker)[1])->assertStatus(201);
        }

        $this->assertCount(4, array_unique(array_column(array_column((array) $page(4)()->json('items'), 'createdBy'), 'id')), 'Four codes, each made by an instructor of their own.');
        $this->assertSame($one, $this->statementCount($page(4)));
    }

    public function test_an_instructor_of_the_class_with_a_live_second_factor_makes_a_code_shown_once(): void
    {
        [$session, $teacher] = $this->taughtClass();
        [, $as] = $this->signedIn(person: $teacher);

        $made = $this->press($session, $as)->assertStatus(201)->assertJsonPath('sessionId', $session->public_id)->assertJsonPath('status', 'open');
        $this->assertStringContainsString('no-store', (string) $made->headers->get('Cache-Control'));
        $secret = (string) $made->json('secret');
        $this->assertGreaterThanOrEqual(43, strlen($secret), '256 random bits.');
        $stored = $this->stored(WalkInCode::class)->where('public_id', (string) $made->json('id'))->sole();
        $this->assertSame([$session->id, $teacher->id], [$stored->session_id, $stored->made_by_person_id]);
        $this->assertNotSame($secret, $stored->secret_fingerprint);
        $this->assertEqualsWithDelta(600, $stored->created_at->diffInSeconds($stored->expires_at), 1, 'Ten minutes.');

        $read = $this->read((string) $made->json('id'), $secret)->assertStatus(200)->assertJsonPath('status', 'open');
        $this->assertNull($read->json('secret'), 'The secret is given by the press alone.');
        $this->assertNull($read->json('createdBy'));
        $this->listed($session, $as)->assertStatus(200)->assertJsonPath('items.0.id', $made->json('id'))->assertJsonPath('items.0.status', 'open')->assertJsonMissingPath('items.0.secret');
    }

    public function test_another_classes_instructor_a_role_alone_no_live_second_factor_a_personal_token_and_a_key_are_refused(): void
    {
        [$session, $teacher] = $this->taughtClass();
        [, $otherTeacher] = $this->taughtClass();
        [, $asOther] = $this->signedIn(person: $otherTeacher);
        [, $admin] = $this->signedIn([Permission::EventsSessionCancel, Permission::EventsSessionCreate, Permission::EventsSessionEdit, Permission::EventsSessionPublish, Permission::EventsSessionRepeat, Permission::EventsSessionAreaView, Permission::EventsSessionChangeRequestListView, Permission::EventsSessionPublisherEdit, Permission::EventsSessionSubmitAttendance, Permission::EventsAttendanceEdit, Permission::EventsCheckInDelete, Permission::EventsCheckInEdit, Permission::EventsRosterView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::EventsCheckInCreate, Permission::EventsRegistrationSearchView, Permission::EventsSessionView, Permission::EventsCheckInSignatureRequestCreate]);
        $lapsed = $this->callers->signedIn($teacher, secondFactor: false)['headers'];
        $before = $this->stored(WalkInCode::class)->count();

        $this->answered($this->press($session, $asOther), 403, 'an instructor of another class')->assertJsonPath('error.code', 'permissionMissing');
        $this->answered($this->press($session, $admin), 403, 'an admin with a role alone')->assertJsonPath('error.code', 'permissionMissing');
        $this->answered($this->press($session, $lapsed), 403, 'no live second factor')->assertJsonPath('error.code', 'secondFactorNeeded');
        $this->assertStringContainsString('add a walk-in to an event you teach', (string) $this->press($session, $lapsed)->json('error.message'));
        $key = new Caller(CredentialType::IntegrationKey, integrationKeyId: $this->unknownId());
        $this->assertInstanceOf(Refusal::class, $this->app->make(Authorizer::class)->checkRecord($key, Permission::EventsWalkInCodeMineCreate, $session));
        $this->assertSame($before, $this->stored(WalkInCode::class)->count(), 'Nothing refused is stored.');
    }

    public function test_a_person_taken_off_the_class_makes_nothing_more(): void
    {
        [$session, $teacher] = $this->taughtClass();
        $other = $this->people->withSignIn();
        $this->teach($session, [$teacher, $other]);
        [, $as] = $this->signedIn(person: $teacher);
        $this->press($session, $as)->assertStatus(201);

        $this->assertTrue($this->app->make(SessionInstructors::class)->set($session, [$other]));

        $this->answered($this->press($session, $as), 403, 'taken off the class')->assertJsonPath('error.code', 'permissionMissing');
        $this->answered($this->listed($session, $as), 403, 'taken off, listing')->assertJsonPath('error.code', 'permissionMissing');
        $this->assertSame(1, $this->stored(WalkInCode::class)->where('session_id', $session->id)->count());
    }

    public function test_a_class_canceled_a_draft_private_or_not_registered_for_here_gives_no_code(): void
    {
        $cases = [
            'canceled' => function (int $key): void {
                $this->assertNotInstanceOf(Refusal::class, $this->app->make(SessionRepository::class)->cancel($this->stored(Session::class)->whereKey($key)->sole(), 'The room flooded.'));
            },
            'a draft' => function (int $key): void {
                $this->byHand(Session::class, $key, ['published_at' => null]);
            },
            'not registered for here' => function (int $key): void {
                $this->byHand(Program::class, $this->stored(Session::class)->whereKey($key)->sole()->program_id, ['registration' => SessionRegistration::None]);
            },
        ];
        foreach ($cases as $what => $make) {
            [$session, $teacher] = $this->taughtClass();
            $make($session->id);
            $this->answered($this->press($session, $this->signedIn(person: $teacher)[1]), 403, $what)->assertJsonPath('error.code', 'permissionMissing');
            $this->assertSame(0, $this->stored(WalkInCode::class)->where('session_id', $session->id)->count(), $what);
        }

        [$private, $teacher] = $this->taughtClass();
        $this->byHand(Session::class, $private->id, ['published_at' => null, 'private' => true]);
        $this->answered($this->press($private, $this->signedIn(person: $teacher)[1]), 422, 'private')->assertJsonPath('error.code', 'registrationNotHere');
        $this->assertSame(0, $this->stored(WalkInCode::class)->where('session_id', $private->id)->count());
    }

    public function test_a_class_with_its_attendance_submitted_gives_no_code(): void
    {
        [$session, $teacher] = $this->taughtClass();
        $this->travelTo($session->starts_at->addMinutes(5));
        [, $as] = $this->signedIn(person: $teacher);
        $this->callOperationFromRead('POST', '/api/v1/sessions/'.$session->public_id.'/submitAttendance', headers: $as)->assertStatus(200);

        $this->answered($this->press($session, $as), 409, 'submitted while the class runs')->assertJsonPath('error.code', 'attendanceSubmitted');
        $this->travelTo($session->ends_at->addMinute());
        $this->answered($this->press($session, $this->signedIn(person: $teacher)[1]), 403, 'submitted and over')->assertJsonPath('error.code', 'permissionMissing');
        $this->assertSame(0, $this->stored(WalkInCode::class)->where('session_id', $session->id)->count());
        $this->travelBack();
    }

    public function test_codes_made_are_counted_and_a_refused_call_is_not(): void
    {
        $this->settings->set(RateLimitSettings::perSource(RateLimitClass::WalkInCode), 2);
        $this->assertSame('rateLimitWalkInCodePerHour', RateLimitSettings::perSource(RateLimitClass::WalkInCode));
        [$session, $teacher] = $this->taughtClass();
        [, $as] = $this->signedIn(person: $teacher);
        [$private] = $this->taughtClass();
        $this->teach($private, [$teacher]);
        $this->byHand(Session::class, $private->id, ['published_at' => null, 'private' => true]);

        $this->press($private, $as)->assertStatus(422);
        $this->press($private, $as)->assertStatus(422);
        $this->press($session, $as)->assertStatus(201);
        $this->press($session, $as)->assertStatus(201);
        $refused = $this->press($session, $as)->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
        $this->assertGreaterThan(60, (int) $refused->headers->get('Retry-After'), 'The wait is what is left of the hour.');
        $this->assertSame(2, $this->stored(WalkInCode::class)->where('session_id', $session->id)->count());
        [$other, $otherTeacher] = $this->taughtClass();
        $this->press($other, $this->signedIn(person: $otherTeacher)[1])->assertStatus(201);
    }
}
