<?php

declare(strict_types=1);

namespace Tests\Feature\Sessions;

use App\Contracts\People\HouseholdRepository;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Permission;
use App\Models\People\Household;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Models\Sessions\Session;
use App\Models\Sessions\SessionInstructor;
use App\Services\Registrations\AttendanceSubmissions;
use App\Services\Sessions\SessionInstructors;
use App\Support\ActedBy;
use App\Support\Refusal;
use App\Support\Sessions\CategoryDetails;
use Illuminate\Support\Facades\DB;

/**
 * Who teaches an event (docs/design.md EVT-11, POR-12, EVT-2, CERT-11): an admin who manages events sets
 * them whole, eight at most, a class's from its program's list and an event with no program's from anyone the
 * admin may see; the change is audited and answered on the managed event; a class's
 * page names its instructors to everyone who may read it whole and leaves them out of the short answer; the
 * calendar lists only what one person teaches when asked; each event says whether the caller may take its
 * attendance; and the read of who is calling says whether the person teaches and whether they are on a
 * family account.
 */
final class SessionInstructorsTest extends SessionsTestCase
{
    public function test_who_teaches_an_event_is_set_whole_answered_on_the_event_audited_and_a_setting_that_changes_nothing_writes_nothing(): void
    {
        [$admin, $as] = $this->namingAdmin();
        $session = $this->aClass();
        $first = $this->people->person(name: 'Avery Example');
        $second = $this->people->person(name: 'Blake Example');
        $this->onProgramList($session, [$first, $second]);
        $path = '/api/v1/sessions/'.$session->public_id.'/instructors';

        $response = $this->callOperationFromRead('PUT', $path, ['personIds' => [$second->public_id, $first->public_id]], $as)->assertStatus(200);

        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $response->assertJsonPath('id', $session->public_id)
            ->assertJsonPath('instructors', [['id' => $first->public_id, 'name' => 'Avery Example', 'photoUrl' => null], ['id' => $second->public_id, 'name' => 'Blake Example', 'photoUrl' => null]]);
        $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $as)->assertStatus(200)->assertJsonPath('instructors', $response->json('instructors'));
        $this->assertSame(2, DB::table('audit_entries')->where('operation_id', 'setSessionInstructors')->where('actor_person_id', $admin->public_id)->where('action', 'created')->count());

        $before = DB::table('audit_entries')->count();
        $this->callOperationFromRead('PUT', $path, ['personIds' => [$first->public_id, $second->public_id]], $as)->assertStatus(200);
        $this->assertSame($before, DB::table('audit_entries')->count(), 'The same people in another order write nothing.');

