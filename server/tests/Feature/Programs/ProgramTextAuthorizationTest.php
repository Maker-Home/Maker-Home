<?php

declare(strict_types=1);

namespace Tests\Feature\Programs;

use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationHolding;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Models\Programs\ProgramPicture;
use App\Services\Programs\ProgramInstructors;
use App\Services\Sessions\SessionInstructors;
use App\Services\Sessions\SessionRepository;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Sessions\InstructorSessionActsTestCase;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * Who may change a program's description and picture (docs/design.md EVT-1, EVT-11, POR-12, PRM-12, SEC-2):
 * the full set, as permissions are. A person on the program's list of instructors changes both with a live
 * second factor, and is refused as for scheduling while it is not; a person taken off the list, a person
 * still on it whose instructor certification expired, a person named on a session of it who is not on its list, an instructor of another program, a registrant and a member
 * are each refused naming a permission, exactly as for a program that does not exist, and change nothing; whoever manages programs
 * changes any program; a personal token of a listed instructor does what its person may, and a key given the
 * permission does it for any program. The text takes the description alone, is audited with its maker, and
 * is announced to exactly the sessiones of the program still shown.
 */
final class ProgramTextAuthorizationTest extends InstructorSessionActsTestCase
{
    public function test_an_instructor_on_the_programs_list_changes_its_description_and_picture(): void
    {
        [$session, $teacher] = $this->taughtClass();
        $program = $this->programOf($session);
        [, $as] = $this->signedIn(person: $teacher);

        $this->allThree($program, $as, 'the instructor');
    }

    public function test_nobody_else_reaches_the_program_and_nothing_is_changed(): void
    {
        [$session, $teacher] = $this->taughtClass();
        $program = $this->programOf($session);
        [$otherSession, $otherTeacher] = $this->taughtClass();
        $named = $this->people->withSignIn();
        $this->assertTrue($this->app->make(ProgramInstructors::class)->add(null, $program, $named));
        $this->assertTrue($this->app->make(SessionInstructors::class)->set($session, [$teacher, $named]));
        $gone = $this->people->withSignIn();
        $this->assertTrue($this->app->make(ProgramInstructors::class)->add(null, $program, $gone));
        [, $admin] = $this->signedIn([Permission::EventsProgramCreate, Permission::EventsProgramDelete, Permission::EventsProgramEdit, Permission::EventsProgramInstructorCreate, Permission::EventsProgramInstructorDelete, Permission::CertificationsCertificationHoldingRevoke, Permission::CertificationsCertificationView, Permission::MembersPersonView]);
        foreach ([$named, $gone] as $off) {
            $this->callOperationFromRead('DELETE', '/api/v1/programs/'.$program->public_id.'/instructors/'.$off->public_id, headers: $admin)->assertStatus(204);
        }
        $registrant = $this->member();
        $this->registered($session, $registrant);
        $cases = [
            'named on a class of it and not on its list' => $this->signedIn(person: $named)[1],
            'taken off its list' => $this->signedIn(person: $gone)[1],
            'an instructor of another program' => $this->signedIn(person: $otherTeacher)[1],
            'a registrant' => $this->signedIn(person: $registrant)[1],
            'a member' => $this->signedIn(person: $this->member())[1],
        ];
        $this->assertContains($named->id, array_map(static fn (Person $person): int => $person->id, $this->app->make(SessionInstructors::class)->of([$session])[$session->id] ?? []), 'Still named on the class.');
        foreach ($cases as $what => $as) {
            $this->assertRefusedForAll($program, $as, $what);
        }
        $this->assertNothingChanged($program);
        $this->assertNotSame($program->id, $otherSession->program_id);
        [, $as] = $this->signedIn(person: $teacher);
        $this->allThree($program, $as, 'the instructor after them');
    }

    public function test_an_instructor_still_on_the_list_whose_certification_expired_is_answered_as_for_no_program(): void
    {
        [$session, $teacher] = $this->taughtClass(30);
        $program = $this->programOf($session);
        $certification = $this->stored(Certification::class)->whereKey($program->instructor_certification_id)->sole();
        [, $admin] = $this->signedIn([Permission::CertificationsCertificationCreate, Permission::CertificationsCertificationDelete, Permission::CertificationsCertificationEdit, Permission::CertificationsCertificationDocumentCreate, Permission::CertificationsCertificationView]);
        $this->callOperationFromRead('PATCH', '/api/v1/certifications/'.$certification->public_id, ['validityDays' => 10, 'renewalOpensDays' => 0], $admin)->assertStatus(200);
        $this->travelTo(now()->addDays(12));
        $this->assertNull($this->stored(CertificationHolding::class)->where('certification_id', $certification->id)->where('person_id', $teacher->id)->sole()->revoked_at, 'Never taken off the list.');
        [, $as] = $this->signedIn(person: $teacher);

        $this->assertRefusedForAll($program, $as, 'expired');
        $this->assertNothingChanged($program);
        $this->travelBack();
    }

