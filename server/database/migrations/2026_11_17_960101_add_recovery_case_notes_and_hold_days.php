<?php

/*
 * What a person does to follow a case of a failed payment through (docs/design.md PAY-26, PAY-35): the
 * notes admins write on a case, each of which may record a personal contact with the payer, and the day a
 * payer promised to pay by, kept on a hold. A note is a record, audited, with a public id, kept as it was
 * written; no column has a default and no foreign key acts by itself (R51). Whether a case was contacted,
 * and when, is read from its notes when asked (P6).
 *
 * A hold is in force while it is not released and its day has not passed; the day is optional, since a
 * hold for a hardship has none.
 *
 * Every message about a case keeps the case's id among its plain parameters, so the messages of one case,
 * and the newest of them, are read through an index on that parameter, kept to the notices of a case.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the notes, give a hold its day, and index the messages of a case.
     */
    public function up(): void
    {
        Schema::create('recovery_case_notes', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('recovery_case_id')->constrained('recovery_cases');
            $table->foreignId('written_by_person_id')->constrained('people');
            $table->text('words');
            $table->boolean('contact');
            $table->timestampTz('written_at', 6);
            $table->timestampsTz(6);

            $table->index(['recovery_case_id', 'id']);
            $table->index('written_by_person_id');
        });

        Schema::table('recovery_holds', function (Blueprint $table): void {
            $table->date('expected_payment_on')->nullable();
        });

        DB::statement("CREATE INDEX messages_recovery_case ON messages (((parameters::jsonb) ->> 'caseId'), id) WHERE notification_key IN ('recovery.paymentFailed', 'recovery.paymentProblem', 'recovery.finalNotice', 'recovery.finalNoticeHousehold')");
    }
};
