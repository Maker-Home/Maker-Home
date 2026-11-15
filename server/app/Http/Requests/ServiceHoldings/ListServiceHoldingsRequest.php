<?php

declare(strict_types=1);

namespace App\Http\Requests\ServiceHoldings;

use App\Enums\Services\ServiceHoldingState;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\Memberships\PlanFields;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use Illuminate\Validation\Rule;

/**
 * The input of listing holdings of extra services (docs/design.md SVC-7, API-5): the service, the state
 * today and a last paid day to keep to, each optional, and the page. Whether the service exists is the
 * operation's to answer, with `unknownReference`.
 */
#[Describes('Only holdings of this service.', field: 'serviceId')]
#[Describes('Only holdings that stand so today.', field: 'state')]
#[Describes('Only holdings active or in grace today whose last paid day is before this day, in the organization\'s days.', field: 'expiringBefore')]
final class ListServiceHoldingsRequest extends ApiRequest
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
            'serviceId' => ['sometimes', 'string', PlanFields::ID_PATTERN],
            'state' => ['sometimes', Rule::enum(ServiceHoldingState::class)],
            'expiringBefore' => ['sometimes', 'string', PlanFields::DAY_FORMAT],
            ...$this->pageRules(),
        ];
    }

    /**
     * The public id of the service to keep to; null for every service.
     */
    public function serviceId(): ?string
    {
        $serviceId = $this->validated('serviceId');

        return is_string($serviceId) ? $serviceId : null;
    }

    /**
     * The state to keep to; null for every state.
     */
    public function state(): ?ServiceHoldingState
    {
        $state = $this->validated('state');

        return is_string($state) ? ServiceHoldingState::from($state) : null;
    }

    /**
     * The day a last paid day is kept before, `Y-m-d`; null for none.
     */
    public function expiringBefore(): ?string
    {
        $day = $this->validated('expiringBefore');

        return is_string($day) ? $day : null;
    }
}
