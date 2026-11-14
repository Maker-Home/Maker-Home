<?php

declare(strict_types=1);

namespace App\Support\Pricing;

use App\Enums\Pricing\ClaimingOrderKind;

/**
 * The order that claims a use of a discount code, or that asks a price it may claim one for
 * (docs/design.md PAY-17): its kind and its own reference, such as its charge's public id. One kind and
 * one reference name one order.
 */
final readonly class ClaimingOrder
{
    /**
     * @param  ClaimingOrderKind  $kind  The kind of order.
     * @param  string  $reference  The order's own reference within its kind.
     *
     * @throws \InvalidArgumentException When the reference is empty.
     */
    public function __construct(
        public ClaimingOrderKind $kind,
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
        return $other !== null && [$other->kind, $other->reference] === [$this->kind, $this->reference];
    }
}
