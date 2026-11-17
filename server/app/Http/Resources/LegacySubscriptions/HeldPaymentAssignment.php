<?php

declare(strict_types=1);

namespace App\Http\Resources\LegacySubscriptions;

use App\Support\PublicId;

/**
 * Where a held payment went once an admin assigned it (docs/design.md PAY-55): the membership it was given
 * to and the payment of the ledger it was recorded as.
 */
final readonly class HeldPaymentAssignment
{
    /**
     * @param  PublicId  $membershipId  The membership it was given to.
     * @param  PublicId  $paymentId  The ledger's payment it became.
     */
    public function __construct(
        public PublicId $membershipId,
        public PublicId $paymentId,
    ) {}
}
