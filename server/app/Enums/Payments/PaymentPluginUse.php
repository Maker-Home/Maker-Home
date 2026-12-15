<?php

declare(strict_types=1);

namespace App\Enums\Payments;

use App\Models\Ledger\InvoiceLine;

/**
 * What a payment plugin is used for, the three columns of the payment settings (docs/design.md PAY-4,
 * ADM-18): offered to customers at checkout for recurring charges, offered to customers at checkout for
 * single payments, and charged to by an admin for someone else. A plugin has a yes or a no in each.
 *
 * Which column a checkout asks is decided here and nowhere else ({@see forCheckout()}).
 */
enum PaymentPluginUse: string
{
    /** Offered to customers at checkout for membership dues and other recurring charges, the saving of the method renewals are charged to among them. */
    case RecurringCharges = 'recurringCharges';

    /** Offered to customers at checkout for single payments: sessions, the store and donations. */
    case SinglePayments = 'singlePayments';

    /** An admin, or an integration key, may charge a person's saved method there, and start a checkout or the saving of a method for a person there. */
    case AdminCharges = 'adminCharges';

    /**
     * The column a checkout asks. One for someone else, begun by an admin or an integration key, asks the
     * admin's column alone. Otherwise one that saves a method, or that pays a line with a term (of a
     * membership, of a service or of a recurring donation), asks the recurring column, a single payment
     * beside it too, since its method is saved for the renewals. Any other asks the single payments column.
     *
     * @param  bool  $forSomeoneElse  Whether the caller reaches the payer through no relationship of their own.
     * @param  bool  $savesMethod  Whether the checkout saves the method entered.
     * @param  list<InvoiceLine>  $lines  The lines it pays; none for one that only saves a method or pays a purchase.
     */
    public static function forCheckout(bool $forSomeoneElse, bool $savesMethod, array $lines): self
    {
        if ($forSomeoneElse) {
            return self::AdminCharges;
        }
        if ($savesMethod) {
            return self::RecurringCharges;
        }
        foreach ($lines as $line) {
            if ($line->term_starts_on !== null) {
                return self::RecurringCharges;
            }
        }

        return self::SinglePayments;
    }

    /**
     * Whether it is a column offered to customers at checkout.
     */
    public function isCustomers(): bool
    {
        return $this !== self::AdminCharges;
    }
}
