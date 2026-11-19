<?php

/*
 * The age saved on a person where no date of birth is known (docs/design.md AGR-8, MEM-22): `people`
 * gains `stated_age`, `adult` for 18 or older and `under18`, the answer given at onboarding, null where
 * none was given. A check holds it to the two. Every person on file has none. The answer of a person
 * gains the field, and a signature request's answer says who still signs in place of who signs, so the
 * answers kept for a repeat of the operations that answer either, which hold the shape of before, are
 * forgotten.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** The operations whose kept answers hold the shape of before. */
    private const array KEPT_ANSWERS = ['createPerson', 'createSignatureRequest', 'createPersonSignatureRequest', 'signSignatureRequestAgreement'];

    /**
     * Add the age a person states, and forget the kept answers of the shape of before.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE people ADD COLUMN stated_age text NULL');
        DB::statement("ALTER TABLE people ADD CONSTRAINT people_stated_age_known CHECK (stated_age IS NULL OR stated_age IN ('adult', 'under18'))");
        DB::table('idempotency_keys')->whereIn('operation_id', self::KEPT_ANSWERS)->delete();
    }
};
