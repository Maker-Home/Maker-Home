<?php

declare(strict_types=1);

namespace Tests\Feature\InstructorApplications;

use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\TaskListKey;
use App\Enums\InstructorApplications\InstructorApplicationEnd;
use App\Models\InstructorApplications\InstructorApplication;
use App\Models\Programs\Program;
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
 * The record of instructor applications (docs/design.md EVT-41, AUD-9, MEM-14, NTF-1, R51): it passes the
 * audit census and the database holds one open application for a person and a program; the three notices
 * are declared as the part says; a merge moves the people, the later of two open applications for one
 * program withdrawn first; a page of programs reads the caller's applications in a fixed number of
 * statements; and while the migration that adds the table is pending, a program is read with none open,
 * the task list is empty and a merge moves nothing.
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

    public function test_a_page_of_programs_reads_the_caller_s_applications_in_the_same_statements_however_many_they_have(): void
    {
        $this->freezeTime();
        [$person, $as] = $this->member();
        $programs = [];
        // The three share a word of their own and the page is searched by it, so all three are on it both
        // times whatever programs other tests of the run left: a page that shows none of the caller's
        // applications is read in fewer statements.
        $word = $this->unknownId()->value;
        for ($made = 0; $made < 3; $made++) {
            $program = $this->neededProgram();
            $program->name = 'Program to teach '.$word.' '.$made;
            DB::transaction(static fn (): bool => $program->save());
            $programs[] = $program;
        }
        $path = '/api/v1/programs?limit=20&search='.$word;
        $count = function () use ($path, $as, $programs): array {
            $this->callOperation('GET', $path, headers: $as)->assertStatus(200);
            DB::flushQueryLog();
            DB::enableQueryLog();
            try {
                $page = $this->callOperation('GET', $path, headers: $as)->assertStatus(200);
                $log = DB::getQueryLog();
            } finally {
                DB::disableQueryLog();
                DB::flushQueryLog();
            }
            $this->assertSame(array_map(static fn (Program $program): string => $program->public_id, $programs), array_slice((array) $page->json('items.*.id'), 0, 3), 'The three programs lead the page.');

            return [count($log), count(array_filter($log, static fn (array $query): bool => str_contains((string) $query['query'], 'instructor_applications')))];
        };

        $this->apply($person, ['programId' => $programs[0]->public_id, 'note' => 'Me.'], $as)->assertStatus(201);
        [$oneTotal, $oneRead] = $count();
        $this->apply($person, ['programId' => $programs[1]->public_id, 'note' => 'Me.'], $as)->assertStatus(201);
        $this->apply($person, ['programId' => $programs[2]->public_id, 'note' => 'Me.'], $as)->assertStatus(201);
        [$threeTotal, $threeRead] = $count();

        $this->assertSame($oneRead, $threeRead, 'The open applications for the page, in the same statements.');
        $this->assertSame($oneTotal, $threeTotal, 'Three open cost what one does.');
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
