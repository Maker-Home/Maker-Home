<?php

declare(strict_types=1);

namespace App\Http\Requests\InstructorPay;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Events\EventFields;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;

/**
 * The input of listing every reimbursement request (docs/design.md INS-10, INS-12): one instructor's, one
 * class's, or those standing some ways, where asked, and the page.
 */
#[Describes('Only the requests of this instructor. An id that names nobody lists nothing.', field: 'personId')]
#[Describes('Only the requests on this class. An id that names no class lists nothing.', field: 'eventId')]
#[Describes('Only requests that stand one of these ways, by their values with a comma between, as `waiting` or `approved,voided`. Left out for every request.', field: 'state')]
#[Filter('personId', reads: 'instructor')]
#[Filter('eventId', reads: 'event')]
#[Filter('state')]
final class ListReimbursementRequestsRequest extends ApiRequest
{
    use PagedRequest;
    use ReimbursementRequestStates;

    /**
     * The fields.
     *
     * @return array<string, mixed>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'personId' => ['sometimes', 'string', EventFields::ID_PATTERN],
            'eventId' => ['sometimes', 'string', EventFields::ID_PATTERN],
            ...$this->stateRules(),
            ...$this->pageRules(),
        ];
    }

    /**
     * The instructor asked for; null where none was sent.
     */
    public function personId(): ?string
    {
        $value = $this->validated('personId');

        return is_string($value) ? $value : null;
    }

    /**
     * The class asked for; null where none was sent.
     */
    public function eventId(): ?string
    {
        $value = $this->validated('eventId');

        return is_string($value) ? $value : null;
    }
}
