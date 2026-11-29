<?php

declare(strict_types=1);

namespace App\Http\Requests\RecurringItems;

use App\Enums\Items\RecurringItemState;
use App\Enums\Memberships\MembershipBiller;
use App\Http\Requests\Memberships\PlanFields;
use App\Services\Items\RecurringItemListFilters;
use App\Support\Contract\QueryBoolean;
use Illuminate\Validation\Rule;

/**
 * The fields that say which holdings the list of holdings keeps (docs/design.md SVC-7, SVC-11, ADM-1): words to
 * find in the holder's name, the item, the state today, a last paid day, whether it is included and who bills
 * it, each optional, as the list and a holding's place in it both read them ({@see listFilters()}). Whether
 * the item exists is the operation's to answer, with `unknownReference`.
 */
trait RecurringItemListFields
{
    /**
     * The rules of the filters.
     *
     * @return array<string, list<mixed>>
     */
    protected function listRules(): array
    {
        return [
            'search' => ['sometimes', 'string', 'min:2', 'max:100'],
            'itemId' => ['sometimes', 'string', PlanFields::ID_PATTERN],
            'state' => ['sometimes', Rule::enum(RecurringItemState::class)],
            'expiringBefore' => ['sometimes', 'string', PlanFields::DAY_FORMAT],
            'included' => ['sometimes', new QueryBoolean],
            'billedBy' => ['sometimes', Rule::enum(MembershipBiller::class)],
        ];
    }

    /**
     * The filters sent, as the list and a holding's place in it both take them: the search split on white
     * space.
     */
    public function listFilters(): RecurringItemListFilters
    {
        $search = $this->validated('search');
        $words = is_string($search) ? preg_split('/\s+/u', trim($search), -1, PREG_SPLIT_NO_EMPTY) : [];
        $itemId = $this->validated('itemId');
        $state = $this->validated('state');
        $expiringBefore = $this->validated('expiringBefore');
        $included = $this->validated('included');
        $billedBy = $this->validated('billedBy');

        return new RecurringItemListFilters(
            $words === false ? [] : $words,
            is_string($itemId) ? $itemId : null,
            is_string($state) ? RecurringItemState::from($state) : null,
            is_string($expiringBefore) ? $expiringBefore : null,
            match (true) {
                $included === true || $included === 'true' => true,
                $included === false || $included === 'false' => false,
                default => null,
            },
            is_string($billedBy) ? MembershipBiller::from($billedBy) : null,
        );
    }
}
