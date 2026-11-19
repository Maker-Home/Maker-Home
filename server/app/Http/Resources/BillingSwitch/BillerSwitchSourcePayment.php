<?php

declare(strict_types=1);

namespace App\Http\Resources\BillingSwitch;

use App\Http\Resources\Memberships\Money;
use App\Support\PublicId;

/**
 * A payment the import source took from a payer and an import brought, received on or after the day the
 * payer's membership was switched to this system (docs/design.md MIG-17): one the source should no longer
 * have taken, listed so it is given back.
 */
final readonly class BillerSwitchSourcePayment
{
    /**
     * @param  PublicId  $paymentId  The payment, as it is kept here.
     * @param  string  $receivedOn  The day it was received, `Y-m-d` in the organization's time zone.
     * @param  Money  $amount  What was paid.
     */
    public function __construct(
        public PublicId $paymentId,
        public string $receivedOn,
        public Money $amount,
    ) {}
}
