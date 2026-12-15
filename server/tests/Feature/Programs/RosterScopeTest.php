<?php

declare(strict_types=1);

namespace Tests\Feature\Programs;

use App\Enums\Catalogue\Permission;
use App\Enums\Programs\RosterScope;
use App\Models\Programs\Program;
use App\Services\Audit\MigrationWindow;
use App\Services\Programs\RosterScopeColumn;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;

/**
 * A program's roster scope (docs/design.md EVT-1): whom its instructors see. A program starts `registered`,
 * a manager of programs sets and changes it and every program answer gives it; `notCompleted` is refused to
 * a caller who does not list every person, and to a program that grants no certification; the kept answers
 * of making a program are forgotten by its migration; and while that migration is pending, a program is made
 * and changed as before.
 */
final class RosterScopeTest extends StudentsTestCase
{
    public function test_a_manager_of_programs_who_lists_everyone_sets_and_changes_it(): void
    {
        [, $as] = $this->signedIn([Permission::EventsProgramCreate, Permission::EventsProgramDelete, Permission::EventsProgramEdit, Permission::EventsProgramInstructorCreate, Permission::EventsProgramInstructorDelete, Permission::EventsProgramView, Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersPersonView]);
        $made = $this->callOperationFromRead('POST', '/api/v1/programs', ['type' => 'class', 'name' => 'Scoped program'], [...$as, 'Idempotency-Key' => 'program-'.$this->unknownId()->value])->assertStatus(201)->assertJsonPath('rosterScope', 'registered');
        $program = $this->stored(Program::class)->where('public_id', $made->json('id'))->sole();
        $this->certificationOf($program);

        $this->callOperationFromRead('PATCH', '/api/v1/programs/'.$program->public_id, ['rosterScope' => 'notCompleted'], $as)->assertStatus(200)->assertJsonPath('rosterScope', 'notCompleted');
        $this->callOperation('GET', '/api/v1/programs/'.$program->public_id, headers: $as)->assertStatus(200)->assertJsonPath('rosterScope', 'notCompleted');
        $this->assertSame(RosterScope::NotCompleted, $this->stored(Program::class)->whereKey($program->id)->sole()->roster_scope);
        $this->assertTrue(DB::table('audit_entries')->where('record_public_id', $program->public_id)->where('operation_id', 'changeProgram')->exists(), 'Audited as any change of a program.');
        $this->callOperationFromRead('PATCH', '/api/v1/programs/'.$program->public_id, ['rosterScope' => 'registered'], $as)->assertStatus(200)->assertJsonPath('rosterScope', 'registered');
    }

    public function test_not_completed_is_refused_without_the_list_of_everyone_and_on_a_program_that_grants_nothing(): void
    {
        [, $manager] = $this->signedIn([Permission::EventsProgramCreate, Permission::EventsProgramDelete, Permission::EventsProgramEdit, Permission::EventsProgramInstructorCreate, Permission::EventsProgramInstructorDelete, Permission::EventsProgramView]);
        [, $lister] = $this->signedIn([Permission::EventsProgramCreate, Permission::EventsProgramDelete, Permission::EventsProgramEdit, Permission::EventsProgramInstructorCreate, Permission::EventsProgramInstructorDelete, Permission::EventsProgramView, Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersPersonView]);
        $grants = $this->programOf($this->aClass());
        $this->certificationOf($grants);
        $nothing = $this->programOf($this->aClass());

        $this->callOperationFromRead('PATCH', '/api/v1/programs/'.$grants->public_id, ['rosterScope' => 'notCompleted'], $manager)->assertStatus(403)
            ->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', Permission::MembersPersonListView->value);
        $this->callOperationFromRead('PATCH', '/api/v1/programs/'.$nothing->public_id, ['rosterScope' => 'notCompleted'], $lister)->assertStatus(422)
            ->assertJsonPath('error.code', 'programGrantsNothing')->assertJsonPath('error.message', 'A program that grants no certification can\'t show its instructors members who have not completed it.');
        $this->callOperationFromRead('POST', '/api/v1/programs', ['type' => 'class', 'name' => 'Scoped from the start', 'rosterScope' => 'notCompleted'], [...$lister, 'Idempotency-Key' => 'program-'.$this->unknownId()->value])->assertStatus(422)->assertJsonPath('error.code', 'programGrantsNothing');

        $this->assertSame([RosterScope::Registered, RosterScope::Registered], [$this->stored(Program::class)->whereKey($grants->id)->sole()->roster_scope, $this->stored(Program::class)->whereKey($nothing->id)->sole()->roster_scope], 'Nothing is changed.');
    }

    public function test_while_the_migration_is_pending_a_program_is_made_and_changed(): void
    {
        [, $as] = $this->signedIn([Permission::EventsProgramCreate, Permission::EventsProgramDelete, Permission::EventsProgramEdit, Permission::EventsProgramInstructorCreate, Permission::EventsProgramInstructorDelete, Permission::EventsProgramView, Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersPersonView]);
        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                DB::statement('ALTER TABLE programs DROP COLUMN roster_scope');
            });
            $this->swap(RosterScopeColumn::class, new RosterScopeColumn($this->app->make(ConnectionResolverInterface::class)));

            $made = $this->callOperationFromRead('POST', '/api/v1/programs', ['type' => 'class', 'name' => 'Made while pending'], [...$as, 'Idempotency-Key' => 'program-'.$this->unknownId()->value])->assertStatus(201)->assertJsonPath('rosterScope', 'registered');
            $this->callOperationFromRead('PATCH', '/api/v1/programs/'.$made->json('id'), ['name' => 'Changed while pending', 'rosterScope' => 'registered'], $as)->assertStatus(200)
                ->assertJsonPath('name', 'Changed while pending')->assertJsonPath('rosterScope', 'registered');
        } finally {
            DB::rollBack();
        }
    }
}
