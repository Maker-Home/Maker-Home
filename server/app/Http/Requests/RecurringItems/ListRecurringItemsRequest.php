<?php

declare(strict_types=1);

namespace App\Http\Requests\RecurringItems;

use App\Enums\Items\RecurringItemState;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\Memberships\PlanFields;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use Illuminate\Validation\Rule;

/**
 * The input of listing holdings of extra items (docs/design.md SVC-7, API-5): the item, the state
 * today and a last paid day to keep to, each optional, and the page. Whether the item exists is the
 * operation's to answer, with `unknownReference`.
 */
#[Describes('Only holdings of this service.', field: 'itemId')]
#[Describes('Only holdings that stand so today.', field: 'state')]
#[Describes('Only holdings active or in grace today whose last paid day is before this day, in the organization\'s days.', field: 'expiringBefore')]
#[Filter('itemId', reads: 'item')]
#[Filter('state')]
#[Filter('expiringBefore', reads: 'paidThrough')]
final class ListRecurringItemsRequest extends ApiRequest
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
            'itemId' => ['sometimes', 'string', PlanFields::ID_PATTERN],
            'state' => ['sometimes', Rule::enum(RecurringItemState::class)],
            'expiringBefore' => ['sometimes', 'string', PlanFields::DAY_FORMAT],
            ...$this->pageRules(),
        ];
    }

    /**
     * The public id of the item to keep to; null for every item.
     */
    public function itemId(): ?string
    {
        $itemId = $this->validated('itemId');

        return is_string($itemId) ? $itemId : null;
    }

    /**
     * The state to keep to; null for every state.
     */
    public function state(): ?RecurringItemState
    {
        $state = $this->validated('state');

        return is_string($state) ? RecurringItemState::from($state) : null;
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
