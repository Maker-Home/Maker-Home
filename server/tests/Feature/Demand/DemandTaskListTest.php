<?php

declare(strict_types=1);

namespace Tests\Feature\Demand;

use App\Enums\Catalogue\TaskListKey;
use App\Models\Programs\Program;
use App\Services\Programs\Programs;
use App\Support\Tasks\TaskDetails;
use App\Support\Tasks\TaskListDeclaration;
use App\Support\Tasks\TaskListDeclarations;

/**
 * The events role's task list of class demand (docs/design.md EVT-20, REP-10, QUE-2, QUE-3): a program is an
 * item while it needs a teacher or has unmet demand, about the program and no person, and leaves by
 * itself when that is no longer so. A retired program is never one.
 */
final class DemandTaskListTest extends DemandTestCase
{
    public function test_a_program_that_needs_a_teacher_arrives_and_leaves_once_a_class_is_coming(): void
    {
        $taskList = $this->taskList();
        $this->assertSame(['Class demand', ['Events']], [$taskList->name, $taskList->startingRoles]);
        $program = $this->demandProgram();
        $this->asked($program);
        $this->asked($program);
        $before = $taskList->reader()->count();
        $belowThreshold = $this->itemOf($program);
        $this->assertNull($belowThreshold);

        $this->asked($program);
        $item = $this->itemOf($program);
        $this->assertNotNull($item);
        $this->assertSame(['program', null], [$item->type->value, $item->person]);
        $this->assertSame($before + 1, $taskList->reader()->count());
        $this->assertContains($program->public_id, array_map(static fn (TaskDetails $detail): string => $detail->recordId->value, $taskList->reader()->list()));

        $this->classIn($program, 48);
        $this->assertNull($this->itemOf($program));
        $this->assertSame($before, $taskList->reader()->count());
    }

    public function test_a_program_unmet_demand_is_an_item_from_its_last_class_s_start_until_it_is_retired(): void
    {
        $program = $this->demandProgram();
        $this->filledClass($program, 24, 1);
        $this->filledClass($program, 48, 1);
        $beforeStart = $this->itemOf($program);
        $this->assertNull($beforeStart, 'Nothing has started.');

        $this->travel(50)->hours();
        $item = $this->itemOf($program);
        $this->assertNotNull($item);
        $this->assertEqualsWithDelta(now()->subHours(2)->getTimestamp(), $item->since->getTimestamp(), 3600, 'Since its last class began.');

        $programs = $this->app->make(Programs::class);
        $programs->retire($programs->record($program->public_id) ?? throw new \LogicException('The program is on record.'));
        $this->assertNull($this->itemOf($program));
    }

    /**
     * The task list as declared.
     */
    private function taskList(): TaskListDeclaration
    {
        $taskList = $this->app->make(TaskListDeclarations::class)->find(TaskListKey::Demand);
        $this->assertNotNull($taskList);

        return $taskList;
    }

    /**
     * The task list's item about a program; null while it is in none.
     *
     * @param  Program  $program  The program.
     */
    private function itemOf(Program $program): ?TaskDetails
    {
        return $this->taskList()->reader()->find($program->publicId());
    }
}
