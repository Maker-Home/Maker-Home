<?php

declare(strict_types=1);

namespace App\Support\Purchases;

/**
 * Less of a buyer's credit could be spent on a purchase as it was placed than the purchase held (docs/design.md
 * PAY-32): a refund took back credit it held while it was open. Thrown inside the savepoint that places it, so
 * nothing of it is given, and the purchase ends unfulfilled with its payment refunded.
 */
final class CreditChanged extends \RuntimeException
{
    /**
     * @param  int  $held  What the purchase held, in minor units.
     * @param  int  $spent  What could be spent of it, in minor units.
     */
    public function __construct(public readonly int $held, public readonly int $spent)
    {
        parent::__construct("A purchase held {$held} of its buyer's credit, and only {$spent} could be spent as it was placed.");
    }
}
