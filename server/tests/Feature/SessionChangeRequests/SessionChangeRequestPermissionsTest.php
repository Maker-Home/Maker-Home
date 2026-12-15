<?php

declare(strict_types=1);

namespace Tests\Feature\SessionChangeRequests;

use App\Contracts\Authorizer;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Permission;
use App\Enums\CredentialType;
use App\Enums\SessionChangeRequests\SessionChangeRequestType;
use App\Models\SessionChangeRequests\SessionChangeRequest;
use App\Models\Sessions\Session;
use App\Services\SessionChangeRequests\SessionChangeRequests;
use App\Services\Sessions\SessionInstructors;
use App\Services\Sessions\SessionRepository;
use App\Support\Api\Caller;
use App\Support\Refusal;
use App\Support\SessionChangeRequests\SessionChangeRequestAsk;
use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;

/**
 * Who may ask for a class to be moved or canceled, and who may decide (docs/design.md EVT-11, PRM-12,
 * PRM-15, SEC-2): the critical test set. An instructor of the class asks; an instructor of another class of
 * the same program, one whose right over the session is over, one with no live second factor, a personal
 * token and a key are refused. An admin who holds the deciding decides; one who holds every other permission
 * of sessions, and the instructor themselves, with or without a role that does not decide, are refused;
 * deciding is for a person, so a key that manages sessions decides nothing and a decided request names who
 * decided it. An instructor lists only the requests they asked, and withdraws only their own; one request
 * is read by an admin who reads them all and by its asker alone; and the list of every request is an
 * admin's. A person taken off the class has their waiting request withdrawn, and asks nothing once off.
 */
final class SessionChangeRequestPermissionsTest extends SessionChangeRequestsTestCase
{
    /** What an admin who runs sessions and decides change requests holds. */
    private const array EVENTS_ADMIN = [Permission::EventsSessionChangeRequestApprove, Permission::EventsSessionChangeRequestDecline, Permission::EventsSessionChangeRequestView, Permission::EventsSessionChangeRequestListView, Permission::EventsSessionView, Permission::EventsSessionEdit, Permission::EventsSessionCancel, Permission::EventsSessionCreate, Permission::EventsSessionPublish, Permission::EventsSessionPublisherView, Permission::MembersPersonView, Permission::MembersPersonPhotoView];

    public function test_an_instructor_of_the_class_asks_and_the_request_waits(): void
    {
        [$session, $teacher] = $this->taughtClass();
        [, $as] = $this->signedIn(person: $teacher);

        $response = $this->ask($session, ['type' => 'cancel', 'reason' => 'I have to be away.'], $as)->assertStatus(201);

        $response->assertJsonPath('type', 'cancel')->assertJsonPath('state', 'pending')->assertJsonPath('session.id', $session->public_id)
            ->assertJsonPath('requestedBy.id', $teacher->public_id)->assertJsonPath('reason', 'I have to be away.');
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $stored = $this->stored(SessionChangeRequest::class)->where('public_id', (string) $response->json('id'))->sole();
        $this->assertSame([$session->id, $teacher->id, 'pending'], [$stored->session_id, $stored->requested_by_person_id, $stored->state->value]);
    }

