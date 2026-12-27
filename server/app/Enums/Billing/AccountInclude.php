<?php

declare(strict_types=1);

namespace App\Enums\Billing;

use App\Contracts\Includes\RecordIncludeName;

/**
 * The includes of the read of a payer's account (API-25, PAY-32): what a caller may ask for by name in
 * `include`, answered beside the account under `included`.
 *
 * Each is the first page of a list of the payer's that has an operation of its own, which goes on from
 * the page's `nextCursor`.
 */
enum AccountInclude: string implements RecordIncludeName
{
    /** The payer's saved payment methods, ten to a page, as listPersonPaymentMethods lists them. */
    case PaymentMethods = 'paymentMethods';

    /** The invoices the payer pays, newest first, fifty to a page, as listPersonInvoices lists them. */
    case Invoices = 'invoices';

    /** The payments the payer made, newest first, fifty to a page, as listPersonPayments lists them. */
    case Payments = 'payments';

    /** Each thing billed to the payer, with its term and its last day paid for, by what it is, fifty to a page, as listPersonBilledThings lists them. */
    case Things = 'things';

    /** Each subscription a payment company runs itself that pays for the payer, by the name of the person it pays for, ten to a page: the first page of listLegacySubscriptions kept to the payer. */
    case LegacySubscriptions = 'legacySubscriptions';

    /**
     * The read of a payer's account.
     */
    #[\Override]
    public static function read(): string
    {
        return 'readAccount';
    }
}
