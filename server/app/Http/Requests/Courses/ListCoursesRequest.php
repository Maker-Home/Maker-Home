<?php

declare(strict_types=1);

namespace App\Http\Requests\Courses;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Http\Requests\RetiredFilter;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use App\Support\Contract\InputDefault;
use App\Support\Contract\ShownWith;

/**
 * The input of listing the courses (docs/design.md EVT-17, EVT-18, REP-10, EVT-41, CERT-11, ADM-1, EVT-29): words
 * to search for in the name; only those with a class coming, or only those with none; only those that need a teacher, or not; only those not
 * meeting demand, or not; only those that need more instructors, or not; only those a person is on the
 * list of instructors of; only those that name a category; in the order asked, by name or by the last class, by name where none is sent;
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
#[Describes('Only the courses that name this category. A category that names nothing lists nothing.', field: 'categoryId')]
#[Describes('The field to sort on: `name`, or `lastClass`, when its last class started. A leading minus sorts from last to first. A course never offered stands as the oldest. By name where left out.', field: 'sort')]
#[Filter('search', reads: 'name')]
#[Filter('scheduled', reads: 'nextClass')]
#[Filter('needsTeacher', reads: 'demand')]
#[Filter('notMeetingDemand', reads: 'demand')]
#[Filter('needsMoreInstructors')]
#[Filter('instructorId', shownWith: new ShownWith(Permission::EventsCourseInstructorView))]
#[Filter('categoryId', reads: 'categories')]
#[Describes(RetiredFilter::WORDS, field: RetiredFilter::FIELD)]
#[InputDefault(RetiredFilter::FIELD, false)]
#[Filter(RetiredFilter::FIELD, reads: 'retiredAt')]
final class ListCoursesRequest extends ApiRequest
{
    use CourseListFields;
    use PagedRequest;

    /**
     * The search and the filters, then the page.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [...$this->listRules(), ...$this->pageRules()];
    }
}
