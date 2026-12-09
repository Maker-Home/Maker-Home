<?php

/*
 * A reimbursement request is approved at any amount not below nothing (docs/design.md PAY-76): the check that
 * an approval has its line holds the amount approved to that alone, whatever was asked. No row changes.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Make the check again, with the amount approved held only to nothing or more.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE reimbursement_requests DROP CONSTRAINT reimbursement_requests_approval_has_its_line');
        DB::statement("ALTER TABLE reimbursement_requests ADD CONSTRAINT reimbursement_requests_approval_has_its_line CHECK ((ended_as = 'approved') = (earning_id IS NOT NULL AND approved_amount IS NOT NULL) AND (approved_amount IS NULL OR approved_amount >= 0))");
    }
};
