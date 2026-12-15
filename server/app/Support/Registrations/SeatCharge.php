<?php

declare(strict_types=1);

namespace App\Support\Registrations;

use App\Enums\Ledger\InvoiceLineType;
use App\Support\Ledger\DueItem;
use App\Support\Memberships\Money;

/**
 * What one seat at a session is billed, before tax and any discount (docs/design.md EVT-3, EVT-5, EVT-40,
 * PAY-67, EVT-43): the seat of a pricing level at the price the person pays, and the level's materials fee
 * beside it where it has one, each with the tax class the level sets it apart in, and each line's words
 * naming the level where the session offers several. Every line of a seat or a
 * materials fee billed for an event is built here, so each names its class: both ways of registering bill
 * a seat's lines from it, the price quote's entries for a session's seat and materials ask it for theirs,
 * and the read of a walk-in code asks the price quote of the same lines ({@see items()}), so what it
 * answers is what is charged. It works out no tax: the price quote's tax rule taxes each line by its class.
 */
final readonly class SeatCharge
{
    /**
     * @param  ?Money  $seat  The seat's price; null where the session states none.
     * @param  ?Money  $materialsFee  The materials fee billed with the seat; null where there is none or it is nothing.
     * @param  ?string  $seatTaxClassKey  The tax class the seat's line is set apart in; null for the class of
     *                                    the type `classSeat`.
     * @param  ?string  $materialsFeeTaxClassKey  The tax class the materials fee's line is set apart in; null
     *                                            for the class of the type `materialsFee`.
     * @param  ?string  $levelName  The name of the pricing level the seat is of, which each line's words carry
     *                              where the session offers several (EVT-43); null where it offers one.
     */
    public function __construct(
        public ?Money $seat,
        public ?Money $materialsFee,
        public ?string $seatTaxClassKey,
        public ?string $materialsFeeTaxClassKey,
        public ?string $levelName = null,
    ) {}

    /**
     * The same charge with the seat at another price, such as the one a registration was given; the
     * materials fee and both classes kept.
     *
     * @param  ?Money  $seat  The seat's price; null for none.
     */
    public function withSeat(?Money $seat): self
    {
        return new self($seat, $this->materialsFee, $this->seatTaxClassKey, $this->materialsFeeTaxClassKey, $this->levelName);
    }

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
     * The things to bill for the seat: the seat, at nothing where the session states no price, and the
     * materials fee beside it where there is one.
     *
     * @param  string  $forId  The public id the lines are for.
     * @param  string  $title  The session's title, as a line's words give it.
     * @param  Money  $nothing  Nothing, in the currency the seat is billed in, for a seat with no price.
     * @param  ?string  $personId  The public id of the person the seat is for, whoever pays, by whom a
     *                             discount for an affiliation is judged; null for the payer.
     * @return list<DueItem>
     */
    public function items(string $forId, string $title, Money $nothing, ?string $personId): array
    {
        $items = [$this->seatItem($forId, $title, $this->seat ?? $nothing, $personId)];
        $fee = $this->materialsItem($forId, $title, $personId);
        if ($fee !== null) {
            $items[] = $fee;
        }

        return $items;
    }

    /**
     * The seat's line, in the seat's class.
     *
     * @param  string  $forId  The public id the line is for.
     * @param  string  $title  The session's title, as the line's words give it.
     * @param  Money  $price  What the seat is billed at.
     * @param  ?string  $personId  The public id of the person the seat is for; null for the payer.
     */
    public function seatItem(string $forId, string $title, Money $price, ?string $personId): DueItem
    {
        return new DueItem(InvoiceLineType::ClassSeat, $forId, "Seat at {$title}".$this->ofLevel(), $price, taxClassKey: $this->seatTaxClassKey, personId: $personId);
    }

    /**
     * The materials fee's line, in the fee's class; null where the seat is billed no fee.
     *
     * @param  string  $forId  The public id the line is for.
     * @param  string  $title  The session's title, as the line's words give it.
     * @param  ?string  $personId  The public id of the person the seat is for; null for the payer.
     */
    public function materialsItem(string $forId, string $title, ?string $personId): ?DueItem
    {
        return $this->materialsFee === null ? null : new DueItem(InvoiceLineType::MaterialsFee, $forId, "Materials for {$title}".$this->ofLevel(), $this->materialsFee, taxClassKey: $this->materialsFeeTaxClassKey, personId: $personId);
    }

    /**
     * What a line's words add for the level: its name, where the session offers several.
     */
    private function ofLevel(): string
    {
        return $this->levelName === null ? '' : " ({$this->levelName})";
    }
}
