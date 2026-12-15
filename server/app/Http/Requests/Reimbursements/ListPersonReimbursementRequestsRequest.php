<?php

declare(strict_types=1);

namespace App\Http\Requests\Reimbursements;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Http\Requests\Sessions\SessionFields;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;

/**
 * The input of listing one person's reimbursement requests (docs/design.md PAY-78): one session's, or those
 * standing some ways, where asked, and the page.
 */
#[Describes('Only the requests on this session, as the session\'s card asks. An id that names no session lists nothing.', field: 'sessionId')]
#[Describes('Only requests that stand one of these ways, by their values with a comma between, as `waiting`. Left out for every request.', field: 'state')]
#[Filter('sessionId', reads: 'session')]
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
            'sessionId' => ['sometimes', 'string', SessionFields::ID_PATTERN],
            ...$this->stateRules(),
            ...$this->pageRules(),
        ];
    }

    /**
     * The class asked for; null where none was sent.
     */
    public function sessionId(): ?string
    {
        $value = $this->validated('sessionId');

        return is_string($value) ? $value : null;
    }
}
