<?php

declare(strict_types=1);

namespace App\Services\ClassRequests;

use App\Contracts\People\PersonRecords;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Http\Resources\Courses\CourseMissing;
use App\Http\Resources\Courses\CourseYours;
use App\Http\Resources\Courses\CourseYoursInstructor;
use App\Models\ClassRequests\ClassRequest;
use App\Models\Courses\Course;
use App\Services\Events\EventAudiences;
use App\Services\InstructorApplications\CourseApplications;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Api\TokenChoice;

/**
 * What each of some courses is to the caller's own person (docs/design.md EVT-17, POR-8): their open
 * request for it, and whether asking for it would be taken now, decided by the one function asking is
 * decided by ({@see ClassRequests::courseAskRefusal()}), with whether the caller is a member asked once,
 * as asking asks it. A token whose scope asking does not take is told it may not ask, with the refusal
 * asking would give it. Whether they are on each course's list of instructors, and active
 * for it, and whether each needs more instructors, are handed in, and with them their open instructor
 * application for each and whether they may apply is worked out by {@see CourseApplications} (EVT-41). A
 * whole page is read in a fixed number of statements.
 */
final readonly class CourseAsks
{
    /**
     * The scopes asking for a class takes, which its operation declares (`requestClass`).
     *
     * @var list<TokenScope>
     */
    public const array ASKING_SCOPES = [TokenScope::Everything];

    /**
     * @param  ClassRequests  $requests  The one decision of asking.
     * @param  ClassRequestReader  $reader  The person's open requests.
     * @param  ClassRequestAnswers  $answers  Each open request as its operations give it.
     * @param  EventAudiences  $audiences  Whether the caller is a member now.
     * @param  PersonRecords  $people  The caller's person.
     * @param  CourseApplications  $applying  Their open instructor application for each, and whether they may apply.
     */
    public function __construct(
        private ClassRequests $requests,
        private ClassRequestReader $reader,
        private ClassRequestAnswers $answers,
        private EventAudiences $audiences,
        private PersonRecords $people,
        private CourseApplications $applying,
    ) {}

    /**
     * What each course is to the caller's person.
     *
     * @param  list<Course>  $courses  The courses, saved.
     * @param  Caller  $caller  Who is calling.
     * @param  array<int, mixed>  $coming  By the row keys of the courses that have a class coming ({@see ClassRequestReader::comingClassesOf()}).
     * @param  array<int, bool>  $instructing  By the row keys of the courses on whose list of instructors the caller's person is, whether they are active for each.
     * @param  array<int, bool>  $needsMore  By the courses' row keys, whether each needs more instructors.
     * @return array<int, CourseYours> By the courses' row keys; empty for a caller with no person.
     */
    public function of(array $courses, Caller $caller, array $coming, array $instructing, array $needsMore): array
    {
        $person = $caller->personId === null || $courses === [] ? null : $this->people->find($caller->personId->value);
        if ($person === null) {
            return [];
        }
        $notMember = $this->audiences->viewerOf($caller)->excluded;
        $outOfScope = TokenChoice::admits($caller, Permission::EventsClassRequestRequest, true, ...self::ASKING_SCOPES) ? null : StandardRefusals::scopeExcludes();
        $open = $this->reader->openForCourses($person->id, array_values(array_unique(array_map(static fn (Course $course): int => $course->id, $courses))));
        $answered = array_combine(array_keys($open), $this->answers->of(array_values($open)));
        $applying = $this->applying->of($courses, $caller, $person, $notMember, $instructing, $needsMore);
        $yours = [];
        foreach ($courses as $course) {
            $refusal = $outOfScope ?? $this->requests->courseAskRefusal($notMember, $course, isset($coming[$course->id]), ($open[$course->id] ?? null) instanceof ClassRequest);
            $yours[$course->id] = new CourseYours(
                $answered[$course->id] ?? null,
                $refusal === null,
                $refusal === null ? null : new CourseMissing($refusal->code, $refusal->message),
                isset($instructing[$course->id]) ? new CourseYoursInstructor($instructing[$course->id]) : null,
                isset($applying[$course->id]) ? $applying[$course->id]->application : null,
                isset($applying[$course->id]) && $applying[$course->id]->mayApply,
            );
        }

        return $yours;
    }
}
