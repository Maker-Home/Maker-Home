<?php

declare(strict_types=1);

namespace Tests\Feature\Programs;

use App\Contracts\Authorizer;
use App\Contracts\Certifications\CertificationRepository;
use App\Contracts\Certifications\NewlyCertified;
use App\Contracts\Sessions\ProgramInstructorList;
use App\Enums\Catalogue\Permission;
use App\Enums\CredentialType;
use App\Models\Certifications\Certification;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Models\Programs\ProgramActiveInstructor;
use App\Services\Audit\MigrationWindow;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Programs\ProgramActiveInstructorReferenceHolder;
use App\Services\Programs\ProgramActiveInstructorsTable;
use App\Services\Programs\ProgramInstructors;
use App\Support\Api\Caller;
use App\Support\People\PersonMerge;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Who is active for a program (docs/design.md CERT-11, SEC-2, SEC-10): a row for a person on its list. An
 * instructor marks themselves active or not active while their second factor is live, an admin who manages
 * sessions marks anyone on the list, and nobody else marks another person: another instructor of the program, a
 * member on no list, a person taken off it, an admin who may not see the person's name, a personal token and
 * a key without the permission are each refused. A person is active at once however they are certified, a
 * renewal changes nothing, and one taken off is active no more. The list gives each instructor's active. The
 * migration makes a row for each holding not revoked, and while it is pending everyone on a list is active
 * and nothing is written.
 */
final class ProgramActiveInstructorsTest extends ProgramsTestCase
{
    public function test_an_instructor_marks_themselves_not_active_and_active_again(): void
    {
        $program = $this->programs->forMembers();
        $teacher = $this->instructor($program);
        $as = $this->callers->signedIn($teacher)['headers'];

        $response = $this->change($program, $teacher, ['active' => false], $as)->assertStatus(200)
            ->assertJsonPath('person.id', $teacher->public_id)->assertJsonPath('active', false);
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertFalse($this->isActive($program, $teacher));
        $this->change($program, $teacher, [], $as)->assertStatus(200)->assertJsonPath('active', false);
        $this->change($program, $teacher, ['active' => 'yes'], $as)->assertStatus(400);
        $this->change($program, $teacher, ['active' => true], $as)->assertStatus(200)->assertJsonPath('active', true);
        $this->assertTrue($this->isActive($program, $teacher));
    }

    public function test_an_admin_who_manages_events_marks_anyone_on_the_list_and_nobody_off_it(): void
    {
        $program = $this->programs->forMembers();
        $teacher = $this->instructor($program);
        [, $admin] = $this->signedIn([Permission::EventsProgramInstructorEdit, Permission::MembersPersonView]);

        $this->change($program, $teacher, ['active' => false], $admin)->assertStatus(200)->assertJsonPath('active', false);
        $this->assertFalse($this->isActive($program, $teacher));
        $stranger = $this->people->person();
        $off = $this->change($program, $stranger, ['active' => true], $admin)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->assertSame($this->change($program, null, ['active' => true], $admin)->assertStatus(404)->json('error'), $off->json('error'));
        $this->assertFalse($this->stored(ProgramActiveInstructor::class)->where('person_id', $stranger->id)->exists());
    }