    public function test_another_classes_instructor_one_whose_right_is_over_no_live_second_factor_a_personal_token_and_a_key_are_refused(): void
    {
        [$session, $teacher] = $this->taughtClass();
        [, $siblingTeacher] = $this->taughtClass(programId: $this->programOf($session)->public_id);
        [, $asOther] = $this->signedIn(person: $siblingTeacher);
        $lapsed = $this->callers->signedIn($teacher, secondFactor: false)['headers'];
        $body = ['type' => 'cancel', 'reason' => 'I have to be away.'];
        $before = $this->stored(SessionChangeRequest::class)->count();

        $this->answered($this->ask($session, $body, $asOther), 403, 'another class of the program')->assertJsonPath('error.code', 'permissionMissing');
        $this->answered($this->ask($session, $body, $lapsed), 403, 'no live second factor')->assertJsonPath('error.code', 'secondFactorNeeded');
        $this->assertStringContainsString('ask for a change to a class you teach', (string) $this->ask($session, $body, $lapsed)->json('error.message'));
        $key = new Caller(CredentialType::IntegrationKey, integrationKeyId: $this->unknownId());
        $this->assertInstanceOf(Refusal::class, $this->app->make(Authorizer::class)->checkRecord($key, Permission::EventsSessionChangeRequestMineCreate, $session));

        [$over, $overTeacher] = $this->taughtClass(1);
        $this->travelTo($over->ends_at->addMinute());
        [, $asOver] = $this->signedIn(person: $overTeacher);
        $this->callOperationFromRead('POST', '/api/v1/sessions/'.$over->public_id.'/submitAttendance', headers: $asOver)->assertStatus(200);
        $this->answered($this->ask($over, $body, $asOver), 403, 'over, with attendance submitted')->assertJsonPath('error.code', 'permissionMissing');
        $this->travelBack();

        [$canceled, $canceledTeacher] = $this->taughtClass();
        $this->assertInstanceOf(Session::class, $this->app->make(SessionRepository::class)->cancel($canceled, 'The room flooded.'));
        $this->answered($this->ask($canceled, $body, $this->signedIn(person: $canceledTeacher)[1]), 403, 'a canceled class')->assertJsonPath('error.code', 'permissionMissing');
        $this->assertSame($before, $this->stored(SessionChangeRequest::class)->count());
    }

    public function test_an_admin_who_holds_the_deciding_decides_and_one_with_every_other_events_permission_and_the_instructor_are_refused(): void
    {
        [$session, $teacher] = $this->taughtClass();
        [, $asTeacher] = $this->signedIn(person: $teacher);
        $id = (string) $this->ask($session, ['type' => 'cancel', 'reason' => 'I have to be away.'], $asTeacher)->json('id');
        [, $editor] = $this->signedIn(self::everyPermissionOf([Area::Events], [Permission::EventsSessionChangeRequestApprove, Permission::EventsSessionChangeRequestDecline]));
        [, $teacherWithRole] = $this->signedIn([Permission::EventsSessionSubmitAttendance, Permission::EventsAttendanceEdit, Permission::EventsCheckInDelete, Permission::EventsCheckInEdit], person: $teacher);

        foreach (['an admin with every other permission of events' => $editor, 'the instructor' => $asTeacher, 'the instructor with a role that does not decide' => $teacherWithRole] as $who => $as) {
            $this->answered($this->approve($id, $as), 403, $who.' approving')->assertJsonPath('error.code', 'permissionMissing');
            $this->answered($this->decline($id, $as), 403, $who.' declining')->assertJsonPath('error.code', 'permissionMissing');
        }
        $this->assertNull($this->stored(Session::class)->whereKey($session->id)->sole()->canceled_at);

        $this->approve($id, $this->sessionsAdmin())->assertStatus(200)->assertJsonPath('state', 'approved');
        $this->assertNotNull($this->stored(Session::class)->whereKey($session->id)->sole()->canceled_at);
        $this->answered($this->decline($id, $this->sessionsAdmin()), 409, 'decided already')->assertJsonPath('error.code', 'changeRequestDecided');
    }

