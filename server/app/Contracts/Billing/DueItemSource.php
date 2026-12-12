<?php

declare(strict_types=1);

namespace App\Contracts\Billing;

use App\Enums\Memberships\MembershipBiller;
use App\Support\Ledger\DueItem;
use App\Support\Stubs\DueItemSources;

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
     * @param  string  $date  The day, `Y-m-d` in the organization's time zone.
     * @param  MembershipBiller  $biller  Who bills the things asked about.
     * @return list<string> The payers' public ids, each once.
     */
    public function listPayersDue(string $date, MembershipBiller $biller): array;

    /**
     * What of this source falls due for each of some payers on each day asked of them, read for them all
     * at once, in a number of statements that does not grow with the payers or the days.
     *
     * @param  array<string, list<string>>  $daysByPayer  The days asked of each payer, `Y-m-d` in the organization's time zone, by the payer's public id.
     * @param  MembershipBiller  $biller  Who bills the things asked about.
     * @return array<string, array<string, list<DueItem>>> The things to bill, at their list price, by the payer's public id, then the day; a payer or a day with nothing due is left out.
     */
    public function listItemsDueByPayer(array $daysByPayer, MembershipBiller $biller): array;

    /**
     * Every thing of this source billed to each of some payers, for the account page and the renewals
     * expected, read for them all at once, in a number of statements that does not grow with the payers.
     *
     * @param  list<string>  $payerPersonIds  The payers' public ids.
     * @param  string  $date  The day the answer is for, `Y-m-d` in the organization's time zone.
     * @return array<string, list<BilledThing>> By the payer's public id; a payer with none is left out.
     */
    public function listBilledThingsByPayer(array $payerPersonIds, string $date): array;
}
