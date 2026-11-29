<?php

declare(strict_types=1);

namespace App\Services\Items;

use App\Enums\Items\RecurringItemState;
use App\Enums\Memberships\MembershipBiller;

/**
 * Which holdings the list of holdings keeps (docs/design.md SVC-7, SVC-11, ADM-1), as the list and a holding's
 * place in it both take them ({@see RecurringItemList}): each filter optional.
 */
final readonly class RecurringItemListFilters
{
    /**
     * @param  list<string>  $words  Words each found in the holder's name; none for no search.
     * @param  ?string  $itemId  Only holdings of this item, by its public id; null for every item.
     * @param  ?RecurringItemState  $state  Only holdings that stand so today; null for every state.
     * @param  ?string  $expiringBefore  Only holdings active or in grace today whose last paid day is before this day, `Y-m-d`; null for none.
     * @param  ?bool  $included  Only the included holdings, or only those not included; null for both.
     * @param  ?MembershipBiller  $billedBy  Only holdings this system bills, or only those the store bills; null for both.
     */
    public function __construct(
        public array $words = [],
        public ?string $itemId = null,
        public ?RecurringItemState $state = null,
        public ?string $expiringBefore = null,
        public ?bool $included = null,
        public ?MembershipBiller $billedBy = null,
    ) {}

    /**
     * Whether any filter is asked, a search among them.
     */
    public function asked(): bool
    {
        return $this->words !== [] || $this->itemId !== null || $this->state !== null || $this->expiringBefore !== null || $this->included !== null || $this->billedBy !== null;
    }
}
