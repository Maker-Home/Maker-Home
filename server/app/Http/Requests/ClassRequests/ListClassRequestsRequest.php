<?php

declare(strict_types=1);

namespace App\Http\Requests\ClassRequests;

use App\Enums\ClassRequests\ClassRequestStatus;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\Courses\CourseFields;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use App\Support\Contract\QueryBoolean;
use Illuminate\Validation\Rule;

/**
 * The input of listing class requests (docs/design.md EVT-17): only those for one course, of one status,
 * or only suggestions or only asks for a course, a page at a time.
 */
#[Describes('Only the requests for this course, by its id, a suggestion put under it among them.', field: 'courseId')]
#[Describes('Only the requests of this status.', field: 'status')]
#[Describes('`true` for only suggestions, `false` for only asks for a course. Left out for both.', field: 'suggestion')]
#[Filter('courseId', reads: 'course')]
#[Filter('status')]
#[Filter('suggestion')]
final class ListClassRequestsRequest extends ApiRequest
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
            'status' => ['sometimes', Rule::enum(ClassRequestStatus::class)],
            'suggestion' => ['sometimes', new QueryBoolean],
            ...$this->pageRules(),
        ];
    }

    /**
     * The course whose requests are asked for; null for any.
     */
    public function courseId(): ?string
    {
        $id = $this->validated('courseId');

        return is_string($id) ? $id : null;
    }

    /**
     * Only requests of this status; null for any.
     */
    public function status(): ?ClassRequestStatus
    {
        $status = $this->validated('status');

        return is_string($status) ? ClassRequestStatus::from($status) : null;
    }

    /**
     * Only suggestions, or only asks for a course; null for both.
     */
    public function suggestion(): ?bool
    {
        $value = $this->validated('suggestion');

        return match (true) {
            $value === true || $value === 'true' => true,
            $value === false || $value === 'false' => false,
            default => null,
        };
    }
}
