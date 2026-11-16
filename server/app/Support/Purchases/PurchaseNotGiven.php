<?php

declare(strict_types=1);

namespace App\Support\Purchases;

use App\Contracts\Purchases\PurchaseType;
use App\Models\People\Person;

/**
 * A type's answer that what a purchase bought cannot be given at all ({@see PurchaseType::place()}): the
 * buyer, where the part made or found one, and why, in plain words for an admin and the buyer.
 */
final readonly class PurchaseNotGiven
{
    /**
     * @param  ?Person  $buyer  The buyer on record; null for the ground to put on record from what was typed.
     * @param  string  $reason  Why, in plain words, naming no person.
     *
     * @throws \InvalidArgumentException When the reason is blank.
     */
    public function __construct(
        public ?Person $buyer,
        public string $reason,
    ) {
        if (trim($reason) === '') {
            throw new \InvalidArgumentException('What cannot be given says why.');
        }
    }
}
