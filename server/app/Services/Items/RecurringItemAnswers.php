<?php

declare(strict_types=1);

namespace App\Services\Items;

use App\Enums\Items\RecurringItemState;
use App\Http\Resources\Payments\PaymentsCharge;
use App\Http\Resources\RecurringItems\ItemTaken as ItemTakenAnswer;
use App\Http\Resources\RecurringItems\ItemUnitHolding;
use App\Http\Resources\RecurringItems\RecurringItem as RecurringItemAnswer;
use App\Models\Items\ItemUnit;
use App\Models\Items\RecurringItem;
use App\Services\Memberships\MembershipDays;
use App\Services\Payments\PaymentsReader;
use App\Support\Items\ItemTaken;
use App\Support\Items\RecurringItemView;

/**
 * The answers of the holdings operations, each read with what it carries: a holding read whole as it
 * stands today, a page read together, a take with its charge, and a unit with the holding that holds it.
 * Which of it a caller is given is the answer writer's, by the visibility classes of the people it names.
 */
final readonly class RecurringItemAnswers
{
    /**
     * @param  RecurringItemReader  $reader  The holdings read whole.
     * @param  ItemAnswers  $items  The answer for a unit.
     * @param  PaymentsReader  $payments  A take's charge.
     * @param  MembershipDays  $days  Today.
     */
    public function __construct(
        private RecurringItemReader $reader,
        private ItemAnswers $items,
        private PaymentsReader $payments,
        private MembershipDays $days,
    ) {}

    /**
     * The answers for holdings, in the order given.
     *
     * @param  list<RecurringItem>  $holdings  The holdings.
     * @return list<RecurringItemAnswer>
     */
    public function holdings(array $holdings): array
    {
        $today = $this->days->today();

        return array_map(static fn (RecurringItemView $view): RecurringItemAnswer => RecurringItemAnswer::of($view, $today), $this->reader->views($holdings));
    }

    /**
     * The answer for one holding.
     *
     * @param  RecurringItem  $holding  The holding.
     */
    public function holding(RecurringItem $holding): RecurringItemAnswer
    {
        return $this->holdings([$holding])[0];
    }

    /**
     * The answer for a take: the recurring item, or none for a price paid once, and its charge.
     *
     * @param  ItemTaken  $taken  The take.
     */
    public function taken(ItemTaken $taken): ItemTakenAnswer
    {
        return new ItemTakenAnswer(
            $taken->holding === null ? null : $this->holding($taken->holding),
            $taken->charge === null ? null : PaymentsCharge::of($this->payments->chargeView($taken->charge)),
        );
    }

    /**
     * The answer for a unit, with the holding that holds it.
     *
     * @param  ItemUnit  $unit  The unit.
     */
    public function unit(ItemUnit $unit): ItemUnitHolding
    {
        $holding = $this->reader->holdingOfUnit($unit);
        $answer = $holding === null ? null : $this->holding($holding);

        return new ItemUnitHolding($this->items->unit($unit), $answer, $answer !== null && $answer->state === RecurringItemState::Active && $answer->paidThrough !== null);
    }
}
