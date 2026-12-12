<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

use App\Contracts\Events\CourseInstructorList;
use App\Models\Courses\Course;
use App\Models\InstructorApplications\InstructorApplication;
use App\Models\People\Person;
use App\Services\Courses\CourseInstructors;
use App\Services\Courses\Courses;
use App\Services\InstructorApplications\InstructorApplicationReader;
use App\Services\InstructorApplications\InstructorApplications;

/**
 * The chapter of instructor applications (docs/design.md EVT-41, CERT-11), made at the real now through
 * the courses and the instructor applications parts, as an admin and a member would: the first of the
 * set's courses in use with nobody active for it is given one active instructor; the next such course is
 * given one instructor, who is then marked not active; and the first sample member who signs in applies to
 * teach the first three courses in use that they may apply for, each left open for an admin to answer. A person
 * on a course's list already is given no course more, and a person with three applications open is given
 * none more, so a second load on the same day adds nothing.
 */
final readonly class InstructorApplicationSamples implements SampleChapter
{
    /** The roster number of the sample member who is the one active instructor of a course, one of the small set. */
    private const int ACTIVE_TEACHER = 4;

    /** The roster number of the sample member who is the one instructor of a course, and not active for it, one of the small set. */
    private const int RESTING_TEACHER = 67;

    /** The roster number of the sample member who applies to teach, the first sample member who signs in, a member in good standing. */
    private const int APPLICANT = 0;

    /** How many courses the sample member applies to teach. */
    private const int APPLICATIONS = 3;

    /** What the sample member says they know of the course. */
    private const string NOTE = 'I have used this machine at home for years and helped friends learn it.';

    /**
     * @param  InstructorApplications  $applications  Makes the application.
     * @param  InstructorApplicationReader  $reader  The applications open already.
     * @param  Courses  $courses  Each course's record.
     * @param  CourseInstructors  $courseInstructors  Puts a person on a course's list, and marks them not active.
     * @param  CourseInstructorList  $lists  Who is on a course's list, and active for it.
     */
    public function __construct(
        private InstructorApplications $applications,
        private InstructorApplicationReader $reader,
        private Courses $courses,
        private CourseInstructors $courseInstructors,
        private CourseInstructorList $lists,
    ) {}

    /**
     * The chapter's key.
     */
    #[\Override]
    public function key(): string
    {
        return 'instructorApplications';
    }

    /**
     * What it holds.
     */
    #[\Override]
    public function words(): string
    {
        return 'instructor applications';
    }

    /**
     * Nothing is made at the start of the walk.
     *
     * @param  SampleContext  $context  The load.
     */
    #[\Override]
    public function start(SampleContext $context): int
    {
        return 0;
    }

    /**
     * Nothing is done through the walk.
     *
     * @param  SampleContext  $context  The load.
     * @return list<SampleAction>
     */
    #[\Override]
    public function actions(SampleContext $context): array
    {
        return [];
    }

    /**
     * Give a course its one active instructor and another its one instructor not active, and apply to teach
     * a course that needs more instructors.
     *
     * @param  SampleContext  $context  The load.
     */
    #[\Override]
    public function catchUp(SampleContext $context): int
    {
        $inUse = [];
        foreach (array_values($context->courses) as $details) {
            $course = $this->courses->record($details->id);
            if ($course !== null && $course->retired_at === null) {
                $inUse[] = $course;
            }
        }
        $made = 0;
        $made += $this->teacher($inUse, $context->people[self::ACTIVE_TEACHER] ?? null, true);
        $made += $this->teacher($inUse, $context->people[self::RESTING_TEACHER] ?? null, false);
        $applicant = $context->people[self::APPLICANT] ?? null;
        if ($applicant === null) {
            return $made;
        }
        $applied = count($this->reader->openForCourses($applicant->id, array_map(static fn (Course $course): int => $course->id, $inUse)));
        foreach ($inUse as $course) {
            if ($applied >= self::APPLICATIONS) {
                break;
            }
            // The sample member is a member in good standing, so the refusal that names the members is not theirs.
            if ($this->applications->apply($applicant, $course->public_id, self::NOTE, null) instanceof InstructorApplication) {
                $applied++;
                $made++;
            }
        }

        return $made;
    }

    /**
     * Put a person on the list of the first course in use that nobody is active for, active or marked not
     * active; one on a course's list already is left as they are.
     *
     * @param  list<Course>  $inUse  The set's courses in use, in the set's order.
     * @param  ?Person  $person  The person; null where the load has none.
     * @param  bool  $active  Whether they stay active.
     * @return int How many were put on a list: one or none.
     */
    private function teacher(array $inUse, ?Person $person, bool $active): int
    {
        if ($person === null || $this->lists->listCourses($person->id) !== []) {
            return 0;
        }
        foreach ($inUse as $course) {
            if ($this->lists->listActiveInstructors($course->id) !== [] || $this->lists->listInstructors($course->id, [$person->id]) !== []) {
                continue;
            }
            if ($this->courseInstructors->add(null, $course, $person) !== true) {
                return 0;
            }
            if (! $active) {
                $this->courseInstructors->change($course, $person, false);
            }

            return 1;
        }

        return 0;
    }
}
