<?php

declare(strict_types=1);

namespace App\Http\Requests\InstructorPay;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Events\EventFields;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;

/**
 * The input of listing one instructor's reimbursement requests (docs/design.md INS-12): one class's, or those
 * standing some ways, where asked, and the page.
 */
#[Describes('Only the requests on this class, as the class\'s card asks. An id that names no class lists nothing.', field: 'eventId')]
#[Describes('Only requests that stand one of these ways, by their values with a comma between, as `waiting`. Left out for every request.', field: 'state')]
#[Filter('eventId', reads: 'event')]
#[Filter('state')]
final class ListPersonReimbursementRequestsRequest extends ApiRequest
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
            'eventId' => ['sometimes', 'string', EventFields::ID_PATTERN],
            ...$this->stateRules(),
            ...$this->pageRules(),
        ];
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
