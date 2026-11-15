<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Support\Integrations\PaymentFields;
use App\Support\Memberships\Money;

/**
 * A payment taken at a payment company outside this system (docs/design.md PAY-61, PAY-62): the amount,
 * the tax the payment company collected where it reports it, when, where, and who, where the payment company knows the
 * customer; and what has been given back of it so far, with the tax given back, as the payment company
 * holds it when it is read. A payment given back after it was read is read again by the time it changed, so the
 * same payment may be read more than once, each time as it then stood.
 */
final readonly class PaymentOutsidePayment
{
    /**
     * @param  string  $companyReference  The payment company's own id for the payment.
     * @param  ?string  $reference  The system's own id, for a payment this system started there; null otherwise.
     * @param  Money  $amount  What was taken.
     * @param  ?Money  $tax  The tax the payment company collected, of the same currency; null where it does not report it.
     * @param  \DateTimeImmutable  $at  When it was taken.
     * @param  ?string  $place  The payment company's name for where it was taken, such as a register's location.
     * @param  ?string  $payerAddress  The customer's email address, where the payment company knows the customer.
     * @param  ?string  $companyCustomerReference  The payment company's own id for the customer, where it knows one.
     * @param  ?Money  $givenBack  What has been given back of it, of the same currency and no more than was
     *                             taken; null where nothing has, or the payment company does not report it.
     * @param  ?Money  $givenBackTax  The tax given back with it, of the same currency and no more than the
     *                                tax; null where none was, or the payment company does not report it.
     *
     * @throws PluginNonsense When a value is not of its shape.
     */
    public function __construct(
        public string $companyReference,
        public ?string $reference,
        public Money $amount,
        public ?Money $tax,
        public \DateTimeImmutable $at,
        public ?string $place = null,
        public ?string $payerAddress = null,
        public ?string $companyCustomerReference = null,
        public ?Money $givenBack = null,
        public ?Money $givenBackTax = null,
    ) {
        if (! PaymentFields::isCompanyRecordId($companyReference) || ($reference !== null && ! PaymentFields::isReference($reference))
            || ($companyCustomerReference !== null && ! PaymentFields::isCompanyReference($companyCustomerReference))) {
            throw new PluginNonsense('An outside payment names the payment company\'s own id for it, and the system\'s where it started it.');
        }
        if (! PaymentFields::isAmount($amount) || ($tax !== null && (! PaymentFields::isAmount($tax) || $tax->currency !== $amount->currency))) {
            throw new PluginNonsense('An outside payment carries an amount, and any tax in the same currency.');
        }
        if (($givenBack !== null && (! PaymentFields::isAmount($givenBack) || $givenBack->currency !== $amount->currency || $givenBack->amount > $amount->amount))
            || ($givenBackTax !== null && ($tax === null || ! PaymentFields::isAmount($givenBackTax) || $givenBackTax->currency !== $amount->currency || $givenBackTax->amount > $tax->amount))) {
            throw new PluginNonsense('An outside payment gives back no more than it took, and no more tax than it collected, in its currency.');
        }
        if (! PaymentFields::isWords($place) || ! PaymentFields::isWords($payerAddress)) {
            throw new PluginNonsense('An outside payment gives its place and its payer\'s address as short text.');
        }
    }
}
