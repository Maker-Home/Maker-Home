<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Integrations\PaymentAbility;
use App\Support\Refusal;

/**
 * The call of {@see PaymentAbility::ReadsSubscriptionPayments} (docs/design.md MIG-35, section 8.8): the
 * payments the payment company took over a period for the subscriptions it runs itself, each named by the
 * subscription's own id at the company, so the subscriptions on record here can be set beside the ones
 * the company runs. It only reads.
 */
interface PaymentSubscriptionPaymentReader
{
    /**
     * Read one page of the subscription payments taken over a period.
     *
     * @param  PaymentPeriodRequest  $request  The period and the page.
     * @return PaymentSubscriptionPaymentPage|Refusal A refusal with code `malformed` for a cursor it did not
     *                                                give; `settingsNeeded` for a read the payment company
     *                                                does not allow; `unavailable` when it cannot be asked now.
     */
    public function readSubscriptionPayments(PaymentPeriodRequest $request): PaymentSubscriptionPaymentPage|Refusal;
}