    public function test_another_instructor_a_member_on_no_list_and_a_person_taken_off_it_are_refused(): void
    {
        $program = $this->programs->forMembers();
        $teacher = $this->instructor($program);
        $colleague = $this->instructor($program);
        $member = $this->people->withSignIn();
        $gone = $this->instructor($program);
        [, $admin] = $this->programAdmin();
        $this->callOperationFromRead('DELETE', $this->pathOf($program, $gone), headers: $admin)->assertStatus(204);

        $this->change($program, $teacher, ['active' => false], $this->callers->signedIn($colleague)['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        [, $namingColleague] = $this->signedIn([Permission::MembersPersonView], person: $colleague);
        $this->change($program, $teacher, ['active' => false], $namingColleague)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->change($program, $member, ['active' => true], $this->callers->signedIn($member)['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->change($program, $gone, ['active' => true], $this->callers->signedIn($gone)['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertTrue($this->isActive($program, $teacher), 'Another instructor marks nobody else, even one who sees names.');
        $this->assertFalse($this->stored(ProgramActiveInstructor::class)->where('program_id', $program->id)->whereIn('person_id', [$member->id, $gone->id])->exists());
    }

    public function test_an_admin_who_may_not_see_the_name_is_refused_as_for_nobody(): void
    {
        $program = $this->programs->forMembers();
        $teacher = $this->instructor($program);
        [, $blind] = $this->signedIn([Permission::EventsProgramInstructorEdit]);

        $refused = $this->change($program, $teacher, ['active' => false], $blind)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertSame($this->change($program, null, ['active' => false], $blind)->assertStatus(403)->json('error'), $refused->json('error'));
        $this->assertTrue($this->isActive($program, $teacher));
    }

    public function test_the_second_factor_not_live_a_personal_token_and_a_key_are_refused_and_a_key_given_it_marks(): void
    {
        $program = $this->programs->forMembers();
        $teacher = $this->instructor($program);
        $lapsed = $this->callers->signedIn($teacher, secondFactor: false)['headers'];

        $refused = $this->change($program, $teacher, ['active' => false], $lapsed)->assertStatus(403)->assertJsonPath('error.code', 'secondFactorNeeded');
        $this->assertSame('Verify with your second factor to mark yourself active or not active for a program you teach, or set one up on the security page if you have none.', $refused->json('error.message'));
        $key = new Caller(CredentialType::IntegrationKey, integrationKeyId: $this->unknownId());
        $this->assertInstanceOf(Refusal::class, $this->app->make(Authorizer::class)->checkRecord($key, Permission::EventsProgramInstructorMineEdit, $program), 'A key without the permission.');
        $this->assertTrue($this->isActive($program, $teacher));

        $this->change($program, $teacher, ['active' => false], $this->key([Permission::EventsProgramInstructorEdit, Permission::MembersPersonView]))->assertStatus(200)->assertJsonPath('active', false);
    }

    public function test_a_person_is_active_at_once_by_add_by_a_grant_on_the_certification_s_page_and_by_an_import(): void
    {
        $program = $this->programs->forMembers();
        [, $admin] = $this->programAdmin();
        $added = $this->people->person();
        $this->callOperationFromRead('POST', $this->listOf($program), ['personId' => $added->public_id], $admin)->assertStatus(200)->assertJsonPath('active', true);
        $certification = $this->certificationOf($program);
        $granted = $this->people->person();
        $imported = $this->people->person();

        $this->callOperationFromRead('POST', '/api/v1/people/'.$granted->public_id.'/certificationHoldings', ['certificationId' => $certification->public_id, 'note' => 'Taught it twice under supervision.'], $admin)->assertStatus(200);
        $this->assertTrue($this->app->make(CertificationHoldings::class)->grantFromImport($imported, $certification, CarbonImmutable::now()->format('Y-m-d')));

        foreach (['by add' => $added, 'by a grant' => $granted, 'by an import' => $imported] as $how => $person) {
            $this->assertTrue($this->isActive($program, $person), $how);
        }
    }

    public function test_a_renewal_makes_no_row_and_a_person_removed_and_added_again_is_active(): void
    {
        $program = $this->programs->forMembers();
        [, $admin] = $this->programAdmin();
        $teacher = $this->instructor($program);
        $certification = $this->certificationOf($program);
        $this->callOperationFromRead('PATCH', '/api/v1/certifications/'.$certification->public_id, ['validityDays' => 10, 'renewalOpensDays' => 5, 'renewalMethods' => ['grant']], $admin)->assertStatus(200);
        $this->assertFalse($this->app->make(ProgramInstructors::class)->change($program, $teacher, false));
        $this->travelTo(now()->addDays(7));
        [, $admin] = $this->programAdmin();

        $this->callOperationFromRead('POST', '/api/v1/people/'.$teacher->public_id.'/certificationHoldings', ['certificationId' => $certification->public_id, 'note' => 'Renewed.'], $admin)->assertStatus(200);
        $this->assertFalse($this->isActive($program, $teacher), 'A renewal leaves them as they stand.');

        $this->callOperationFromRead('DELETE', $this->pathOf($program, $teacher), headers: $admin)->assertStatus(204);
        $this->callOperationFromRead('POST', $this->listOf($program), ['personId' => $teacher->public_id], $admin)->assertStatus(200)->assertJsonPath('active', true);
        $this->assertTrue($this->isActive($program, $teacher));
        $this->travelBack();
    }

    public function test_the_list_gives_each_instructor_s_active(): void
    {
        $program = $this->programs->forMembers();
        $resting = $this->instructor($program);
        $this->instructor($program);
        $this->instructor($program);
        $this->assertFalse($this->app->make(ProgramInstructors::class)->change($program, $resting, false));
        [, $admin] = $this->programAdmin();

        $items = (array) $this->callOperation('GET', $this->listOf($program), headers: $admin)->assertStatus(200)->json('items');
        $active = array_column(array_map(static fn (array $item): array => ['id' => $item['person']['id'], 'active' => $item['active']], $items), 'active', 'id');
        $this->assertCount(3, $active);
        $this->assertFalse($active[$resting->public_id]);
        $this->assertSame(2, count(array_filter($active)));
    }

    public function test_while_the_migration_is_pending_everyone_on_a_list_is_active_and_nothing_is_written(): void
    {
        $program = $this->programs->forMembers();
        $teacher = $this->instructor($program);
        [, $admin] = $this->programAdmin();
        $window = $this->app->make(MigrationWindow::class);

        DB::beginTransaction();
        try {
            $window->during(static function (): void {
                DB::statement('DROP TABLE program_active_instructors');
            });
            $this->tableAsked();

            $this->callOperation('GET', $this->listOf($program), headers: $admin)->assertStatus(200)->assertJsonPath('items.0.active', true);
            $added = $this->people->person();
            $this->callOperationFromRead('POST', $this->listOf($program), ['personId' => $added->public_id], $admin)->assertStatus(200)->assertJsonPath('active', true);
            $this->assertTrue($this->app->make(CertificationHoldings::class)->grantFromImport($this->people->person(), $this->certificationOf($program), CarbonImmutable::now()->format('Y-m-d')));
            $this->callOperationFromRead('DELETE', $this->pathOf($program, $added), headers: $admin)->assertStatus(204);
            $this->assertContains($teacher->id, $this->app->make(ProgramInstructorList::class)->listActiveInstructors($program->id), 'Everyone on the list is told.');
            $this->app->make(ProgramActiveInstructorReferenceHolder::class)->moveReferences(new PersonMerge($teacher, $this->people->person(), null));
            $this->assertFalse(Schema::hasTable('program_active_instructors'), 'Nothing asked of a table that is not there.');
        } finally {
            DB::rollBack();
            $this->tableAsked();
        }
    }

    /**
     * Ask anew whether the table is there: a new guard, and the shared services that hold one made again.
     */
    private function tableAsked(): void
    {
        $this->swap(ProgramActiveInstructorsTable::class, new ProgramActiveInstructorsTable($this->app->make(ConnectionResolverInterface::class)));
        foreach ([NewlyCertified::class, CertificationRepository::class, ProgramInstructorList::class] as $shared) {
            $this->app->forgetInstance($shared);
        }
    }

    /**
     * A person added to a program's instructors through the service, as the samples add one.
     *
     * @param  Program  $program  The program.
     * @param  ?Person  $person  Who; a new person with a sign-in when null.
     */
    private function instructor(Program $program, ?Person $person = null): Person
    {
        $person ??= $this->people->withSignIn();
        $this->assertTrue($this->app->make(ProgramInstructors::class)->add(null, $program, $person));
        $program->refresh();

        return $person;
    }

    /**
     * Whether a person has a row for a program.
     *
     * @param  Program  $program  The program.
     * @param  Person  $person  The person.
     */
    private function isActive(Program $program, Person $person): bool
    {
        return $this->stored(ProgramActiveInstructor::class)->where('program_id', $program->id)->where('person_id', $person->id)->exists();
    }

    /**
     * The certification a program names for its teachers.
     *
     * @param  Program  $program  The program, with an instructor added.
     */
    private function certificationOf(Program $program): Certification
    {
        return $this->stored(Certification::class)->whereKey($this->stored(Program::class)->whereKey($program->id)->value('instructor_certification_id'))->firstOrFail();
    }

    /**
     * Mark a person through the operation.
     *
     * @param  Program  $program  The program.
     * @param  ?Person  $person  The person; null for an id that names nobody.
     * @param  array<string, mixed>  $body  The body.
     * @param  array<string, string>  $as  Who calls.
     * @return TestResponse<Response>
     */
    private function change(Program $program, ?Person $person, array $body, array $as): TestResponse
    {
        return $this->callOperationFromRead('PATCH', '/api/v1/programs/'.$program->public_id.'/instructors/'.($person === null ? $this->unknownId()->value : $person->public_id), $body, $as);
    }

    /**
     * An admin who manages programs, defines, grants and revokes certifications and sees people's names.
     *
     * @return array{0: Person, 1: array<string, string>}
     */
    private function programAdmin(): array
    {
        return $this->signedIn([Permission::EventsProgramCreate, Permission::EventsProgramDelete, Permission::EventsProgramEdit, Permission::EventsProgramInstructorCreate, Permission::EventsProgramInstructorDelete, Permission::EventsProgramView, Permission::EventsProgramInstructorView, Permission::CertificationsCertificationView, Permission::CertificationsCertificationCreate, Permission::CertificationsCertificationDelete, Permission::CertificationsCertificationEdit, Permission::CertificationsCertificationDocumentCreate, Permission::CertificationsCertificationHoldingCreate, Permission::CertificationsCertificationHoldingRevoke, Permission::MembersPersonView]);
    }

    /**
     * A key that calls alone, given some permissions, and the header that names it.
     *
     * @param  list<Permission>  $permissions  What it is given.
     * @return array<string, string>
     */
    private function key(array $permissions): array
    {
        [, $admin] = $this->signedIn([Permission::SystemIntegrationKeyCreate, Permission::SystemIntegrationKeyDelete, Permission::SystemIntegrationKeyEdit, Permission::SystemIntegrationKeyReplace, ...$permissions]);
        $key = $this->callOperationFromRead('POST', '/api/v1/integrationKeys', [
            'name' => 'Key '.$this->ids->next()->value,
            'expiresAt' => CarbonImmutable::now()->addDays(30)->utc()->format('Y-m-d\TH:i:s\Z'),
            'permissions' => array_map(static fn (Permission $permission): string => $permission->value, $permissions),
        ], $admin)->assertStatus(201)->json('key');

        return ['MH-Integration-Key' => (string) $key];
    }

    /**
     * The path of one person on a program's list.
     *
     * @param  Program  $program  The program.
     * @param  Person  $person  The person.
     */
    private function pathOf(Program $program, Person $person): string
    {
        return '/api/v1/programs/'.$program->public_id.'/instructors/'.$person->public_id;
    }

    /**
     * The path of a program's list.
     *
     * @param  Program  $program  The program.
     */
    private function listOf(Program $program): string
    {
        return '/api/v1/programs/'.$program->public_id.'/instructors';
    }
}
