<?php

declare(strict_types=1);

namespace Tests\Feature\Violations;

use App\Contracts\People\SuspensionRepository;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Services\Memberships\MembershipService;
use App\Services\Violations\Violations;
use App\Services\Violations\ViolationsTaskList;
use App\Support\ActedBy;
use Database\Fixtures\MembershipFixture;

/**
 * The board's task list Violations to review (docs/design.md VIO-5, QUE-3): a person at a threshold is a task
 * about their newest counting violation, and the task leaves by each rule, worked out when asked.
 */
final class ViolationsTaskListTest extends ViolationsTestCase
{
    public function test_a_person_at_a_threshold_is_a_task_that_a_review_answers_and_a_later_violation_brings_back(): void
    {
        $person = $this->person();
        $type = $this->violationType(2, 365);
        $this->violationOf($this->person(), $this->violationType(1, 365));
        $newest = $this->violationOf($person, $type);
        $this->assertSame([$newest->public_id], $this->tasksOf($person));
        $detail = $this->app->make(ViolationsTaskList::class)->find($newest->publicId());
        $this->assertSame([2, 'suspend', $type->name], [$detail?->violationReview?->points, $detail?->violationReview?->threshold->value, $detail?->violationReview?->typeName]);

        $this->asSomeone(fn (): mixed => $this->app->make(Violations::class)->review($newest, 'Warned.', ActedBy::system()));
        $this->assertSame([], $this->tasksOf($person));
        $later = $this->violationOf($person, $this->violationType(1, 365));
        $this->assertSame([$later->public_id], $this->tasksOf($person));
        $this->assertNotNull($this->app->make(ViolationsTaskList::class)->find($later->publicId()));
    }

    public function test_the_task_leaves_when_the_points_fall_by_expiry_or_withdrawal(): void
    {
        $expiring = $this->person();
        $this->violationOf($expiring, $this->violationType(2, 5), 1);
        $withdrawn = $this->person();
        $violation = $this->violationOf($withdrawn, $this->violationType(2, 365));
        $this->assertCount(1, $this->tasksOf($expiring));
        $this->assertCount(1, $this->tasksOf($withdrawn));

        $this->asSomeone(fn (): mixed => $this->app->make(Violations::class)->withdraw($violation, 'Mistaken.', ActedBy::system()));
        $this->assertSame([], $this->tasksOf($withdrawn));
        $this->travel(5)->days();
        $this->assertSame([], $this->tasksOf($expiring));
    }

    public function test_a_suspension_after_answers_the_suspension_threshold_and_not_the_ending_one(): void
    {
        $suspendLevel = $this->person();
        $this->violationOf($suspendLevel, $this->violationType(2, 365));
        $endLevel = $this->person();
        $this->violationOf($endLevel, $this->violationType(3, 365));
        $suspensions = $this->app->make(SuspensionRepository::class);
        $board = $this->admin();

        foreach ([$suspendLevel, $endLevel] as $person) {
            $this->asSomeone(fn (): mixed => $suspensions->suspend($person, 'Violations.', ActedBy::person($board)));
        }

        $this->assertSame([], $this->tasksOf($suspendLevel));
        $this->assertCount(1, $this->tasksOf($endLevel));
    }

    public function test_a_membership_ended_after_answers_either_threshold_once_its_last_day_comes(): void
    {
        $memberships = $this->app->make(MembershipFixture::class);
        [$now, $later] = [$this->asSomeone(fn (): Membership => $memberships->inGoodStanding()), $this->asSomeone(fn (): Membership => $memberships->inGoodStanding())];
        $atEnd = $this->stored(Person::class)->whereKey($now->person_id)->sole();
        $atSuspension = $this->stored(Person::class)->whereKey($later->person_id)->sole();
        $this->violationOf($atEnd, $this->violationType(3, 365));
        $this->violationOf($atSuspension, $this->violationType(2, 365));
        $service = $this->app->make(MembershipService::class);

        $this->assertInstanceOf(Membership::class, $this->asSomeone(fn (): mixed => $service->end($now, null, 'Ended for violations.', ActedBy::system())));
        $this->assertInstanceOf(Membership::class, $this->asSomeone(fn (): mixed => $service->end($later, $memberships->day(10), 'Ended for violations.', ActedBy::system())));

        $this->assertSame([], $this->tasksOf($atEnd));
        $this->assertCount(1, $this->tasksOf($atSuspension), 'An end set for a later day removes nothing until that day.');
        $this->travel(11)->days();
        $this->assertSame([], $this->tasksOf($atSuspension));
    }

    /**
     * The ids of the violations the task list's tasks about a person are about.
     *
     * @param  Person  $person  The person.
     * @return list<string>
     */
    private function tasksOf(Person $person): array
    {
        $ids = [];
        foreach ($this->app->make(ViolationsTaskList::class)->list() as $detail) {
            if ($detail->person?->id === $person->id) {
                $ids[] = $detail->recordId->value;
            }
        }

        return $ids;
    }
}
