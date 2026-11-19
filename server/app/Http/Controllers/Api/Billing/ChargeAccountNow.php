<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Billing;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Http\Resources\Billing\BillingDueCharge;
use App\Models\People\Person;
use App\Services\Billing\BillingSchedule;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Memberships\MembershipDays;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Bill an account now for what is due today (docs/design.md PAY-6, PAY-33, D197): what the schedule would
 * bill today is invoiced and its charge to the payer's saved method ordered now, carried out afterwards by
 * a worker, so the answer is the invoice and the charge, not yet settled, or no charge where none was
 * ordered. It is the schedule's own run for that payer and day, so a run of the job and a press of this
 * make one invoice and one charge. A saved method charged by a hand that is not its payer's: every caller
 * is asked for the permission to charge a saved method for every record, as an admin's role gives it, and
 * the charge is recorded under that admin, or under the integration key given the permission that calls
 * alone (API-22, R306). It asks a recent reauthentication, and is refused without an `Idempotency-Key`
 * (API-4, PAY-16). Until the migration that keeps the key has run, a key is refused as unavailable.
 */
final readonly class ChargeAccountNow
{
    /**
     * @param  BillingSchedule  $schedule  Bills the account.
     * @param  PermissionAnswer  $permissions  Whether the caller may charge a saved method for every record.
     * @param  ActedByCaller  $actors  Who orders the charge: the caller's person, or an integration key.
     * @param  KeyColumns  $keyColumns  Whether a charge keeps the key that ordered it yet.
     * @param  MembershipDays  $days  Today.
     */
    public function __construct(
        private BillingSchedule $schedule,
        private PermissionAnswer $permissions,
        private ActedByCaller $actors,
        private KeyColumns $keyColumns,
        private MembershipDays $days,
    ) {}

    /**
     * Bill it.
     *
     * @param  Request  $request  The call, which takes no input.
     * @param  Person  $personId  The payer the path named.
     * @return BillingDueCharge|Refusal A refusal with code `permissionMissing` for a caller who may not
     *                                  charge a saved method for every record; `unavailable` for a key
     *                                  while the update that keeps it has not run;
     *                                  `secondFactorNeeded` where only their powers are not live;
     *                                  `nothingOwed` where nothing is due today; `unavailable` while the
     *                                  account is being billed already; `priceUnavailable`, `codeRefused`
     *                                  or `currencyRefused` where the price is refused; and what the
     *                                  charger refuses: `inChargeElsewhere` or `pluginNotOffered`.
     */
    public function __invoke(Request $request, Person $personId): BillingDueCharge|Refusal
    {
        $caller = Caller::of($request);
        $by = $this->actors->of($caller);
        if ($by === null) {
            return StandardRefusals::permissionMissing(Permission::MoneyInvoicePay);
        }
        $everyRecord = $this->permissions->holdsForEveryRecord($caller, Permission::MoneyInvoicePay);
        if ($everyRecord !== true) {
            return $everyRecord->code === RefusalCode::SecondFactorNeeded ? $everyRecord : StandardRefusals::permissionMissing(Permission::MoneyInvoicePay);
        }
        $pending = $this->keyColumns->refusal($by, 'charge accounts', ['charges.ordered_by_integration_key_id']);
        if ($pending !== null) {
            return $pending;
        }
        $run = $this->schedule->run($personId, $this->days->today(), $by);
        if ($run instanceof Refusal) {
            return $run;
        }

        return new BillingDueCharge($run->outcome, $run->invoice->publicId(), $run->charge?->publicId(), $run->charge?->state, $run->words);
    }
}