    public function test_an_instructor_whose_second_factor_is_not_live_is_refused_as_for_scheduling(): void
    {
        [$session, $teacher] = $this->taughtClass();
        $program = $this->programOf($session);
        $lapsed = $this->callers->signedIn($teacher, secondFactor: false)['headers'];

        $text = $this->answered($this->changeProgramText($program, ['description' => 'New words.'], $lapsed), 403, 'text')->assertJsonPath('error.code', 'secondFactorNeeded');
        $this->assertSame('Verify with your second factor to edit a program you teach, or set one up on the security page if you have none.', $text->json('error.message'));
        $this->answered($this->setProgramPicture($program, $lapsed), 403, 'picture')->assertJsonPath('error.code', 'secondFactorNeeded');
        $this->answered($this->removeProgramPicture($program, $lapsed), 403, 'picture removed')->assertJsonPath('error.code', 'secondFactorNeeded');
        $this->assertNothingChanged($program);
    }

    public function test_whoever_manages_programs_changes_any_program_nobody_teaching_it(): void
    {
        $program = $this->programOf($this->aClass());
        [, $admin] = $this->signedIn([Permission::EventsProgramTextEdit, Permission::EventsProgramView]);

        $this->allThree($program, $admin, 'whoever manages programs');
    }

    public function test_a_personal_token_of_a_listed_instructor_and_a_key_given_the_permission_change_it(): void
    {
        [$session, $teacher] = $this->taughtClass();
        $program = $this->programOf($session);
        // The instructor signs in once, with a second factor, so their powers are live for their personal token.
        $this->signedIn(person: $teacher);
        $token = $this->callers->withPersonalToken($teacher)['headers'];
        $key = KeysAlone::make($this->app, $this->people, [Permission::EventsProgramTextEdit]);
        $another = $this->programOf($this->aClass());

        $this->allThree($program, $token, 'a personal token');
        $this->allThree($another, KeysAlone::headers($key), 'a key, for a program nobody teaches');
        $entry = DB::table('audit_entries')->where('record_public_id', $another->public_id)->orderByDesc('sequence')->first();
        $this->assertNotNull($entry);
        $this->assertSame(['integrationKey', $key->key->public_id, null], [$entry->actor_type, $entry->actor_integration_key_id, $entry->actor_person_id], 'The trail names the key.');
    }

    public function test_the_text_takes_the_description_alone_and_any_other_field_is_refused(): void
    {
        [$session, $teacher] = $this->taughtClass();
        $program = $this->programOf($session);
        [, $as] = $this->signedIn(person: $teacher);
        $before = $this->stored(Program::class)->whereKey($program->id)->sole()->getAttributes();

        $this->changeProgramText($program, ['description' => 'New words.', 'name' => 'Another', 'memberPrice' => ['amount' => 1, 'currency' => 'USD']], $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->changeProgramText($program, [], $as)->assertStatus(400);
        $this->assertSame($before, $this->stored(Program::class)->whereKey($program->id)->sole()->getAttributes(), 'Nothing of the program changed.');

        $this->changeProgramText($program, ['description' => '   '], $as)->assertStatus(200)->assertJsonPath('description', '');
        $this->assertSame('', $this->stored(Program::class)->whereKey($program->id)->sole()->description, 'Spaces alone take the description away.');
    }

    public function test_a_change_is_audited_with_its_maker_and_announced_to_exactly_the_classes_still_shown(): void
    {
        [$soon, $teacher] = $this->taughtClass(1);
        $program = $this->programOf($soon);
        [$later] = $this->taughtClass(10, $program->public_id);
        [$canceled] = $this->taughtClass(12, $program->public_id);
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(SessionRepository::class)->cancel($canceled, 'The room flooded.'));
        $draft = $this->sessions->event('Draft class', [$this->category], null, $this->at(14), ['programId' => $program->public_id], publish: false);
        $general = $this->sessionWithAgeLines([], $this->at(10));
        $this->travelTo($soon->ends_at->addDays(2));
        [, $as] = $this->signedIn(person: $teacher);
        $before = $this->changesAnnounced();

        $this->changeProgramText($program, ['description' => 'Bring closed-toe shoes.'], $as)->assertStatus(200)->assertJsonPath('id', $program->public_id)->assertJsonPath('description', 'Bring closed-toe shoes.');
        $this->setProgramPicture($program, $as)->assertStatus(200);
        [, $admin] = $this->signedIn([Permission::EventsProgramCreate, Permission::EventsProgramDelete, Permission::EventsProgramEdit, Permission::EventsProgramInstructorCreate, Permission::EventsProgramInstructorDelete, Permission::EventsProgramView]);
        $this->callOperationFromRead('PATCH', '/api/v1/programs/'.$program->public_id, ['name' => 'Sewing two'], $admin)->assertStatus(200);

        $entry = DB::table('audit_entries')->where('record_public_id', $program->public_id)->where('actor_person_id', $teacher->public_id)->orderByDesc('sequence')->first();
        $this->assertNotNull($entry, 'The trail names who changed the text.');
        $this->assertSame([[$later->public_id, ['description']], [$later->public_id, ['picture']], [$later->public_id, ['title']]], array_slice($this->changesAnnounced(), count($before)), 'Only the published class still to come, once for each change; not the one over, the canceled one, the draft or a session of an event.');
        $this->assertNotSame($draft->id, $general->id);
        $this->travelBack();
    }

