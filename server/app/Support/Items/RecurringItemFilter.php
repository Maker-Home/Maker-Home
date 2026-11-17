<?php

declare(strict_types=1);

namespace App\Support\Items;

use App\Enums\Items\RecurringItemState;

/**
 * What a list of holdings of extra items keeps to (docs/design.md SVC-7, API-5): one item, one
 * holder, one person who holds or pays, a state today, and a last paid day before a day, each optional.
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
     */
    public function __construct(
        public ?int $itemKey = null,
        public ?int $holderKey = null,
        public ?RecurringItemState $state = null,
        public ?string $expiringBefore = null,
        public ?int $holderOrPayerKey = null,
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
        if ($this->state !== null && $state !== $this->state) {
            return false;
        }
        if ($this->expiringBefore !== null) {
            $paidThrough = $view->facts->paidThrough;

            return $paidThrough !== null && $paidThrough < $this->expiringBefore
                && in_array($state, [RecurringItemState::Active, RecurringItemState::Grace], true);
        }

        return true;
    }
}
