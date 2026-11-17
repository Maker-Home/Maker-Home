<?php

/*
 * One more cause a case of a failed payment is opened with (docs/design.md PAY-56, PAY-58): a payment of a
 * subscription the payment company runs itself that failed, was skipped or did not come,
 * `subscriptionNotPaid`. Nothing was charged here, so a case of it names no charge, as a case of a payer
 * with no saved method does. Both checks of `recovery_cases` are made again to take it.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Make the two checks again.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE recovery_cases DROP CONSTRAINT recovery_cases_cause');
        DB::statement("ALTER TABLE recovery_cases ADD CONSTRAINT recovery_cases_cause CHECK (cause IN ('tryAgainLater', 'neverWorks', 'payerMustAct', 'companyFault', 'noSavedMethod', 'subscriptionNotPaid'))");
        DB::statement('ALTER TABLE recovery_cases DROP CONSTRAINT recovery_cases_charge_when_charged');
        DB::statement("ALTER TABLE recovery_cases ADD CONSTRAINT recovery_cases_charge_when_charged CHECK ((cause IN ('noSavedMethod', 'subscriptionNotPaid')) = (failed_charge_id IS NULL))");
    }
};
