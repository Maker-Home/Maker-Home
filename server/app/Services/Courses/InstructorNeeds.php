<?php

declare(strict_types=1);

namespace App\Services\Courses;

use App\Contracts\SettingsReader;
use App\Models\Courses\Course;
use App\Support\Courses\CourseSettings;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * The one place where whether a course needs more instructors is worked out (docs/design.md EVT-41,
 * CERT-11, P6): a course not retired needs more while the people active for it, as
 * {@see CourseInstructorCheck::activeCount()} counts them, number the setting
 * `needsMoreInstructorsThreshold` or fewer. A retired course never does. It is written once as SQL, so a
 * course's answer and the list's filter ask the same rule, and nothing of it is stored. A page of courses
 * is read in one statement, however many courses it holds.
 */
final readonly class InstructorNeeds
{
    /**
     * @param  CourseInstructorCheck  $instructors  How many people are active for a course.
     * @param  SettingsReader  $settings  How few active instructors a course needs more at.
     * @param  ConnectionResolverInterface  $connections  Reads the answer. Its default connection is asked at each call.
     */
    public function __construct(
        private CourseInstructorCheck $instructors,
        private SettingsReader $settings,
        private ConnectionResolverInterface $connections,
    ) {}

    /**
     * Whether each of some courses needs more instructors, in one statement.
     *
     * @param  list<Course>  $courses  The courses, saved.
     * @return array<int, bool> By the courses' row keys.
     */
    public function of(array $courses): array
    {
        $keys = array_values(array_unique(array_map(static fn (Course $course): int => $course->id, $courses)));
        if ($keys === []) {
            return [];
        }
        $needs = [];
        foreach ($this->needs($keys)->get() as $row) {
            $needs[(int) $row->id] = (bool) $row->needs_more_instructors;
        }

        return $needs;
    }

    /**
     * Narrow a query of courses to those that need more instructors, or to those that do not, by the same
     * rule a course's answer gives, in the query itself so that its pages stay whole.
     *
     * @param  Builder<Course>  $courses  The query.
     * @param  ?bool  $needsMoreInstructors  Only those that need more, or only those that do not; null for both.
     */
    public function narrow(Builder $courses, ?bool $needsMoreInstructors): void
    {
        if ($needsMoreInstructors === null) {
            return;
        }
        $courses->whereIn('courses.id', $this->needs(null)->select('needs.id')
            ->whereRaw($needsMoreInstructors ? 'needs.needs_more_instructors' : 'NOT needs.needs_more_instructors'));
    }

    /**
     * Some courses, or every one, each with whether it needs more instructors, as a query whose rows are
     * `needs`.
     *
     * @param  ?list<int>  $keys  The courses' row keys; null for every course.
     */
    private function needs(?array $keys): QueryBuilder
    {
        $counted = $this->connections->connection()->table('courses')->select('courses.id', 'courses.retired_at')
            ->selectSub($this->instructors->activeCount(), 'active_count')
            ->when($keys !== null, static fn (QueryBuilder $some): QueryBuilder => $some->whereIn('courses.id', $keys ?? []));

        $judged = $this->connections->connection()->table($counted, 'counted')->select('counted.id')
            ->selectRaw('(counted.retired_at IS NULL AND counted.active_count <= ?) AS needs_more_instructors', [$this->settings->integer(CourseSettings::NEEDS_MORE_INSTRUCTORS_THRESHOLD)]);

        return $this->connections->connection()->table($judged, 'needs')->select('needs.*');
    }
}
