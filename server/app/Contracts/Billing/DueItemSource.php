<?php

declare(strict_types=1);

namespace App\Contracts\Billing;

use App\Enums\Memberships\MembershipBiller;
use App\Support\Ledger\DueItem;
use App\Support\Seams\DueItemSources;

/**
 * A part that bills something, as the billing schedule asks it (docs/design.md PAY-33, P5): memberships,
 * services, recurring donations. The schedule is the one decider of what is charged when; a source only
 * answers what it owns, and is registered in {@see DueItemSources} from its part's
 * service provider. Each answer is worked out from the records when asked, and a source writes nothing.
 * A biller is asked about because shadow billing asks what would fall due for what the import source
 * bills, while this system charges only what it bills itself (MIG-14, MIG-15).
 */
interface DueItemSource
{
    /**
     * The payers with something of this source due on a day.
     *
     * @param  string  $onDay  The day, `Y-m-d` in the organization's time zone.
     * @param  MembershipBiller  $biller  Who bills the things asked about.
     * @return list<string> The payers' public ids, each once.
     */
    public function payersDue(string $onDay, MembershipBiller $biller): array;

    /**
     * What of this source falls due for one payer on a day.
     *
     * @param  string  $payerPersonId  The payer's public id.
     * @param  string  $onDay  The day, `Y-m-d` in the organization's time zone.
     * @param  MembershipBiller  $biller  Who bills the things asked about.
     * @return list<DueItem> The things to bill, at their list price.
     */
    public function itemsDue(string $payerPersonId, string $onDay, MembershipBiller $biller): array;

    /**
     * Every thing of this source billed to one payer, for the account page.
     *
     * @param  string  $payerPersonId  The payer's public id.
     * @param  string  $onDay  The day the answer is for, `Y-m-d` in the organization's time zone.
     * @return list<BilledThing>
     */
    public function billedThings(string $payerPersonId, string $onDay): array;
}
