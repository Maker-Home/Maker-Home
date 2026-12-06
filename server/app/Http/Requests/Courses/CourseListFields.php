<?php

declare(strict_types=1);

namespace App\Http\Requests\Courses;

use App\Enums\Courses\CourseSort;
use App\Http\Requests\Events\EventFields;
use App\Http\Requests\RetiredFilter;
use App\Support\Contract\QueryBoolean;
use Illuminate\Validation\Rule;

/**
 * The fields that say which courses a list of them keeps and in what order (docs/design.md ADM-1, API-5,
 * EVT-17, EVT-18, REP-10, EVT-41, CERT-11, EVT-29): words to search for in the name, whether a class is coming,
 * whether it needs a teacher, whether it is meeting demand, whether it needs more instructors, a person on
 * its list of instructors, a category it names and the order, each optional, as a list of courses and a course's place in it
 * both read them.
 */
trait CourseListFields
{
    /**
     * The rules of the search, the filters and the order.
     *
     * @return array<string, list<mixed>>
     */
    protected function listRules(): array
    {
        return [
            'search' => ['sometimes', 'string', 'min:2', 'max:100'],
            'scheduled' => ['sometimes', new QueryBoolean],
            'needsTeacher' => ['sometimes', new QueryBoolean],
            'notMeetingDemand' => ['sometimes', new QueryBoolean],
            'needsMoreInstructors' => ['sometimes', new QueryBoolean],
            'instructorId' => ['sometimes', 'string', EventFields::ID_PATTERN],
            'categoryId' => ['sometimes', 'string', EventFields::ID_PATTERN],
            'sort' => ['sometimes', Rule::enum(CourseSort::class)],
            ...RetiredFilter::rules(),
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
     * Only the courses that name the category of this public id; null for any.
     */
    public function categoryId(): ?string
    {
        $id = $this->validated('categoryId');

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
     * Whether the retired courses alone are asked for; false for those not retired.
     */
    public function retired(): bool
    {
        return RetiredFilter::of($this);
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
