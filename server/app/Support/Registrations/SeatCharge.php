<?php

declare(strict_types=1);

namespace App\Support\Registrations;

use App\Enums\Ledger\InvoiceLineType;
use App\Support\Ledger\DueItem;
use App\Support\Memberships\Money;

/**
 * What one seat at an event is billed, before tax and any discount (docs/design.md EVT-3, EVT-5, EVT-40):
 * the seat at the price the person pays, and the event's materials fee beside it where it has one. Both
 * ways of registering bill a seat's lines from it, and the read of an event walk-in code asks the price
 * quote of the same lines ({@see items()}), so what it answers is what is charged.
 */
final readonly class SeatCharge
{
    /**
     * @param  ?Money  $seat  The seat's price; null where the event states none.
     * @param  ?Money  $materialsFee  The materials fee billed with the seat; null where there is none or it is nothing.
     */
    public function __construct(
        public ?Money $seat,
        public ?Money $materialsFee,
    ) {}

    /**
     * The seat and the materials fee together, before tax; null where the two cost nothing.
     *
     * @throws \LogicException When the two are in different currencies.
     */
    public function total(): ?Money
    {
        $parts = array_values(array_filter([$this->seat, $this->materialsFee], static fn (?Money $part): bool => $part !== null && $part->amount > 0));
        if ($parts === []) {
            return null;
        }
        if (count($parts) === 2 && $parts[0]->currency !== $parts[1]->currency) {
            throw new \LogicException('A seat and its materials fee are priced in one currency.');
        }

        return new Money(array_sum(array_map(static fn (Money $part): int => $part->amount, $parts)), $parts[0]->currency);
    }

    /**
     * The things to bill for the seat: the seat, at nothing where the event states no price, and the
     * materials fee beside it where there is one.
     *
     * @param  string  $forId  The public id the lines are for.
     * @param  string  $title  The event's title, as a line's words give it.
     * @param  Money  $nothing  Nothing, in the currency the seat is billed in, for a seat with no price.
     * @return list<DueItem>
     */
    public function items(string $forId, string $title, Money $nothing): array
    {
        $items = [new DueItem(InvoiceLineType::ClassSeat, $forId, "Seat at {$title}", $this->seat ?? $nothing)];
        if ($this->materialsFee !== null) {
            $items[] = new DueItem(InvoiceLineType::MaterialsFee, $forId, "Materials for {$title}", $this->materialsFee);
        }

        return $items;
    }
}
