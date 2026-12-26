<?php

declare(strict_types=1);

namespace App\Http\Resources\BillingSwitch;

use App\Http\Resources\Memberships\Money;
use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * A payment the import source took from a payer and an import brought, received on or after the day the
 * payer's membership was switched to this system (MIG-17): one the source should not
 * have taken, listed so it is given back.
 */
#[Example(['paymentId' => 'Kq7m8sHd', 'receivedOn' => '2030-06-16'])]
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
