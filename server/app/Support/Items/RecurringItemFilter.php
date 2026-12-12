<?php

declare(strict_types=1);

namespace App\Support\Items;

use App\Enums\Items\RecurringItemState;
use App\Enums\Memberships\MembershipBiller;

/**
 * What a list of holdings of extra items keeps to (docs/design.md SVC-7, API-5): one item, one
 * holder, one person who holds or pays, a state today, a last paid day before a day, and whether its
 * latest term was given under an item's included units (SVC-11), who bills it (MIG-28), and words found in
 * its holder's name as the list of people finds them (ADM-1), each optional.
 */
final readonly class RecurringItemFilter
{
    /**
     * @param  ?int  $itemKey  Only holdings of this item, by its row key.
     * @param  ?int  $holderKey  Only holdings this person holds, by their row key.
     * @param  ?int  $holderOrPayerKey  Only holdings this person holds or is billed for, by their row key (SVC-8).
     * @param  ?RecurringItemState  $state  Only holdings that stand so today.
     * @param  ?string  $expiringBefore  Only holdings active or in grace today whose last paid day is before
     *                                   this day, `Y-m-d`.
     * @param  ?bool  $included  Only holdings that are included where true, only those that are not where
     *                           false; null for both.
     * @param  ?MembershipBiller  $billedBy  Only holdings this system bills, or only those the store bills; null for both.
     * @param  list<string>  $words  Words each found in the holder's display name, or in their legal name or email address where they may be searched.
     * @param  bool  $searchesProfile  Whether a word may be found in the holder's legal name and email address.
     */
    public function __construct(
        public ?int $itemKey = null,
        public ?int $holderKey = null,
        public ?RecurringItemState $state = null,
        public ?string $expiringBefore = null,
        public ?int $holderOrPayerKey = null,
        public ?bool $included = null,
        public ?MembershipBiller $billedBy = null,
        public array $words = [],
        public bool $searchesProfile = false,
    ) {}

    /**
     * Whether a holding read whole is kept, by what is derived of it.
     *
     * @param  RecurringItemView  $view  The holding.
     * @param  string  $today  Today, `Y-m-d`.
     */
    public function keeps(RecurringItemView $view, string $today): bool
    {
        $state = $view->stateOn($today);
        if ($this->included !== null && ($view->details->includedUnitKey !== null) !== $this->included) {
            return false;
        }
        if ($this->state !== null && $state !== $this->state) {
            return false;
        }
        if ($this->expiringBefore !== null) {
            $paidThrough = $view->details->paidThrough;

            return $paidThrough !== null && $paidThrough < $this->expiringBefore
                && in_array($state, [RecurringItemState::Active, RecurringItemState::Grace], true);
        }

        return true;
    }
}