        $this->callOperationFromRead('PUT', $path, ['personIds' => [$second->public_id]], $as)->assertStatus(200)->assertJsonPath('instructors', [['id' => $second->public_id, 'name' => 'Blake Example', 'photoUrl' => null]]);
        $this->callOperationFromRead('PUT', $path, ['personIds' => []], $as)->assertStatus(200)->assertJsonPath('instructors', []);
        $this->assertSame(0, $this->stored(SessionInstructor::class)->where('session_id', $session->id)->count());
    }

    public function test_a_person_not_on_record_more_than_eight_a_canceled_event_and_an_undeclared_field_are_refused_and_nothing_is_written(): void
    {
        [, $as] = $this->namingAdmin();
        $session = $this->aClass();
        $path = '/api/v1/sessions/'.$session->public_id.'/instructors';
        $someone = $this->people->person();
        $this->onProgramList($session, [$someone]);

        $this->callOperationFromRead('PUT', $path, ['personIds' => [$someone->public_id, $this->unknownId()->value]], $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference')->assertJsonPath('error.fields', ['personIds.1' => 'Nothing with this id could be found.']);
        $nine = array_map(fn (int $n): string => $this->people->person()->public_id, range(1, 9));
        $this->callOperationFromRead('PUT', $path, ['personIds' => $nine], $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->callOperationFromRead('PUT', $path, ['personIds' => [$someone->public_id], 'note' => 'x'], $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->assertSame(0, $this->stored(SessionInstructor::class)->where('session_id', $session->id)->count());

        $this->callOperationFromRead('POST', '/api/v1/sessions/'.$session->public_id.'/cancel', ['reason' => 'The room flooded.'], $as)->assertStatus(200);
        $this->callOperationFromRead('PUT', $path, ['personIds' => [$someone->public_id]], $as)->assertStatus(409)->assertJsonPath('error.code', 'sessionCanceled');
        $this->assertFalse($this->stored(SessionInstructor::class)->where('session_id', $session->id)->exists());
    }

    public function test_a_class_takes_a_person_on_its_program_list_refuses_one_not_on_it_keeps_one_named_already_and_an_event_with_no_program_takes_anyone(): void
    {
        [, $as] = $this->namingAdmin();
        $session = $this->aClass();
        $path = '/api/v1/sessions/'.$session->public_id.'/instructors';
        $listed = $this->people->person(name: 'Avery Example');
        $other = $this->people->person(name: 'Dana Ruiz');
        $this->onProgramList($session, [$listed]);

        $this->callOperationFromRead('PUT', $path, ['personIds' => [$listed->public_id]], $as)->assertStatus(200);
        $program = $this->stored(Program::class)->whereKey($session->program_id)->firstOrFail();
        $this->callOperationFromRead('PUT', $path, ['personIds' => [$listed->public_id, $other->public_id]], $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'notProgramInstructor')
            ->assertJsonPath('error.message', "Dana Ruiz is not an instructor of {$program->name}.")
            ->assertJsonPath('error.fields', ['personIds.1' => "Not an instructor of {$program->name}."]);
        $this->assertSame([$listed->id], $this->stored(SessionInstructor::class)->where('session_id', $session->id)->pluck('person_id')->all());

        [, $programAdmin] = $this->signedIn([Permission::EventsProgramCreate, Permission::EventsProgramDelete, Permission::EventsProgramEdit, Permission::EventsProgramInstructorCreate, Permission::EventsProgramInstructorDelete, Permission::CertificationsCertificationHoldingRevoke, Permission::MembersPersonView]);
        $this->callOperationFromRead('DELETE', '/api/v1/programs/'.$program->public_id.'/instructors/'.$listed->public_id, headers: $programAdmin)->assertStatus(204);
        $this->assertTrue($this->stored(SessionInstructor::class)->where('session_id', $session->id)->where('person_id', $listed->id)->exists(), 'Taken off the program, they stay on its class.');
        $this->callOperationFromRead('PUT', $path, ['personIds' => [$listed->public_id, $other->public_id]], $as)->assertStatus(422)->assertJsonPath('error.fields', ['personIds.1' => "Not an instructor of {$program->name}."]);
        $this->callOperationFromRead('PUT', $path, ['personIds' => [$listed->public_id]], $as)->assertStatus(200)->assertJsonPath('instructors.0.id', $listed->public_id);

        $general = $this->sessions->event('A draft meetup', [$this->ground->category()], self::elsewhere(), $this->at(3), publish: false);
        $this->callOperationFromRead('PUT', '/api/v1/sessions/'.$general->public_id.'/instructors', ['personIds' => [$other->public_id]], $as)->assertStatus(200);
    }

    public function test_a_person_the_caller_may_not_see_is_answered_as_nobody_unless_they_teach_the_event_already(): void
    {
        [, $as] = $this->admin();
        $session = $this->aClass();
        $path = '/api/v1/sessions/'.$session->public_id.'/instructors';
        $unseen = $this->people->person(name: 'Hidden Example');
        $this->onProgramList($session, [$unseen]);

        $hidden = $this->callOperationFromRead('PUT', $path, ['personIds' => [$unseen->public_id]], $as)->assertStatus(422);
        $nobody = $this->callOperationFromRead('PUT', $path, ['personIds' => [$this->unknownId()->value]], $as)->assertStatus(422);
        $this->assertSame($nobody->json('error'), $hidden->json('error'));
        $this->assertStringNotContainsString('Hidden Example', (string) $hidden->getContent());
        $this->assertFalse($this->stored(SessionInstructor::class)->where('session_id', $session->id)->exists());

        $this->teach($session, [$unseen]);
        $this->callOperationFromRead('PUT', $path, ['personIds' => [$unseen->public_id]], $as)->assertStatus(200);
        $this->assertSame([$unseen->id], $this->stored(SessionInstructor::class)->where('session_id', $session->id)->pluck('person_id')->all());
    }

    public function test_the_one_writer_refuses_more_than_eight(): void
    {
        $session = $this->aClass();
        $nine = array_map(fn (int $n): Person => $this->people->person(), range(1, 9));

        $refused = $this->app->make(SessionInstructors::class)->set($session, $nine);
        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame('invalidArgument', $refused->code->value);
        $this->assertFalse($this->stored(SessionInstructor::class)->where('session_id', $session->id)->exists());
    }

    public function test_a_caller_who_does_not_manage_events_is_refused(): void
    {
        [, $viewer] = $this->signedIn([Permission::EventsSessionView, Permission::EventsSessionPublisherView]);
        $session = $this->aClass();

        $this->callOperationFromRead('PUT', '/api/v1/sessions/'.$session->public_id.'/instructors', ['personIds' => [$this->people->person()->public_id]], $viewer)
            ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertSame(0, $this->stored(SessionInstructor::class)->where('session_id', $session->id)->count());
    }

    public function test_a_class_page_names_its_instructors_to_everyone_who_may_read_it_whole_and_the_short_answer_leaves_them_out(): void
    {
        $category = $this->ground->category();
        $open = $this->aClass($category);
        $forMembers = $this->sessions->membersClass($this->ground->area(), $category, $this->ground->membersProgram($this->money(0)), $this->at(4));
        $teacher = $this->people->person(name: 'Casey Example');
        $this->teach($open, [$teacher]);
        $this->teach($forMembers, [$teacher]);
        [, $nonmember] = $this->signedIn();
        $named = [['id' => $teacher->public_id, 'name' => 'Casey Example', 'photoUrl' => null]];

        $this->callOperation('GET', '/api/v1/sessions/'.$open->public_id)->assertStatus(200)->assertJsonPath('instructors', $named);
        $this->callOperation('GET', '/api/v1/sessions/'.$open->public_id, headers: $nonmember)->assertStatus(200)->assertJsonPath('instructors', $named);
        $short = $this->callOperation('GET', '/api/v1/sessions/'.$forMembers->public_id, headers: $nonmember)->assertStatus(200)->assertJsonPath('whole', false);
        $this->assertArrayNotHasKey('instructors', (array) $short->json());
        $this->assertStringNotContainsString('Casey Example', (string) $short->getContent());
        $listed = $this->callOperation('GET', '/api/v1/sessions?'.$this->span($category->id))->assertStatus(200);
        $listed->assertJsonPath('items.0.instructors', $named);
        $this->callOperation('GET', '/api/v1/sessions/'.$this->aClass($category)->public_id)->assertStatus(200)->assertJsonPath('instructors', []);
    }

    public function test_the_calendar_lists_only_the_events_a_person_teaches_when_asked(): void
    {
        $category = $this->ground->category();
        $first = $this->aClass($category, 2);
        $second = $this->aClass($category, 5);
        $this->aClass($category, 8);
        $teacher = $this->people->person();
        $this->teach($first, [$teacher]);
        $this->teach($second, [$teacher, $this->people->person()]);

        $this->assertSame([$first->public_id, $second->public_id], $this->listed($this->span($category->id).'&instructorId='.$teacher->public_id));
        $this->assertSame([], $this->listed($this->span($category->id).'&instructorId='.$this->people->person()->public_id));
        $this->assertSame([], $this->listed($this->span($category->id).'&instructorId='.$this->unknownId()->value));
    }

    public function test_each_event_says_whether_the_caller_may_take_its_attendance(): void
    {
        $category = $this->ground->category();
        $own = $this->aClass($category, 2);
        $sibling = $this->aClass($category, 5);
        $teacher = $this->people->withSignIn();
        $this->teach($own, [$teacher]);
        [, $asTeacher] = $this->signedIn(person: $teacher);
        [, $asMember] = $this->signedIn();
        [, $asAdmin] = $this->signedIn([Permission::EventsSessionSubmitAttendance, Permission::EventsAttendanceEdit, Permission::EventsCheckInDelete, Permission::EventsCheckInEdit]);
        $mine = fn (array $headers): array => array_map(static fn (array $item): bool => (bool) $item['yours']['mayTakeAttendance'], (array) $this->callOperation('GET', '/api/v1/sessions?'.$this->span($category->id), headers: $headers)->assertStatus(200)->json('items'));

        $this->callOperation('GET', '/api/v1/sessions/'.$own->public_id, headers: $asTeacher)->assertStatus(200)->assertJsonPath('yours.mayTakeAttendance', true);
        $this->callOperation('GET', '/api/v1/sessions/'.$sibling->public_id, headers: $asTeacher)->assertStatus(200)->assertJsonPath('yours.mayTakeAttendance', false);
        $this->assertSame([true, false], $mine($asTeacher));
        $this->assertSame([false, false], $mine($asMember));
        $this->assertSame([true, true], $mine($asAdmin));
        [, $personal] = $this->signedInWithPersonalToken(person: $teacher);
        $this->callOperation('GET', '/api/v1/sessions/'.$own->public_id, headers: $personal)->assertStatus(200)->assertJsonPath('yours.mayTakeAttendance', true);
    }

    public function test_the_read_of_who_is_calling_says_whether_they_teach_and_whether_they_are_on_a_family_account(): void
    {
        $teacher = $this->people->withSignIn();
        [, $as] = $this->signedIn(person: $teacher);
        $read = fn (): array => [$this->callOperation('GET', '/api/v1/tokens/current', headers: $as)->assertStatus(200)->json('teaching'), $this->callOperation('GET', '/api/v1/tokens/current', headers: $as)->json('onFamilyAccount')];
        $this->assertSame([false, false], $read());

        $draft = $this->sessions->event('A draft', [$this->ground->category()], self::elsewhere(), $this->at(3), publish: false);
        $this->teach($draft, [$teacher]);
        $this->assertSame([false, false], $read(), 'A draft is no class to teach.');

        $session = $this->aClass(null, 3);
        $this->teach($session, [$teacher]);
        $this->assertSame([true, false], $read(), 'A class coming up.');

        $this->travelTo($this->at(3 + 1));
        $this->assertSame([true, false], $read(), 'It has ended, and its attendance is not submitted.');
        $this->assertInstanceOf(Session::class, $this->app->make(AttendanceSubmissions::class)->submit($session, ActedBy::person($teacher)));
        $this->assertSame([false, false], $read(), 'Its attendance is submitted and it has ended.');
        $this->travelBack();

        $this->teach($session, []);
        $this->assertSame([false, false], $read(), 'A person taken off it teaches it no more.');

        $household = $this->app->make(HouseholdRepository::class)->create($teacher);
        $this->assertInstanceOf(Household::class, $household);
        $this->assertSame([false, true], $read());
    }

    /**
     * An admin who manages sessions and may see people's names.
     *
     * @return array{0: Person, 1: array<string, string>}
     */
    private function namingAdmin(): array
    {
        return $this->signedIn([...self::everyPermissionOf([Area::Events]), Permission::MembersPersonView]);
    }

    /**
     * A published session open to everyone, on a day from now, that nobody teaches: its instructor is taken
     * off once it is published.
     *
     * @param  ?CategoryDetails  $category  Its category; a new one when null.
     * @param  int  $days  How many days from now it starts.
     */
    private function aClass(?CategoryDetails $category = null, int $days = 3): Session
    {
        $program = $this->ground->twoPriceProgram($this->money(1000), $this->money(2000), $this->money(0));

        return $this->sessions->withoutInstructors($this->sessions->event('A class', [$category ?? $this->ground->category()], self::elsewhere(), $this->at($days), ['programId' => $program->id]));
    }

    /**
     * Set who teaches a session, as the events part sets it.
     *
     * @param  Session  $session  The session.
     * @param  list<Person>  $people  Who teaches it.
     */
    private function teach(Session $session, array $people): void
    {
        $this->onProgramList($session, $people);
        $this->assertTrue($this->app->make(SessionInstructors::class)->set($session, $people));
    }
}
