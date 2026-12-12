<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\ReadIn\ExternalSaleChannel;
use App\Support\Integrations\PaymentFields;
use App\Support\Memberships\Money;

/**
 * A payment taken at a payment company outside this system (docs/design.md PAY-61, PAY-62): the amount,
 * the tax the payment company collected where it reports it, when, where, and who, where the payment company knows the
 * customer; and what has been given back of it so far, with the tax given back, as the payment company
 * holds it when it is read. A payment given back after it was read is read again by the time it changed, so the
 * same payment may be read more than once, each time as it then stood, and it says when the payment company
 * last changed it.
 *
 * What of it was a donation is what the payment company's plugin reads as one from the payment company's own
 * records, as its settings tell it to (docs/design.md PAY-18), with what of that donation was given back. The
 * core decides nothing from a name the payment company gives a sale: it takes the donation as the plugin
 * reports it.
 *
 * Where it was taken, at the payment company's register or on one of its own invoices, is the channel the
 * plugin reads from the payment company's records (docs/design.md PAY-64): a plugin that does not tell
 * them apart reports none, and the payment is read as one taken at a register.
 */
final readonly class ExternalPayment
{
    /**
     * @param  string  $providerReference  The payment company's own id for the payment.
     * @param  ?string  $referenceId  The system's own id, for a payment this system started there; null otherwise.
     * @param  Money  $amount  What was taken.
     * @param  ?Money  $tax  The tax the payment company collected, of the same currency; null where it does not report it.
     * @param  \DateTimeImmutable  $at  When it was taken.
     * @param  ?string  $location  The payment company's name for where it was taken, such as a register's location.
     * @param  ?string  $payerAddress  The customer's email address, where the payment company knows the customer.
     * @param  ?string  $providerCustomerReference  The payment company's own id for the customer, where it knows one.
     * @param  ?Money  $givenBack  What has been given back of it, of the same currency and no more than was
     *                             taken; null where nothing has, or the payment company does not report it.
     * @param  ?Money  $givenBackTax  The tax given back with it, of the same currency and no more than the
     *                                tax; null where none was, or the payment company does not report it.
     * @param  ?Money  $donation  What of it was a donation, of the same currency, above nothing and no more
     *                            than was taken; null where none was, or the plugin does not read it.
     * @param  ?Money  $givenBackDonation  What of the donation was given back, of the same currency, no more
     *                                     than the donation and no more than was given back; null where none
     *                                     was, and always where there is no donation.
     * @param  ?\DateTimeImmutable  $changedAt  When the payment company last changed it, not before it was
     *                                          taken; null where the payment company does not say.
     * @param  ExternalSaleChannel  $channel  Where it was taken: at a register, unless the plugin reads it as
     *                                        paid on one of the payment company's own invoices.
     *
     * @throws PluginNonsense When a value is not of its shape.
     */
    public function __construct(
        public string $providerReference,
        public ?string $referenceId,
        public Money $amount,
        public ?Money $tax,
        public \DateTimeImmutable $at,
        public ?string $location = null,
        public ?string $payerAddress = null,
        public ?string $providerCustomerReference = null,
        public ?Money $givenBack = null,
        public ?Money $givenBackTax = null,
        public ?Money $donation = null,
        public ?Money $givenBackDonation = null,
        public ?\DateTimeImmutable $changedAt = null,
        public ExternalSaleChannel $channel = ExternalSaleChannel::Register,
    ) {
        if (! PaymentFields::isProviderRecordId($providerReference) || ($referenceId !== null && ! PaymentFields::isReference($referenceId))
            || ($providerCustomerReference !== null && ! PaymentFields::isProviderReference($providerCustomerReference))) {
            throw new PluginNonsense('An external payment names the payment company\'s own id for it, and the system\'s where it started it.');
        }
        if (! PaymentFields::isAmount($amount) || ($tax !== null && (! PaymentFields::isAmount($tax) || $tax->currency !== $amount->currency))) {
            throw new PluginNonsense('An external payment carries an amount, and any tax in the same currency.');
        }
        if (($givenBack !== null && (! PaymentFields::isAmount($givenBack) || $givenBack->currency !== $amount->currency || $givenBack->amount > $amount->amount))
            || ($givenBackTax !== null && ($tax === null || ! PaymentFields::isAmount($givenBackTax) || $givenBackTax->currency !== $amount->currency || $givenBackTax->amount > $tax->amount))) {
            throw new PluginNonsense('An external payment gives back no more than it took, and no more tax than it collected, in its currency.');
        }
        if (($donation !== null && (! PaymentFields::isAmount($donation) || $donation->amount === 0 || $donation->currency !== $amount->currency || $donation->amount > $amount->amount))
            || ($givenBackDonation !== null && ($donation === null || $givenBack === null || ! PaymentFields::isAmount($givenBackDonation)
                || $givenBackDonation->currency !== $amount->currency || $givenBackDonation->amount > $donation->amount || $givenBackDonation->amount > $givenBack->amount))) {
            throw new PluginNonsense('An external payment\'s donation is above nothing and no more than it took, and gives back no more of it than it gave back, in its currency.');
        }
        if ($changedAt !== null && $changedAt < $at) {
            throw new PluginNonsense('An external payment was not changed before it was taken.');
        }
        if (! PaymentFields::isWords($location) || ! PaymentFields::isWords($payerAddress)) {
            throw new PluginNonsense('An external payment gives its place and its payer\'s address as short text.');
        }
    }
}
