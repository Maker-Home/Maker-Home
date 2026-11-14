<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Integrations\PaymentProviderAbility;
use App\Support\Refusal;

/**
 * The call of {@see PaymentProviderAbility::ReportsSettlements} (docs/design.md PAY-51, SEC-45): what the
 * payment company paid out over a period, the fees it kept, and the charges each payout carried. It only
 * reads.
 */
interface PaymentSettlementReporter
{
    /**
     * Read one page of the payouts made over a period.
     *
     * @param  PaymentPeriodRequest  $request  The period and the page.
     * @return PaymentSettlementPage|Refusal A refusal with code `malformed` for a cursor it did not give;
     *                                       `unavailable` when it cannot be asked now.
     */
    public function readSettlements(PaymentPeriodRequest $request): PaymentSettlementPage|Refusal;
}
