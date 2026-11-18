<?php

declare(strict_types=1);

namespace App\Http\Requests\EventChangeRequests;

use App\Enums\EventChangeRequests\EventChangeRequestState;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use Illuminate\Validation\Rule;

/**
 * The input of listing requests to move or cancel a class (docs/design.md EVT-11): only those in one
 * state, a page at a time.
 */
#[Describes('Only the requests in this state.', field: 'state')]
#[Filter('state')]
final class ListEventChangeRequestsRequest extends ApiRequest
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
            'state' => ['sometimes', Rule::enum(EventChangeRequestState::class)],
            ...$this->pageRules(),
        ];
    }

    /**
     * Only requests in this state; null for any.
     */
    public function state(): ?EventChangeRequestState
    {
        $state = $this->validated('state');

        return is_string($state) ? EventChangeRequestState::from($state) : null;
    }
}
