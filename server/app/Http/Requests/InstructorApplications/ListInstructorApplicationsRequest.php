<?php

declare(strict_types=1);

namespace App\Http\Requests\InstructorApplications;

use App\Enums\InstructorApplications\InstructorApplicationStatus;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\Courses\CourseFields;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use Illuminate\Validation\Rule;

/**
 * The input of listing instructor applications (docs/design.md EVT-41): only those for one course, or of
 * one status, a page at a time.
 */
#[Describes('Only the applications for this course, by its id.', field: 'courseId')]
#[Describes('Only the applications of this status.', field: 'status')]
#[Filter('courseId', reads: 'course')]
#[Filter('status')]
final class ListInstructorApplicationsRequest extends ApiRequest
{
    use PagedRequest;

    /**
     * The filters, then the page.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'courseId' => ['sometimes', 'string', CourseFields::ID_PATTERN],
            'status' => ['sometimes', Rule::enum(InstructorApplicationStatus::class)],
            ...$this->pageRules(),
        ];
    }

    /**
     * The course whose applications are asked for; null for any.
     */
    public function courseId(): ?string
    {
        $id = $this->validated('courseId');

        return is_string($id) ? $id : null;
    }

    /**
     * Only applications of this status; null for any.
     */
    public function status(): ?InstructorApplicationStatus
    {
        $status = $this->validated('status');

        return is_string($status) ? InstructorApplicationStatus::from($status) : null;
    }
}
