<?php

declare(strict_types=1);

namespace App\Http\Requests\TeachingOffers;

use App\Enums\TeachingOffers\TeachingOfferStatus;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\Courses\CourseFields;
use App\Http\Requests\Events\EventFields;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use Illuminate\Validation\Rule;

/**
 * The input of listing offers to teach (docs/design.md EVT-18): only those for one course, for one class,
 * or of one status, a page at a time.
 */
#[Describes('Only the offers for this course or a class of it, by its id.', field: 'courseId')]
#[Describes('Only the offers naming this class, by its id: those for it, and the one whose acceptance made it.', field: 'eventId')]
#[Describes('Only the offers of this status.', field: 'status')]
#[Filter('courseId', reads: 'course')]
#[Filter('eventId', reads: 'event')]
#[Filter('status')]
final class ListTeachingOffersRequest extends ApiRequest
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
            'eventId' => ['sometimes', 'string', EventFields::ID_PATTERN],
            'status' => ['sometimes', Rule::enum(TeachingOfferStatus::class)],
            ...$this->pageRules(),
        ];
    }

    /**
     * The course whose offers are asked for; null for any.
     */
    public function courseId(): ?string
    {
        $id = $this->validated('courseId');

        return is_string($id) ? $id : null;
    }

    /**
     * The class whose offers are asked for; null for any.
     */
    public function eventId(): ?string
    {
        $id = $this->validated('eventId');

        return is_string($id) ? $id : null;
    }

    /**
     * Only offers of this status; null for any.
     */
    public function status(): ?TeachingOfferStatus
    {
        $status = $this->validated('status');

        return is_string($status) ? TeachingOfferStatus::from($status) : null;
    }
}
