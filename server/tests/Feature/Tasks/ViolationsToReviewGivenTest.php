<?php

declare(strict_types=1);

namespace Tests\Feature\Tasks;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TaskListKey;
use App\Models\Violations\ViolationType;
use App\Services\Violations\Violations;
use App\Services\Violations\ViolationTypes;
use App\Support\ActedBy;
use App\Support\Violations\ViolationPlace;
use App\Support\Violations\ViolationText;
use App\Support\Violations\ViolationTypeFields;
use Carbon\CarbonImmutable;

/**
 * The task list Violations to review is given only to a caller who reads violations (docs/design.md VIO-5,
 * QUE-2): a task tells its person's tally, so a holder of the list's role who may not see the class
 * `violations` for the person is given no task, and the count leaves it out.
 */
final class ViolationsToReviewGivenTest extends TasksTestCase
{
    public function test_a_worker_of_the_list_without_the_violations_view_is_given_no_task(): void
    {
        $manager = $this->manager();
        $reader = $this->signedIn([Permission::MembersPersonView, Permission::MembersPersonListView, Permission::MembersViolationView]);
        $blind = $this->signedIn([Permission::MembersPersonView, Permission::MembersPersonListView]);
        $this->giveTaskList(TaskListKey::ViolationsToReview, [$reader['role'], $blind['role']], $manager['headers']);
        $person = $this->people->person();
        $type = $this->app->make(ViolationTypes::class)->create('Type '.$this->ids->next()->value, 3, 365, new ViolationTypeFields);
        $this->assertInstanceOf(ViolationType::class, $type);
        $violation = $this->app->make(Violations::class)->record($person, $type, CarbonImmutable::now()->subDay(), new ViolationText('Left the lathe running.'), new ViolationPlace, ActedBy::system());

        $given = array_column(array_column($this->itemsOf(TaskListKey::ViolationsToReview, $reader['headers']), 'record'), 'id');
        $this->assertContains($violation->public_id, $given);
        $this->assertNotContains($violation->public_id, array_column(array_column($this->itemsOf(TaskListKey::ViolationsToReview, $blind['headers']), 'record'), 'id'));
    }
}
