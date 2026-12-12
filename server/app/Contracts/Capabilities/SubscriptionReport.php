<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Integrations\SubscriptionReportType;
use App\Support\Integrations\PaymentFields;
use App\Support\Memberships\Money;

/**
 * What a payment plugin reports about a subscription its payment company runs itself, in the system's own terms and
 * never as the call's body (docs/design.md section 8.8, PAY-53 to PAY-56, INT-16). The subscription's id
 * at the payment company is the key. The payment company's own time orders one report against another, so an older one
 * never undoes a newer; a payment is named by its id together with its status, since the id alone may
 * come more than once, and a refund also by its own id, since two refunds of one payment carry the same
 * payment and status.
 */
final readonly class SubscriptionReport
{
    /**
     * @param  SubscriptionReportType  $type  What happened.
     * @param  string  $subscriptionKey  The payment company's own id for the subscription.
     * @param  \DateTimeImmutable  $at  When it happened, by the payment company's own time.
     * @param  ?string  $paymentReference  The payment company's own id for the payment it is about; given for a
     *                                     payment received, failed or refunded.
     * @param  ?string  $providerStatus  The payment company's own word for the payment's status, which with its
     *                                   id names one report of it.
     * @param  ?Money  $amount  The amount the report names, as it was taken: never today's price.
     * @param  ?int  $intervalMonths  How many months the subscription charges for, where the report says.
     * @param  ?string  $payerAddress  The payer's email address at the payment company, where the report carries it.
     * @param  ?string  $refundReference  The payment company's own id for the refund, for a report of one,
     *                                    beside the payment it gives back from, so two refunds of one
     *                                    payment are two reports; null where the company names none.
     *
     * @throws PluginNonsense When it does not hold what its type needs, or a value is not of its shape.
     */
    public function __construct(
        public SubscriptionReportType $type,
        public string $subscriptionKey,
        public \DateTimeImmutable $at,
        public ?string $paymentReference = null,
        public ?string $providerStatus = null,
        public ?Money $amount = null,
        public ?int $intervalMonths = null,
        public ?string $payerAddress = null,
        public ?string $refundReference = null,
    ) {
        if (! PaymentFields::isProviderReference($subscriptionKey) || ($paymentReference !== null && ! PaymentFields::isProviderRecordId($paymentReference))) {
            throw new PluginNonsense('A subscription\'s report names it, and its payment, by the payment company\'s own ids.');
        }
        if ($refundReference !== null && ($type !== SubscriptionReportType::Refunded || ! PaymentFields::isProviderRecordId($refundReference))) {
            throw new PluginNonsense('Only a report of a refund names the refund, by the payment company\'s own id.');
        }
        $aboutPayment = in_array($type, [SubscriptionReportType::PaymentReceived, SubscriptionReportType::PaymentFailed, SubscriptionReportType::Refunded], true);
        if ($aboutPayment && $paymentReference === null) {
            throw new PluginNonsense('A report of a subscription\'s payment names the payment.');
        }
        if (($amount !== null && ! PaymentFields::isAmount($amount)) || ($intervalMonths !== null && ($intervalMonths < 1 || $intervalMonths > 120))) {
            throw new PluginNonsense('A subscription\'s amount is not below nothing, and its interval is 1 to 120 months.');
        }
        if (! PaymentFields::isWords($providerStatus) || ! PaymentFields::isWords($payerAddress)) {
            throw new PluginNonsense('A subscription\'s report gives the status and the payer\'s address as short text.');
        }
    }
}
