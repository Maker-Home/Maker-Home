<?php

declare(strict_types=1);

namespace App\Support\Pricing;

use App\Enums\Pricing\ClaimingOrderType;

/**
 * The order that claims a use of a discount code, or that asks a price it may claim one for
 * (docs/design.md PAY-17): its type and its own reference, such as its charge's public id. One type and
 * one reference name one order.
 */
final readonly class ClaimingOrder
{
    /**
     * @param  ClaimingOrderType  $type  The type of order.
     * @param  string  $reference  The order's own reference within its type.
     *
     * @throws \InvalidArgumentException When the reference is empty.
     */
    public function __construct(
        public ClaimingOrderType $type,
        public string $reference,
    ) {
        if (trim($reference) === '') {
            throw new \InvalidArgumentException('An order that claims a code has a reference.');
        }
    }

    /**
     * Whether another names the same order.
     *
     * @param  ?self  $other  The other; null for none.
     */
    public function is(?self $other): bool
    {
        return $other !== null && [$other->type, $other->reference] === [$this->type, $this->reference];
    }
}
