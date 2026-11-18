<?php

declare(strict_types=1);

namespace App\Http\Requests\Courses;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use App\Support\Contract\QueryBoolean;

/**
 * The input of listing the courses (docs/design.md EVT-17, EVT-18, REP-10): only those with a class
 * coming, or only those with none; only those that need a teacher, or not; only those not meeting
 * demand, or not; a page at a time. The two filters on demand are taken only from a caller who reads the
 * demand for every course.
 */
#[Describes('`true` for only the courses with a class coming, `false` for only those with none. Left out for both.', field: 'scheduled')]
#[Describes('`true` for only the courses that need a teacher, `false` for only those that do not. Left out for both. Taken only from a caller who reads the demand for every course.', field: 'needsTeacher')]
#[Describes('`true` for only the courses not meeting demand, `false` for only those that are. Left out for both. Taken only from a caller who reads the demand for every course.', field: 'notMeetingDemand')]
#[Filter('scheduled', reads: 'nextClass')]
#[Filter('needsTeacher', reads: 'demand')]
#[Filter('notMeetingDemand', reads: 'demand')]
final class ListCoursesRequest extends ApiRequest
{
    use PagedRequest;

    /**
     * The filter, then the page.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'scheduled' => ['sometimes', new QueryBoolean],
            'needsTeacher' => ['sometimes', new QueryBoolean],
            'notMeetingDemand' => ['sometimes', new QueryBoolean],
            ...$this->pageRules(),
        ];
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
     * Whether a filter of the query asks for only true, only false, or was left out.
     *
     * @param  'scheduled'|'needsTeacher'|'notMeetingDemand'  $field  The filter.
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
