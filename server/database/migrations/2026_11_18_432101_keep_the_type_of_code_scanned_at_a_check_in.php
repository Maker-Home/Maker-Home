<?php

/*
 * The type of code scanned to check a person in at a class (docs/design.md EVT-9, POR-12): a badge, a
 * class pass or another type of credential, never the code itself. Null for a check-in made by a tap on a
 * name, as every check-in before this was. The answer of checkInRegistration gains the field, so the
 * answers kept for a repeat of it, which hold the shape of before, are forgotten.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The operation whose kept answers hold the shape of before. */
    private const string KEPT_ANSWERS = 'checkInRegistration';

    /**
     * Add the type of code scanned, held to the types of credential there are.
     */
    public function up(): void
    {
        Schema::table('event_check_ins', function (Blueprint $checkIns): void {
            $checkIns->text('credential_type')->nullable();
        });
        DB::statement("ALTER TABLE event_check_ins ADD CONSTRAINT event_check_ins_credential_type CHECK (credential_type IN ('printedCode', 'badge', 'classPass', 'accessCard'))");
        DB::table('idempotency_keys')->where('operation_id', self::KEPT_ANSWERS)->delete();
    }
};