    /**
     * Change a program's text, set and remove its picture, each taken, as one caller.
     *
     * @param  Program  $program  The program.
     * @param  array<string, string>  $as  The caller's headers.
     * @param  string  $who  Who calls, for a failure's words.
     */
    private function allThree(Program $program, array $as, string $who): void
    {
        $words = 'Words of '.$who.'.';
        $this->answered($this->changeProgramText($program, ['description' => $words], $as), 200, $who.', text')->assertJsonPath('description', $words);
        $set = $this->answered($this->setProgramPicture($program, $as, self::png(6, 4)), 200, $who.', picture');
        $this->assertSame([6, 4], [$set->json('picture.width'), $set->json('picture.height')], $who);
        $this->assertSame([$set->json('picture.id')], $this->stored(ProgramPicture::class)->where('program_id', $program->id)->pluck('public_id')->all(), $who);
        $this->answered($this->removeProgramPicture($program, $as), 200, $who.', picture removed')->assertJsonMissingPath('picture');
        $this->assertSame(0, $this->stored(ProgramPicture::class)->where('program_id', $program->id)->count(), $who);
    }

    /**
     * That each of the three calls is refused naming a permission, exactly as for a program that does not exist.
     *
     * @param  Program  $program  The program.
     * @param  array<string, string>  $as  The caller's headers.
     * @param  string  $who  Who calls, for a failure's words.
     */
    private function assertRefusedForAll(Program $program, array $as, string $who): void
    {
        $none = new Program;
        $none->public_id = $this->unknownId()->value;
        $calls = [
            'text' => fn (Program $at): TestResponse => $this->changeProgramText($at, ['description' => 'Words.'], $as),
            'picture' => fn (Program $at): TestResponse => $this->setProgramPicture($at, $as),
            'picture removed' => fn (Program $at): TestResponse => $this->removeProgramPicture($at, $as),
        ];
        foreach ($calls as $what => $call) {
            /** @var TestResponse<Response> $response */
            $response = $call($program);
            /** @var TestResponse<Response> $missing */
            $missing = $call($none);
            $this->answered($response, 403, $who.', '.$what)->assertJsonPath('error.code', 'permissionMissing');
            $this->answered($missing, 403, $who.', '.$what.', no program');
            $this->assertSame(array_diff_key((array) $missing->json('error'), ['requestId' => true]), array_diff_key((array) $response->json('error'), ['requestId' => true]), $who.', '.$what.': the same refusal as a program that does not exist.');
        }
    }

    /**
     * That a program has no picture and its description is what it was made with.
     *
     * @param  Program  $program  The program.
     */
    private function assertNothingChanged(Program $program): void
    {
        $this->assertSame(0, $this->stored(ProgramPicture::class)->where('program_id', $program->id)->count(), 'No picture.');
        $this->assertSame($program->description, $this->stored(Program::class)->whereKey($program->id)->sole()->description, 'The text stands.');
    }

    /**
     * The changes of sessions announced, in order, each as its session's id and the fields it names.
     *
     * @return list<array{0: string, 1: list<string>}>
     */
    private function changesAnnounced(): array
    {
        $announced = [];
        foreach (DB::table('hook_outbox')->where('name', HookName::SessionChanged->value)->orderBy('id')->get() as $row) {
            $ids = (array) json_decode((string) $row->ids, true);
            $announced[] = [(string) $ids['sessionId'], array_values(array_map(strval(...), (array) json_decode((string) $row->changed_fields, true)))];
        }

        return $announced;
    }
}
