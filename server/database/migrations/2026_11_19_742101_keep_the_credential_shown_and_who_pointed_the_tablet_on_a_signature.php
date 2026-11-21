<?php

/*
 * A signature made at a check-in tablet says whether the person showed a credential, and names the person
 * who had pointed the tablet at the class (docs/design.md AGR-2, HW-11). `agreement_signatures` gains
 * `credential_type`, the type of credential the check-in was made by, never its code, held to the types of
 * credential there are, and `pointed_by_person_id`, copied from the hardware's record at the moment of
 * signing. Both are written once and never changed; every signature on file keeps null. The answers kept
 * for a repeat of the writes that answer a signature hold the shape of before, so they are forgotten.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The operations whose kept answers hold the shape of before. */
    private const array KEPT_ANSWERS = ['signAgreement', 'recordPaperSignature'];

    /**
     * Add the two columns, the type held to the types of credential there are.
     */
    public function up(): void
    {
        Schema::table('agreement_signatures', function (Blueprint $signatures): void {
            $signatures->text('credential_type')->nullable();
            $signatures->foreignId('pointed_by_person_id')->nullable()->constrained('people');
            $signatures->index('pointed_by_person_id');
        });
        DB::statement("ALTER TABLE agreement_signatures ADD CONSTRAINT agreement_signatures_credential_type CHECK (credential_type IN ('badge', 'classPass', 'accessCard'))");
        DB::table('idempotency_keys')->whereIn('operation_id', self::KEPT_ANSWERS)->delete();
    }
};
