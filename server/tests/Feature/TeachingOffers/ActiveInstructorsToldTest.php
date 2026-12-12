<?php

declare(strict_types=1);

namespace Tests\Feature\TeachingOffers;

use App\Enums\Catalogue\HookName;
use App\Services\Courses\CourseInstructors;
use App\Services\TeachingOffers\InstructorsOfTeacherNeeded;
use App\Support\Notifications\NotificationTarget;

/**
 * Who is told that a course or a class needs a teacher (docs/design.md EVT-18, CERT-11): the course's
 * active instructors alone, for both hooks, with the address of the Teaching page. An instructor who is not
 * active is told nothing and still offers to teach.
 */
final class ActiveInstructorsToldTest extends TeachingOffersTestCase
{
    public function test_only_the_active_instructors_are_told_for_a_course_and_for_a_class(): void
    {
        $course = $this->neededCourse();
        [$active] = $this->teacherOf($course);
        [$resting] = $this->teacherOf($course);
        $this->assertFalse($this->app->make(CourseInstructors::class)->change($course, $resting, false));
        $notices = $this->app->make(InstructorsOfTeacherNeeded::class);
        $people = static fn (array $targets): array => array_map(static fn (NotificationTarget $target): ?int => $target->recipient->person?->id, $targets);

        $forCourse = $notices->getTargets($this->notice('course.teacherNeeded'), $this->hook(HookName::CourseTeacherNeeded, ['courseId' => $course->public_id]));
        $this->assertSame([$active->id], $people($forCourse), 'For a course.');
        $this->assertStringEndsWith('/portal/classes', (string) $forCourse[0]->parameters['link']);

        $class = $this->classIn($course, 48);
        $forClass = $notices->getTargets($this->notice('event.teacherNeeded'), $this->hook(HookName::EventTeacherNeeded, ['eventId' => $class->public_id, 'courseId' => $course->public_id]));
        $this->assertSame([$active->id], $people($forClass), 'For a class.');
    }

    public function test_an_instructor_who_is_not_active_still_offers_to_teach(): void
    {
        $course = $this->neededCourse();
        [$resting, $as] = $this->teacherOf($course);
        $this->assertFalse($this->app->make(CourseInstructors::class)->change($course, $resting, false));

        $this->offer($resting, ['courseId' => $course->public_id, 'starts' => $this->starts()], $as)->assertStatus(201);
    }
}
