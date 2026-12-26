<?php

declare(strict_types=1);

namespace App\Http\Resources\Registrations;

use App\Http\Resources\Memberships\Money;
use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * Another pricing level a registration may change to, with what the change costs or gives back now
 * (EVT-44): the new level priced for its person today, line by line against what the
 * registration's seat and materials fee stand at, tax included, so a client can say it before the change is
 * asked.
 */
#[Example(['pricingLevelId' => 'Qe6tH2vZ', 'soldOut' => false])]
final readonly class PricingLevelChangeOption
{
    /**
     * @param  PublicId  $pricingLevelId  The level, one of those its session offers.
     * @param  ?Money  $cost  What the change costs, paid before it takes effect; null for nothing.
     * @param  ?Money  $givenBack  What the change gives back; null for nothing.
     * @param  bool  $soldOut  Whether the level's number is reached, so it cannot be chosen now.
     * @param  ?Money  $amountDue  What the payer's saved method is charged for the change, the payer's credit taken off, which a change paid with it sends as `expectedTotal`; null where nothing costs more.
     */
    public function __construct(
        public PublicId $pricingLevelId,
        public ?Money $cost,
        public ?Money $givenBack,
        public bool $soldOut,
        public ?Money $amountDue = null,
    ) {}
}
