<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Integrations\PaymentAbility;
use App\Support\Refusal;

/**
 * The call of {@see PaymentAbility::ReportsExternalPayments} (docs/design.md section 8.9, PAY-61,
 * PAY-62): the payments taken at the payment company outside this system, such as at its own register, over a
 * period. A payment this system started there carries the system's own reference, so it is never read in
 * twice. It only reads.
 */
interface ExternalPaymentReports
{
    /**
     * Read one page of the payments taken over a period.
     *
     * @param  PaymentPeriodRequest  $request  The period and the page.
     * @return ExternalPaymentPage|Refusal A refusal with code `invalidArgument` for a cursor it did not give;
     *                                     `unavailable` when it cannot be asked now.
     */
    public function listExternalPayments(PaymentPeriodRequest $request): ExternalPaymentPage|Refusal;
}
