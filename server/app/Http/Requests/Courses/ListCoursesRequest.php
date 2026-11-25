<?php

declare(strict_types=1);

namespace App\Http\Requests\Courses;

use App\Enums\Catalogue\Permission;
use App\Enums\Courses\CourseSort;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\Events\EventFields;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use App\Support\Contract\QueryBoolean;
use App\Support\Contract\ShownWith;
use Illuminate\Validation\Rule;

/**
 * The input of listing the courses (docs/design.md EVT-17, EVT-18, REP-10, EVT-41, CERT-11, ADM-1): words
 * to search for in the name; only those with a class coming, or only those with none; only those that need a teacher, or not; only those not
 * meeting demand, or not; only those that need more instructors, or not; only those a person is on the
 * list of instructors of; in the order asked, by name or by the last class, by name where none is sent;
 * a page at a time. The two filters on demand are taken only from a caller who
 * reads the demand for every course, and a person other than the caller's own only from one who sees the
 * instructors of every course.
 */
#[Describes('Words to find in the name, case ignored. A course is listed where every word is found.', field: 'search')]
#[Describes('`true` for only the courses with a class coming, `false` for only those with none. Left out for both.', field: 'scheduled')]
#[Describes('`true` for only the courses that need a teacher, `false` for only those that do not. Left out for both. Taken only from a caller who reads the demand for every course.', field: 'needsTeacher')]
#[Describes('`true` for only the courses not meeting demand, `false` for only those that are. Left out for both. Taken only from a caller who reads the demand for every course.', field: 'notMeetingDemand')]
#[Describes('`true` for only the courses that need more instructors, `false` for only those that do not. Left out for both.', field: 'needsMoreInstructors')]
#[Describes('Only the courses this person is on the list of instructors of. The caller\'s own person is taken from anyone; another person only from a caller who sees the instructors of every course.', field: 'instructorId')]
#[Describes('The field to sort on: `name`, or `lastClass`, when its last class started. A leading minus sorts from last to first. A course never offered stands as the oldest. By name where left out.', field: 'sort')]
#[Filter('search', reads: 'name')]
#[Filter('scheduled', reads: 'nextClass')]
#[Filter('needsTeacher', reads: 'demand')]
#[Filter('notMeetingDemand', reads: 'demand')]
#[Filter('needsMoreInstructors')]
#[Filter('instructorId', shownWith: new ShownWith(Permission::EventsCourseInstructorView))]
final class ListCoursesRequest extends ApiRequest
{
    use PagedRequest;

    /**
     * The search and the filters, then the page.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'search' => ['sometimes', 'string', 'min:2', 'max:100'],
            'scheduled' => ['sometimes', new QueryBoolean],
            'needsTeacher' => ['sometimes', new QueryBoolean],
            'notMeetingDemand' => ['sometimes', new QueryBoolean],
            'needsMoreInstructors' => ['sometimes', new QueryBoolean],
            'instructorId' => ['sometimes', 'string', EventFields::ID_PATTERN],
            'sort' => ['sometimes', Rule::enum(CourseSort::class)],
            ...$this->pageRules(),
        ];
    }

    /**
     * The words searched for, each to be found in the name; none for any name.
     *
     * @return list<string>
     */
    public function words(): array
    {
        $search = $this->validated('search');
        $words = is_string($search) ? preg_split('/\s+/u', trim($search), -1, PREG_SPLIT_NO_EMPTY) : [];

        return $words === false ? [] : $words;
    }

    /**
     * Only the courses with a class coming, or only those with none; null for both.
     */
    public function scheduled(): ?bool
    {
        return $this->flag('scheduled');
    }

    /**
     * Only the courses that need a teacher, or only those that do not; null for both.
     */
    public function needsTeacher(): ?bool
    {
        return $this->flag('needsTeacher');
    }

    /**
     * Only the courses not meeting demand, or only those that are; null for both.
     */
    public function notMeetingDemand(): ?bool
    {
        return $this->flag('notMeetingDemand');
    }

    /**
     * Only the courses that need more instructors, or only those that do not; null for both.
     */
    public function needsMoreInstructors(): ?bool
    {
        return $this->flag('needsMoreInstructors');
    }

    /**
     * Only the courses the person of this public id is on the list of instructors of; null for any.
     */
    public function instructorId(): ?string
    {
        $id = $this->validated('instructorId');

        return is_string($id) ? $id : null;
    }

    /**
     * The order asked for; by name where none is sent.
     */
    public function sort(): CourseSort
    {
        $sort = $this->validated('sort');

        return is_string($sort) ? CourseSort::from($sort) : CourseSort::Name;
    }

    /**
     * Whether a filter of the query asks for only true, only false, or was left out.
     *
     * @param  'scheduled'|'needsTeacher'|'notMeetingDemand'|'needsMoreInstructors'  $field  The filter.
     */
    private function flag(string $field): ?bool
    {
        $value = $this->validated($field);

        return match (true) {
            $value === true || $value === 'true' => true,
            $value === false || $value === 'false' => false,
            default => null,
        };
    }
}
