<?php

declare(strict_types=1);

namespace Tests\Feature\ClassDemand;

use App\Enums\Catalogue\QueueKey;
use App\Models\Courses\Course;
use App\Services\Courses\Courses;
use App\Support\Queues\QueueDeclaration;
use App\Support\Queues\QueueDeclarations;
use App\Support\Queues\QueueFact;

/**
 * The events role's queue of class demand (docs/design.md EVT-20, REP-10, QUE-2, QUE-3): a course is an
 * item while it needs a teacher or is not meeting demand, about the course and no person, and leaves by
 * itself when that is no longer so. A retired course is never one.
 */
final class ClassDemandQueueTest extends ClassDemandTestCase
{
    public function test_a_course_that_needs_a_teacher_arrives_and_leaves_once_a_class_is_coming(): void
    {
        $queue = $this->queue();
        $this->assertSame(['Class demand', ['Events']], [$queue->name, $queue->startingRoles]);
        $course = $this->demandCourse();
        $this->asked($course);
        $this->asked($course);
        $before = $queue->reader()->count();
        $belowThreshold = $this->itemOf($course);
        $this->assertNull($belowThreshold);

        $this->asked($course);
        $item = $this->itemOf($course);
        $this->assertNotNull($item);
        $this->assertSame(['course', null], [$item->type->value, $item->person]);
        $this->assertSame($before + 1, $queue->reader()->count());
        $this->assertContains($course->public_id, array_map(static fn (QueueFact $fact): string => $fact->recordId->value, $queue->reader()->items()));

        $this->classIn($course, 48);
        $this->assertNull($this->itemOf($course));
        $this->assertSame($before, $queue->reader()->count());
    }

    public function test_a_course_not_meeting_demand_is_an_item_from_its_last_class_s_start_until_it_is_retired(): void
    {
        $course = $this->demandCourse();
        $this->filledClass($course, 24, 1);
        $this->filledClass($course, 48, 1);
        $beforeStart = $this->itemOf($course);
        $this->assertNull($beforeStart, 'Nothing has started.');

        $this->travel(50)->hours();
        $item = $this->itemOf($course);
        $this->assertNotNull($item);
        $this->assertEqualsWithDelta(now()->subHours(2)->getTimestamp(), $item->since->getTimestamp(), 3600, 'Since its last class began.');

        $courses = $this->app->make(Courses::class);
        $courses->retire($courses->record($course->public_id) ?? throw new \LogicException('The course is on record.'));
        $this->assertNull($this->itemOf($course));
    }

    /**
     * The queue as declared.
     */
    private function queue(): QueueDeclaration
    {
        $queue = $this->app->make(QueueDeclarations::class)->find(QueueKey::ClassDemand);
        $this->assertNotNull($queue);

        return $queue;
    }

    /**
     * The queue's item about a course; null while it is in none.
     *
     * @param  Course  $course  The course.
     */
    private function itemOf(Course $course): ?QueueFact
    {
        return $this->queue()->reader()->find($course->publicId());
    }
}
