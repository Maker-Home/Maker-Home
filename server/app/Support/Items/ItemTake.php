<?php

declare(strict_types=1);

namespace App\Support\Items;

use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\Items\ItemPrice;
use App\Models\People\Person;
use App\Support\ActedBy;
use App\Support\Memberships\Money;
use App\Support\Refusal;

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
     *                       integration key that assigns it.
     * @param  bool  $assigned  Whether an admin assigns it, so an item only admins give may be given and
     *                          the holder's standing is not asked; false for a member's own take.
     * @param  bool  $withoutCharge  Whether its first term is given without charge, which only an assignment may be.
     * @param  ?string  $reason  Why it is given without charge; required then, and null otherwise.
     * @param  ?int  $amount  The amount the giver chose for each term, in minor units, where the price has
     *                        none; null otherwise.
     * @param  ?int  $shownPayerKey  The row key of the person who pays for the holder, as read when who acts
     *                               was found to see their name, so that a refusal may name them while they
     *                               still pay; null where who acts may not see the payer's name.
     * @param  ?IntegrationKey  $byKey  The integration key that assigns it, calling alone, which the holding
     *                                  and its charge record as who did it (API-22); null for a person's take.
     * @param  ?Money  $expectedTotal  The amount its caller was shown, `total` of the preview of the same
     *                                 take, 0 where nothing would be charged, which it charges or is refused
     *                                 (`takeItem`); null for an assignment, which no read prices for its
     *                                 caller first, and is not held.
     * @param  ?\Closure(Person): ?Refusal  $notToCharge  Why who acts may not order a charge on the saved
     *                                                    method of a payer, or null where they may: asked again of
     *                                                    the payer read under the item's lock where the take would
     *                                                    charge, so a payer changed since the caller's check is the
     *                                                    one checked; null where who may charge names no payer.
     *
     * @throws \InvalidArgumentException When a take that is not assigned is given without charge, or a reason
     *                                   is given or missing against whether it is without charge, or a key
     *                                   acts beside a person or takes it for itself.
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
        public ?IntegrationKey $byKey = null,
        public ?Money $expectedTotal = null,
        public ?\Closure $notToCharge = null,
    ) {
        if ($withoutCharge && ! $assigned) {
            throw new \InvalidArgumentException('Only an admin\'s assignment gives a service without charge.');
        }
        if ($withoutCharge !== ($reason !== null)) {
            throw new \InvalidArgumentException('A service given without charge says why, and one charged gives no reason.');
        }
        if ($byKey !== null && ($by !== null || ! $assigned)) {
            throw new \InvalidArgumentException('A key alone assigns an item, and takes none.');
        }
    }

    /**
     * Who acts: the person, the key, or nobody.
     */
    public function actor(): ActedBy
    {
        return $this->byKey !== null ? ActedBy::key($this->byKey) : ActedBy::personOrSystem($this->by);
    }
}