    public function test_an_instructor_lists_and_withdraws_only_their_own(): void
    {
        [$session, $first] = $this->taughtClass();
        $second = $this->people->withSignIn();
        $this->teach($session, [$first, $second]);
        [, $asFirst] = $this->signedIn(person: $first);
        [, $asSecond] = $this->signedIn(person: $second);
        $firstId = (string) $this->ask($session, ['type' => 'cancel', 'reason' => 'I have to be away.'], $asFirst)->assertStatus(201)->json('id');
        $this->answered($this->callOperationFromRead('DELETE', '/api/v1/sessionChangeRequests/'.$firstId, headers: $asSecond), 403, 'another instructor withdrawing')->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperationFromRead('DELETE', '/api/v1/sessionChangeRequests/'.$firstId, headers: $asFirst)->assertStatus(200)->assertJsonPath('state', 'withdrawn');
        $secondId = (string) $this->ask($session, $this->moveBody($session), $asSecond)->assertStatus(201)->json('id');

        $listed = fn (array $as): array => array_map(static fn (array $item): string => (string) $item['id'], (array) $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id.'/changeRequests', headers: $as)->assertStatus(200)->json('items'));

        $this->assertSame([$firstId], $listed($asFirst));
        $this->assertSame([$secondId], $listed($asSecond));
        $this->assertSame([$secondId, $firstId], $listed($this->sessionsAdmin()));
    }

    public function test_a_person_taken_off_the_class_has_their_waiting_request_withdrawn_and_asks_nothing_more(): void
    {
        [$session, $first] = $this->taughtClass();
        $second = $this->people->withSignIn();
        $this->teach($session, [$first, $second]);
        $id = (string) $this->ask($session, ['type' => 'cancel', 'reason' => 'I have to be away.'], $this->signedIn(person: $first)[1])->assertStatus(201)->json('id');

        $this->assertTrue($this->app->make(SessionInstructors::class)->set($session, [$second]));

        $stored = $this->stored(SessionChangeRequest::class)->where('public_id', $id)->sole();
        $this->assertSame(['withdrawn', null], [$stored->state->value, $stored->decided_by_person_id]);
        $this->assertSame([], $this->noticesOf($id), 'Nothing is sent for it.');
        $this->ask($session, $this->moveBody($session), $this->signedIn(person: $second)[1])->assertStatus(201);
        $asked = $this->app->make(SessionChangeRequests::class)->request($session, $first, new SessionChangeRequestAsk(SessionChangeRequestType::Cancel, 'I have to be away.'));
        $this->assertInstanceOf(Refusal::class, $asked, 'Who teaches is asked again once the class is locked.');
        $this->assertSame('permissionMissing', $asked->code->value);
    }

    public function test_deciding_is_for_a_person_so_a_key_that_manages_events_decides_nothing_and_a_decision_names_who_made_it(): void
    {
        [$session, $teacher] = $this->taughtClass();
        $id = (string) $this->ask($session, ['type' => 'cancel', 'reason' => 'I have to be away.'], $this->signedIn(person: $teacher)[1])->json('id');
        $key = $this->sessionsKey();

        $this->answered($this->approve($id, $key), 403, 'a key approving')->assertJsonPath('error.code', 'permissionMissing');
        $this->answered($this->decline($id, $key), 403, 'a key declining')->assertJsonPath('error.code', 'permissionMissing');
        $this->assertSame('pending', $this->stored(SessionChangeRequest::class)->where('public_id', $id)->sole()->state->value);

        [$admin, $as] = $this->signedIn(self::EVENTS_ADMIN);
        $this->decline($id, $as)->assertStatus(200)->assertJsonPath('decidedBy.id', $admin->public_id);
        $this->assertSame($admin->id, $this->stored(SessionChangeRequest::class)->where('public_id', $id)->sole()->decided_by_person_id);
    }

    public function test_one_request_is_read_by_an_admin_and_by_its_asker_and_by_nobody_else(): void
    {
        [$session, $first] = $this->taughtClass();
        $second = $this->people->withSignIn();
        $this->teach($session, [$first, $second]);
        $id = (string) $this->ask($session, $this->moveBody($session), $this->signedIn(person: $first)[1])->assertStatus(201)->json('id');
        $read = fn (array $as): TestResponse => $this->callOperation('GET', '/api/v1/sessionChangeRequests/'.$id, headers: $as);

        $asker = $read($this->signedIn(person: $first)[1])->assertStatus(200)->assertJsonPath('id', $id)->assertJsonPath('requestedBy.id', $first->public_id)->assertJsonPath('move.endsAt', self::iso($session->ends_at->addDays(7)));
        $this->assertStringContainsString('no-store', (string) $asker->headers->get('Cache-Control'));
        $read($this->sessionsAdmin())->assertStatus(200)->assertJsonPath('id', $id);
        $this->answered($read($this->signedIn(person: $second)[1]), 403, 'another instructor of the class')->assertJsonPath('error.code', 'permissionMissing');
        $this->answered($read($this->signedIn(person: $this->member(null))[1]), 403, 'a member who does not teach it')->assertJsonPath('error.code', 'permissionMissing');
        $this->answered($this->callOperation('GET', '/api/v1/sessionChangeRequests/'.$this->unknownId()->value, headers: $this->sessionsAdmin()), 404, 'an id that names nothing');
    }

    public function test_the_list_of_every_request_is_an_admins_who_runs_events_and_filters_by_state(): void
    {
        [$session, $teacher] = $this->taughtClass();
        [, $asTeacher] = $this->signedIn(person: $teacher);
        $waiting = (string) $this->ask($session, ['type' => 'cancel', 'reason' => 'I have to be away.'], $asTeacher)->json('id');
        [$other, $otherTeacher] = $this->taughtClass();
        $declined = (string) $this->ask($other, ['type' => 'cancel', 'reason' => 'I have to be away.'], $this->signedIn(person: $otherTeacher)[1])->json('id');
        $this->decline($declined, $this->sessionsAdmin())->assertStatus(200);
        $listed = fn (string $state): array => array_map(static fn (array $item): string => (string) $item['id'], (array) $this->callOperation('GET', '/api/v1/sessionChangeRequests?state='.$state.'&limit=200', headers: $this->sessionsAdmin())->assertStatus(200)->json('items'));

        $this->answered($this->callOperation('GET', '/api/v1/sessionChangeRequests', headers: $asTeacher), 403, 'an instructor')->assertJsonPath('error.code', 'permissionMissing');
        $this->answered($this->callOperation('GET', '/api/v1/sessionChangeRequests', headers: $this->signedIn(self::everyPermissionOf([Area::Events], [Permission::EventsSessionChangeRequestListView]))[1]), 403, 'an admin with every other permission of events');
        $this->assertContains($waiting, $listed('pending'));
        $this->assertNotContains($declined, $listed('pending'));
        $this->assertContains($declined, $listed('declined'));
    }

    /**
     * The header of an integration key that manages sessions.
     *
     * @return array<string, string>
     */
    private function sessionsKey(): array
    {
        [, $admin] = $this->signedIn([Permission::SystemIntegrationKeyCreate, Permission::SystemIntegrationKeyDelete, Permission::SystemIntegrationKeyEdit, Permission::SystemIntegrationKeyReplace, Permission::EventsSessionCancel, Permission::EventsSessionCreate, Permission::EventsSessionEdit, Permission::EventsSessionPublish, Permission::EventsSessionRepeat, Permission::EventsSessionAreaView, Permission::EventsSessionChangeRequestListView, Permission::EventsSessionPublisherEdit]);
        $key = $this->callOperationFromRead('POST', '/api/v1/integrationKeys', [
            'name' => 'Key '.$this->unknownId()->value,
            'expiresAt' => CarbonImmutable::now()->addDays(30)->utc()->format('Y-m-d\TH:i:s\Z'),
            'permissions' => [Permission::EventsSessionCancel, Permission::EventsSessionCreate, Permission::EventsSessionEdit, Permission::EventsSessionPublish, Permission::EventsSessionRepeat, Permission::EventsSessionAreaView, Permission::EventsSessionChangeRequestListView, Permission::EventsSessionPublisherEdit->value],
        ], $admin)->assertStatus(201)->json('key');

        return ['MH-Integration-Key' => (string) $key];
    }
}
