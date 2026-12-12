<?php

declare(strict_types=1);

namespace App\Support\ReadIn;

use App\Enums\ReadIn\ReconciliationDifferenceType;
use App\Support\Memberships\Money;
use App\Support\PublicId;

/**
 * One difference between what a payment company reports and the ledger (docs/design.md PAY-14), as the
 * reconciliation names it: its type, the day it is of, the plugin, the company's id of what differs, and,
 * where there is one, the payment here with its payer, each side's amount, and how many it could be the
 * same as where it is matched by amount alone. Worked out when asked, never kept.
 */
final readonly class ReconciliationDifference
{
    /**
     * @param  ReconciliationDifferenceType  $type  What differs.
     * @param  ?string  $day  The day it is of, `Y-m-d` in the organization's time zone; null for one of a plugin as a whole.
     * @param  string  $pluginName  The name of the plugin.
     * @param  ?string  $providerReference  The company's id for the payout, the charge or the report; null where there is none.
     * @param  ?string  $paymentId  The public id of the payment here; null for none.
     * @param  ?PublicId  $payerId  Who paid that payment; null for none.
     * @param  ?string  $payerName  Their name; null for none.
     * @param  ?Money  $ledgerAmount  What the ledger has; null where it has nothing to set beside it.
     * @param  ?Money  $reportedAmount  What the company reported; null where it reported no amount for it.
     * @param  ?int  $possibleMatches  How many of the other side, of the same amount and day, a listed charge or a payment with no company id could be the same as; null where there is none.
     */
    public function __construct(
        public ReconciliationDifferenceType $type,
        public ?string $day,
        public string $pluginName,
        public ?string $providerReference = null,
        public ?string $paymentId = null,
        public ?PublicId $payerId = null,
        public ?string $payerName = null,
        public ?Money $ledgerAmount = null,
        public ?Money $reportedAmount = null,
        public ?int $possibleMatches = null,
    ) {}
}
