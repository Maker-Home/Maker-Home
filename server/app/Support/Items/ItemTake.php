<?php

declare(strict_types=1);

namespace App\Support\Items;

use App\Models\Items\ItemPrice;
use App\Models\People\Person;

/**
 * A take of an item to make (docs/design.md SVC-2, SVC-3, PAY-18): who will hold it or give it, at which
 * price, the amount the giver chose where the price has none, who acts, and for an admin's assignment
 * whether its first term is given without charge, and why, and whether who acts may see who pays.
 */
final readonly class ItemTake
{
    /**
     * @param  Person  $holder  Who will hold it.
     * @param  ItemPrice  $term  The price of the item it is taken at.
     * @param  ?Person  $by  Who acts: the holder, the person who pays for them, or an admin; null for an
     *                       integration key that assigns it, which never orders a charge (PRM-14).
     * @param  bool  $assigned  Whether an admin assigns it, so an item only admins give may be given and
     *                          the holder's standing is not asked; false for a member's own take.
     * @param  bool  $withoutCharge  Whether its first term is given without charge, which only an assignment may be.
     * @param  ?string  $reason  Why it is given without charge; required then, and null otherwise.
     * @param  ?int  $amount  The amount the giver chose for each term, in minor units, where the price has
     *                        none; null otherwise.
     * @param  ?int  $shownPayerKey  The row key of the person who pays for the holder, as read when who acts
     *                               was found to see their name, so that a refusal may name them while they
     *                               still pay; null where who acts may not see the payer's name.
     *
     * @throws \InvalidArgumentException When a take that is not assigned is given without charge, or a reason
     *                                   is given or missing against whether it is without charge.
     */
    public function __construct(
        public Person $holder,
        public ItemPrice $term,
        public ?Person $by,
        public bool $assigned = false,
        public bool $withoutCharge = false,
        public ?string $reason = null,
        public ?int $amount = null,
        public ?int $shownPayerKey = null,
    ) {
        if ($withoutCharge && ! $assigned) {
            throw new \InvalidArgumentException('Only an admin\'s assignment gives a service without charge.');
        }
        if ($withoutCharge !== ($reason !== null)) {
            throw new \InvalidArgumentException('A service given without charge says why, and one charged gives no reason.');
        }
    }
}
