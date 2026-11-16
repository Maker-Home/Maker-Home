<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Integrations\PaymentAbility;
use App\Support\Refusal;

/**
 * The read of {@see PaymentAbility::RefundsChargesMadeElsewhere} (docs/design.md PAY-10, D217): a charge
 * the payment company made before this system, read by the company's own id, so an admin's id for it is
 * held to the payment an import brought before any money goes back. It reads and changes nothing.
 */
interface PaymentChargeMadeElsewhereReader
{
    /**
     * Read a charge by the payment company's own id.
     *
     * @param  string  $companyReference  The payment company's own id for the charge.
     * @return PaymentChargeMadeElsewhere|Refusal|null Null where the company has no such charge; a refusal
     *                                                 with code `unavailable` where it cannot be asked now.
     */
    public function readChargeMadeElsewhere(string $companyReference): PaymentChargeMadeElsewhere|Refusal|null;
}
