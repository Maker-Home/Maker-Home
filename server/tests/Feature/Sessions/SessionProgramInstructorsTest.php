<?php

declare(strict_types=1);

namespace Tests\Feature\Sessions;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Permission;
use App\Models\Certifications\Certification;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Models\Sessions\Session;
use App\Services\Programs\ProgramInstructors;
use App\Services\Sessions\SessionInstructors;
use App\Support\Sessions\ProgramDetails;

/**
 * A session's instructors are always from its program's list (docs/design.md CERT-11, EVT-11, SEC-10): a
 * draft given a class, or another class, is refused while anyone named on it is not on that program's
 * list, in words that name them only to a caller who may see their names; and a person whose holding has
 * expired is not on the list a class is set from.
 */
final class SessionProgramInstructorsTest extends SessionsTestCase
{
    public function test_a_draft_of_an_event_is_not_given_a_class_past_the_people_named_on_it(): void
    {
        [, $as] = $this->namingAdmin();
        $draft = $this->sessions->event('A draft meetup', [$this->ground->category()], self::elsewhere(), $this->at(3), publish: false);
        $host = $this->people->person(name: 'Dana Ruiz');
        $this->assertTrue($this->app->make(SessionInstructors::class)->set($draft, [$host]));
        $program = $this->aProgram();

        $this->callOperationFromRead('PATCH', '/api/v1/sessions/'.$draft->public_id, ['programId' => $program->id], $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'notProgramInstructor')
            ->assertJsonPath('error.message', "Dana Ruiz is not an instructor of {$program->name}.")
            ->assertJsonPath('error.fields', ['programId' => "Every instructor of the event must be an instructor of {$program->name}."]);
        $this->assertSame($draft->program_id, $this->stored(Session::class)->whereKey($draft->id)->value('program_id'), 'It stays a session of its event.');

        $this->onList($program, [$host]);
        $this->callOperationFromRead('PATCH', '/api/v1/sessions/'.$draft->public_id, ['programId' => $program->id], $as)->assertStatus(200);
        $this->assertSame($program->key, $this->stored(Session::class)->whereKey($draft->id)->value('program_id'));
    }

    public function test_a_draft_class_is_not_given_another_program_past_its_instructors_and_a_caller_who_may_not_name_them_is_told_no_name(): void
    {
        [, $as] = $this->namingAdmin();
        $first = $this->aProgram();
        $second = $this->aProgram();
        $draft = $this->sessions->event('A class', [$this->ground->category()], self::elsewhere(), $this->at(3), ['programId' => $first->id], publish: false);
        $teacher = $this->people->person(name: 'Dana Ruiz');
        $this->onList($first, [$teacher]);
        $this->assertTrue($this->app->make(SessionInstructors::class)->set($draft, [$teacher]));

        $this->callOperationFromRead('PATCH', '/api/v1/sessions/'.$draft->public_id, ['programId' => $second->id], $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'notProgramInstructor')->assertJsonPath('error.message', "Dana Ruiz is not an instructor of {$second->name}.");
        [, $blind] = $this->admin();
        $hidden = $this->callOperationFromRead('PATCH', '/api/v1/sessions/'.$draft->public_id, ['programId' => $second->id], $blind)
            ->assertStatus(422)->assertJsonPath('error.code', 'notProgramInstructor')->assertJsonPath('error.message', "An instructor of this event is not an instructor of {$second->name}.");
        $this->assertStringNotContainsString('Dana Ruiz', (string) $hidden->getContent());
        $this->assertSame($first->key, $this->stored(Session::class)->whereKey($draft->id)->value('program_id'));

        $this->onList($second, [$teacher]);
        $this->callOperationFromRead('PATCH', '/api/v1/sessions/'.$draft->public_id, ['programId' => $second->id], $as)->assertStatus(200);
    }

    public function test_a_person_whose_holding_has_expired_is_not_named_on_a_class(): void
    {
        $program = $this->aProgram();
        $session = $this->sessions->event('A class', [$this->ground->category()], self::elsewhere(), $this->at(40), ['programId' => $program->id]);
        $expired = $this->people->person(name: 'Dana Ruiz');
        $this->onList($program, [$expired]);
        $certification = $this->stored(Certification::class)->whereKey($this->stored(Program::class)->whereKey($program->key)->value('instructor_certification_id'))->firstOrFail();
        [, $certifier] = $this->signedIn([Permission::CertificationsCertificationCreate, Permission::CertificationsCertificationDelete, Permission::CertificationsCertificationEdit, Permission::CertificationsCertificationDocumentCreate, Permission::CertificationsCertificationView]);
        $this->callOperationFromRead('PATCH', '/api/v1/certifications/'.$certification->public_id, ['validityDays' => 10, 'renewalOpensDays' => 0], $certifier)->assertStatus(200);
        $this->travelTo(now()->addDays(12));
        [, $as] = $this->namingAdmin();

        $this->callOperationFromRead('PUT', '/api/v1/sessions/'.$session->public_id.'/instructors', ['personIds' => [$expired->public_id]], $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'notProgramInstructor')->assertJsonPath('error.fields', ['personIds.0' => "Not an instructor of {$program->name}."]);
        $this->travelBack();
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
     * A program open to everyone.
     */
    private function aProgram(): ProgramDetails
    {
        return $this->ground->twoPriceProgram($this->money(1000), $this->money(2000), $this->money(0));
    }

    /**
     * Put some people on a program's list of instructors, as the programs part adds them.
     *
     * @param  ProgramDetails  $program  The program.
     * @param  list<Person>  $people  Who is added.
     */
    private function onList(ProgramDetails $program, array $people): void
    {
        $stored = $this->stored(Program::class)->whereKey($program->key)->firstOrFail();
        foreach ($people as $person) {
            $this->assertTrue($this->app->make(ProgramInstructors::class)->add(null, $stored, $person));
        }
    }
}
