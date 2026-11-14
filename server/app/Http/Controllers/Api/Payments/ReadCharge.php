<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Payments;

use App\Http\Resources\Payments\PaymentsCharge;
use App\Models\Payments\Charge;
use App\Services\Payments\PaymentsReader;

/**
 * Read a charge (docs/design.md PAY-16): where it stands, what it pays and, once it is settled, the
 * payment it made or why it failed. A client that ordered one reads it until it is settled. A payer reads
 * their own; who else may is the permission function's (PRM-15).
 */
final readonly class ReadCharge
{
    /**
     * @param  PaymentsReader  $reader  The charge with what it pays.
     */
    public function __construct(private PaymentsReader $reader) {}

    /**
     * Read it.
     *
     * @param  Charge  $chargeId  The charge the path named.
     */
    public function __invoke(Charge $chargeId): PaymentsCharge
    {
        return PaymentsCharge::of($this->reader->chargeView($chargeId));
    }
}
