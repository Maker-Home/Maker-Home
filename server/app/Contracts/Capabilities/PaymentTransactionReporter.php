<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Integrations\PaymentAbility;
use App\Support\Refusal;

/**
 * The call of {@see PaymentAbility::ReportsTransactions} (docs/design.md PAY-14, SEC-45): the charges and
 * refunds the payment company made over a period, one by one, so the ledger can be set beside them payment
 * by payment where the company reports no payout. It only reads.
 */
interface PaymentTransactionReporter
{
    /**
     * Read one page of the charges and refunds made over a period.
     *
     * @param  PaymentPeriodRequest  $request  The period and the page.
     * @return PaymentTransactionPage|Refusal A refusal with code `malformed` for a cursor it did not give;
     *                                        `unavailable` when it cannot be asked now; `settingsNeeded`
     *                                        where an admin must act first.
     */
    public function readTransactions(PaymentPeriodRequest $request): PaymentTransactionPage|Refusal;
}
