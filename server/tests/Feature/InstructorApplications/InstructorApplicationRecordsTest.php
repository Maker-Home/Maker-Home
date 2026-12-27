<?php

declare(strict_types=1);

namespace Tests\Feature\InstructorApplications;

use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\TaskListKey;
use App\Enums\InstructorApplications\InstructorApplicationEnd;
use App\Models\InstructorApplications\InstructorApplication;
use App\Services\Audit\MigrationWindow;
use App\Services\InstructorApplications\InstructorApplicationReferenceHolder;
use App\Services\InstructorApplications\InstructorApplications;
use App\Services\InstructorApplications\InstructorApplicationTables;
use App\Services\Notifications\Receivers\RoleHoldersOfEntry;
use App\Support\People\PersonMerge;
use App\Support\Tasks\TaskListDeclarations;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\Audit\AuditedModelCensus;

/**
 * The record of instructor applications: the audit census, one open application for a person and a program, the
 * notices, a merge and the pending migration (EVT-41, AUD-9, MEM-14, NTF-1, AUD-1).
 */
final class InstructorApplicationRecordsTest extends InstructorApplicationsTestCase
{
    public function test_the_model_passes_the_census_and_the_database_holds_one_open_application(): void
    {
        $this->assertContains(InstructorApplication::class, AuditedModelCensus::applicationModels());
        $this->assertSame([], AuditedModelCensus::findings([InstructorApplication::class]));
        $this->assertContains('instructor_applications', AuditedModelCensus::recordTables());
        $this->assertSame([], AuditedModelCensus::tableFindings(['instructor_applications']));
        $this->assertStringContainsString("'withdrawn'", (string) DB::scalar('select pg_get_constraintdef(oid) from pg_constraint where conname = ?', ['instructor_applications_ended_as_known']));
        $this->assertStringContainsString('WHERE (ended_at IS NULL)', (string) DB::scalar('select indexdef from pg_indexes where indexname = ?', ['instructor_applications_one_open']));
    }

    public function test_the_events_role_is_told_of_each_and_the_person_of_an_answer_they_cannot_turn_off(): void
    {
        $created = $this->notice('instructorApplication.created');
        $accepted = $this->notice('instructorApplication.accepted');
        $declined = $this->notice('instructorApplication.declined');

        $this->assertSame([HookName::InstructorApplicationCreated, RoleHoldersOfEntry::class, true, 'instructorApplicationId'], [$created->hook, $created->receivers, $created->canBeTurnedOff, $created->namesRecord]);
        $this->assertSame([HookName::InstructorApplicationAccepted, false], [$accepted->hook, $accepted->canBeTurnedOff]);
        $this->assertSame([HookName::InstructorApplicationDeclined, false], [$declined->hook, $declined->canBeTurnedOff]);
        $this->assertSame('{person} applied to teach', $created->defaults[0]->subject);
        $this->assertSame('You can teach {program}', $accepted->defaults[0]->subject);
        $this->assertSame('Your application to teach {program} was declined', $declined->defaults[0]->subject);
    }

    public function test_a_merge_moves_the_people_and_withdraws_the_later_of_two_open_for_one_program(): void
    {
        [$keptFirst, $kept, , $program] = $this->opened();
        [$merged, $mergedAs] = $this->member();
        $later = (string) $this->apply($merged, ['programId' => $program->public_id, 'note' => 'Me too.'], $mergedAs)->assertStatus(201)->json('id');
        $other = $this->neededProgram();
        $own = (string) $this->apply($merged, ['programId' => $other->public_id, 'note' => 'Me.'], $mergedAs)->assertStatus(201)->json('id');

        DB::transaction(function () use ($merged, $kept): void {
            $this->app->make(InstructorApplicationReferenceHolder::class)->moveReferences(new PersonMerge($merged, $kept, null));
        });

        $this->assertSame(0, $this->stored(InstructorApplication::class)->where('person_id', $merged->id)->count());
        $this->assertNull($this->applicationRecord($keptFirst)->ended_as);
        $this->assertSame(InstructorApplicationEnd::Withdrawn, $this->applicationRecord($later)->ended_as);
        $this->assertSame([$kept->id, null], [$this->applicationRecord($own)->person_id, $this->applicationRecord($own)->ended_as]);
    }

    public function test_while_the_migration_is_pending_a_program_has_none_open_the_task_list_is_empty_and_a_merge_moves_nothing(): void
    {
        $program = $this->neededProgram();
        [$person, $as] = $this->member();
        [$merged] = $this->member();

        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                DB::statement('DROP TABLE instructor_applications');
            });
            $tables = new InstructorApplicationTables($this->app->make(ConnectionResolverInterface::class));
            $this->swap(InstructorApplicationTables::class, $tables);

            $yours = $this->yours($program, $as);
            $this->assertSame([null, true], [$yours['instructorApplication'], $yours['mayApply']]);
            $taskList = $this->app->make(TaskListDeclarations::class)->find(TaskListKey::InstructorApplications);
            $this->assertNotNull($taskList);
            $this->assertSame([[], 0], [$taskList->reader()->list(), $taskList->reader()->count()]);
            (new InstructorApplicationReferenceHolder($this->app->make(InstructorApplications::class), $tables))->moveReferences(new PersonMerge($merged, $person, null));
            $this->assertFalse(Schema::hasTable('instructor_applications'), 'Nothing asked of a table that is not there.');
        } finally {
            DB::rollBack();
            $this->app->forgetInstance(InstructorApplicationTables::class);
        }
    }
}
