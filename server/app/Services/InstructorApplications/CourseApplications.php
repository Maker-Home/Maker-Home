<?php

declare(strict_types=1);

namespace App\Services\InstructorApplications;

use App\Contracts\EventGround\CourseInstructorList;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Models\Courses\Course;
use App\Models\People\Person;
use App\Support\Api\Caller;
use App\Support\Api\TokenChoice;
use App\Support\InstructorApplications\CourseApplying;
use App\Support\Refusal;

/**
 * What each of some courses is to the caller's own person as one who may apply to teach it (docs/design.md
 * EVT-41, POR-12): their open instructor application for it, and whether applying would be taken now,
 * decided by the one function applying is decided by ({@see InstructorApplications::applyRefusal()}). A
 * token whose scope applying does not take may not apply. Whether they are a member,
 * on each course's list of instructors, and whether each course needs more instructors, are handed in. A
 * whole page is read in two statements at most: their open applications for the page's courses, and, for
 * a person who is not a member and is on some course's list, whether one of those courses is in use.
 * While the migration that adds the applications is pending, they have none.
 */
final readonly class CourseApplications
{
    /**
     * The scopes applying to teach takes, which its operation declares (`applyToTeach`).
     *
     * @var list<TokenScope>
     */
    public const array APPLYING_SCOPES = [TokenScope::Everything];

    /**
     * @param  InstructorApplications  $applications  The one decision of applying.
     * @param  InstructorApplicationReader  $reader  The person's open applications.
     * @param  InstructorApplicationAnswers  $answers  Each open application as its operations give it.
     * @param  InstructorApplicationTables  $tables  Whether the applications are kept yet.
     * @param  CourseInstructorList  $instructors  Whether the person is on the list of a course in use.
     */
    public function __construct(
        private InstructorApplications $applications,
        private InstructorApplicationReader $reader,
        private InstructorApplicationAnswers $answers,
        private InstructorApplicationTables $tables,
        private CourseInstructorList $instructors,
    ) {}

    /**
     * What each course is to the caller's person.
     *
     * @param  list<Course>  $courses  The courses, saved.
     * @param  Caller  $caller  Who is calling, whose token's scope is asked.
     * @param  Person  $person  The caller's own person.
     * @param  ?Refusal  $notMember  Null for a person who is a member now; for anyone else, the refusal with code `audienceExcludes` that names the members.
     * @param  array<int, bool>  $instructing  By the row keys of the courses, retired ones included, on whose list of instructors the person is.
     * @param  array<int, bool>  $needsMore  By the courses' row keys, whether each needs more instructors.
     * @return array<int, CourseApplying> By the courses' row keys.
     */
    public function of(array $courses, Caller $caller, Person $person, ?Refusal $notMember, array $instructing, array $needsMore): array
    {
        if ($courses === []) {
            return [];
        }
        $keys = array_values(array_unique(array_map(static fn (Course $course): int => $course->id, $courses)));
        $open = $this->tables->areThere() ? $this->reader->openForCourses($person->id, $keys) : [];
        $byKey = [];
        foreach ($courses as $course) {
            $byKey[$course->id] = $course;
        }
        $answered = $open === [] ? [] : array_combine(array_keys($open), $this->answers->withKnown(array_values($open), [$person->id => $person], $byKey));
        $inScope = TokenChoice::admits($caller, Permission::EventsInstructorApplicationApply, true, ...self::APPLYING_SCOPES);
        // Only a person who is not a member is asked whether they teach a course in use, and only where they are on some list.
        $teachesAny = $notMember !== null && $instructing !== [] && $this->instructors->teachesAny($person->id);
        $applying = [];
        foreach ($courses as $course) {
            $refusal = $this->applications->applyRefusal($notMember, $teachesAny, $course, isset($instructing[$course->id]), $needsMore[$course->id] ?? false, isset($open[$course->id]));
            $applying[$course->id] = new CourseApplying($answered[$course->id] ?? null, $inScope && $refusal === null);
        }

        return $applying;
    }
}
