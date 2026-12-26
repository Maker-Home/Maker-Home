<?php

declare(strict_types=1);

namespace App\Http\Resources\LegacySubscriptions;

use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * Where a held payment went once an admin assigned it (PAY-55): the membership it was given
 * to and the payment of the ledger it was recorded as.
 */
#[Example(['membershipId' => 'Jx4pS9mC', 'paymentId' => 'Kq7m8sHd'])]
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
