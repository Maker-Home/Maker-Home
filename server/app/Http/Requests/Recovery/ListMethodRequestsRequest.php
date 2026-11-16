<?php

declare(strict_types=1);

namespace App\Http\Requests\Recovery;

use App\Enums\Recovery\RecoveryMethodRequestReason;
use App\Enums\Recovery\RecoveryMethodRequestState;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use Illuminate\Validation\Rule;

/**
 * The input of listing the requests that people save a payment method (docs/design.md PAY-49): only one
 * state's or one reason's, each if wanted, and the page.
 */
#[Describes('Only requests in this state: pending while the person has saved no method since, saved once they have.', field: 'state')]
#[Describes('Only requests made for this reason.', field: 'reason')]
final class ListMethodRequestsRequest extends ApiRequest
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
            'state' => ['sometimes', Rule::enum(RecoveryMethodRequestState::class)],
            'reason' => ['sometimes', Rule::enum(RecoveryMethodRequestReason::class)],
            ...$this->pageRules(),
        ];
    }

    /**
     * The state asked for; null for every state.
     */
    public function state(): ?RecoveryMethodRequestState
    {
        $state = $this->validated('state');

        return is_string($state) ? RecoveryMethodRequestState::from($state) : null;
    }

    /**
     * The reason asked for; null for every reason.
     */
    public function reason(): ?RecoveryMethodRequestReason
    {
        $reason = $this->validated('reason');

        return is_string($reason) ? RecoveryMethodRequestReason::from($reason) : null;
    }
}
