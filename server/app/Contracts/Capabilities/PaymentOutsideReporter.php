<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Integrations\PaymentProviderAbility;
use App\Support\Refusal;

/**
 * The call of {@see PaymentProviderAbility::ReportsOutsidePayments} (docs/design.md section 8.9, PAY-61,
 * PAY-62): the payments taken at the provider outside this system, such as at its own register, over a
 * period. A payment this system started there carries the system's own reference, so it is never read in
 * twice. It only reads.
 */
interface PaymentOutsideReporter
{
    /**
     * Read one page of the payments taken over a period.
     *
     * @param  PaymentPeriodRequest  $request  The period and the page.
     * @return PaymentOutsidePage|Refusal A refusal with code `malformed` for a cursor it did not give;
     *                                    `unavailable` when it cannot be asked now.
     */
    public function readOutsidePayments(PaymentPeriodRequest $request): PaymentOutsidePage|Refusal;
}
