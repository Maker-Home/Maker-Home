<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Payments;

use App\ApiClient\LedgerInvoiceState;
use App\ApiClient\LedgerPaymentMethod;
use App\ApiClient\PaymentMethodType;

/**
 * The words the Payments page shows for the API's values (docs/design.md POR-6): a saved method by
 * what the payment company said of it, an invoice's status and how a payment was made. A value this
 * frontend does not know yet is shown by a plain word that fits any.
 */
final class PaymentWords
{
    /**
     * A saved method as the member knows it, such as "Visa ending in 4242".
     *
     * @param  PaymentMethodType|string  $type  What it draws on.
     * @param  ?string  $brand  Its brand, as the payment company names it.
     * @param  ?string  $lastFour  The last four digits of its number.
     */
    public static function method(PaymentMethodType|string $type, ?string $brand, ?string $lastFour): string
    {
        $name = $brand ?? match ($type) {
            PaymentMethodType::BankAccount => 'Bank account',
            PaymentMethodType::PaymentAccount => 'Payment account',
            default => 'Card',
        };

        return $lastFour === null ? $name : $name.' ending in '.$lastFour;
    }

    /**
     * An invoice's status.
     *
     * @param  LedgerInvoiceState|string  $state  Where it stands.
     */
    public static function invoiceState(LedgerInvoiceState|string $state): string
    {
        return match ($state) {
            LedgerInvoiceState::Open => 'Not paid',
            LedgerInvoiceState::PartPaid => 'Partially paid',
            LedgerInvoiceState::Paid => 'Paid',
            LedgerInvoiceState::Void => 'Canceled',
            default => 'See the admins',
        };
    }

    /**
     * How a payment was made.
     *
     * @param  LedgerPaymentMethod|string  $method  How.
     */
    public static function paidBy(LedgerPaymentMethod|string $method): string
    {
        return match ($method) {
            LedgerPaymentMethod::Plugin => 'Online',
            LedgerPaymentMethod::Cash => 'Cash',
            LedgerPaymentMethod::Check => 'Check',
            LedgerPaymentMethod::Transfer => 'Bank transfer',
            default => 'Other',
        };
    }
}
