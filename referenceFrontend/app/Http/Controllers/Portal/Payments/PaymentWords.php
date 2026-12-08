<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Payments;

use App\ApiClient\LedgerInvoiceState;
use App\ApiClient\LedgerPaymentMethod;
use App\ApiClient\PaymentMethodType;
use App\Support\Admin\MoneyWords;

/**
 * The words the Billing page shows for the API's values (docs/design.md POR-6): a saved method by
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
     * An invoice's status, in the words the invoice document and the admin's screens use (docs/design.md
     * PAY-13), so an invoice reads the same wherever it is seen.
     *
     * @param  LedgerInvoiceState|string  $state  Where it stands.
     */
    public static function invoiceState(LedgerInvoiceState|string $state): string
    {
        return $state instanceof LedgerInvoiceState ? MoneyWords::invoiceState($state) : 'See the admins';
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
