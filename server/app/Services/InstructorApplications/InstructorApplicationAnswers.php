<?php

declare(strict_types=1);

namespace App\Services\InstructorApplications;

use App\Enums\InstructorApplications\InstructorApplicationStatus;
use App\Http\Resources\Courses\CourseSummary;
use App\Http\Resources\InstructorApplications\InstructorApplication as InstructorApplicationAnswer;
use App\Http\Resources\Roles\PersonSummary;
use App\Models\Courses\Course;
use App\Models\InstructorApplications\InstructorApplication;
use App\Models\People\Person;

/**
 * The answers of instructor applications (docs/design.md EVT-41): each with its person, its course and its
 * status, for a page in two statements, or in none where the people and the courses are in hand.
 */
final readonly class InstructorApplicationAnswers
{
    /**
     * The answers for applications, in the order given, their people and courses read in one statement
     * each.
     *
     * @param  list<InstructorApplication>  $applications  The applications.
     * @return list<InstructorApplicationAnswer>
     *
     * @throws \LogicException When an application names a course not on record.
     */
    public function of(array $applications): array
    {
        if ($applications === []) {
            return [];
        }
        $people = Person::query()->whereKey(array_values(array_unique(array_map(static fn (InstructorApplication $application): int => $application->person_id, $applications))))->get()->keyBy('id')->all();
        $courses = Course::query()->whereKey(array_values(array_unique(array_map(static fn (InstructorApplication $application): int => $application->course_id, $applications))))->get()->keyBy('id')->all();

        return $this->withKnown($applications, $people, $courses);
    }

    /**
     * The answers for applications, in the order given, with their people and courses handed in, so
     * nothing more is read.
     *
     * @param  list<InstructorApplication>  $applications  The applications.
     * @param  array<int, Person>  $people  Their people, by row key.
     * @param  array<int, Course>  $courses  Their courses, by row key.
     * @return list<InstructorApplicationAnswer>
     *
     * @throws \LogicException When an application names a course not handed in.
     */
    public function withKnown(array $applications, array $people, array $courses): array
    {
        return array_map(static function (InstructorApplication $application) use ($people, $courses): InstructorApplicationAnswer {
            $person = $people[$application->person_id] ?? null;
            $course = $courses[$application->course_id] ?? null;
            if (! $course instanceof Course) {
                throw new \LogicException('An instructor application names a course on record.');
            }

            return new InstructorApplicationAnswer(
                $application->publicId(),
                $person instanceof Person ? PersonSummary::of($person) : null,
                new CourseSummary($course->publicId(), $course->name),
                $application->note,
                InstructorApplicationStatus::of($application->ended_as),
                $application->created_at,
                $application->ended_at,
            );
        }, $applications);
    }
}
