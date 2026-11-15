<?php

declare(strict_types=1);

namespace App\Support\Payments;

/**
 * What recording methods handed over between companies did (docs/design.md PAY-48): how many pairs name
 * a saved method and wait for the receiving payment company to confirm it, and the places of the pairs that name
 * none.
 */
final readonly class HandOverOrdered
{
    /**
     * @param  int  $ordered  The pairs recorded, or waiting already.
     * @param  list<int>  $unmatched  The places, from 0, of the pairs whose old token names no saved method at another payment company, or whose new token cannot be one.
     */
    public function __construct(
        public int $ordered,
        public array $unmatched,
    ) {}
}
