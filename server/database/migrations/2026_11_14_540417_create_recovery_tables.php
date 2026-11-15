<?php

/*
 * Recovery (docs/design.md PAY-21 to PAY-23, PAY-26, PAY-34, PAY-49): the cases of failed payments, one
 * for each thing a failed charge was for, with the lines of the ledger each case is about; an admin's hold
 * of a case's sequence for a hardship, and its release; an admin's closing of a case, with the reason; and
 * the requests that a person save a payment method with nothing owed. Every one is a record, audited, with
 * a public id; no column has a default and no foreign key acts by itself (R51).
 *
 * Where a case stands is never stored (P6): it is worked out from its lines, the charges that pay them, a
 * hold and a closing. A case is opened with the charge that failed, or with none where the payer had no
 * saved method, which a check holds. A case has at most one hold not yet released, which a partial unique
 * index holds, and at most one closing. Whether a person who was asked saved a method is read from the
 * saved methods when asked.
 *
 * Beside them, the working table of the moments of a case announced once each (D154): the day a person
 * should get in touch, the final notice before grace ends, and the case being recovered or ended.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the tables and the checks that hold their rules.
     */
    public function up(): void
    {
        Schema::create('recovery_cases', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('payer_person_id')->constrained('people');
            $table->text('kind');
            $table->text('for_record');
            $table->text('cause');
            $table->foreignId('failed_charge_id')->nullable()->constrained('charges');
            $table->timestampTz('opened_at', 6);
            $table->date('opened_on');
            $table->timestampsTz(6);

            $table->index(['kind', 'for_record']);
            $table->index('payer_person_id');
            $table->index('failed_charge_id');
        });
        DB::statement("ALTER TABLE recovery_cases ADD CONSTRAINT recovery_cases_cause CHECK (cause IN ('tryAgainLater', 'neverWorks', 'payerMustAct', 'companyFault', 'noSavedMethod'))");
        DB::statement("ALTER TABLE recovery_cases ADD CONSTRAINT recovery_cases_charge_when_charged CHECK ((cause = 'noSavedMethod') = (failed_charge_id IS NULL))");

        Schema::create('recovery_case_lines', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('recovery_case_id')->constrained('recovery_cases');
            $table->foreignId('invoice_line_id')->constrained('invoice_lines');
            $table->timestampTz('added_at', 6);
            $table->timestampsTz(6);

            $table->unique(['recovery_case_id', 'invoice_line_id']);
            $table->index('invoice_line_id');
        });

        Schema::create('recovery_holds', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('recovery_case_id')->constrained('recovery_cases');
            $table->foreignId('held_by_person_id')->constrained('people');
            $table->text('reason');
            $table->timestampTz('held_at', 6);
            $table->foreignId('released_by_person_id')->nullable()->constrained('people');
            $table->timestampTz('released_at', 6)->nullable();
            $table->timestampsTz(6);

            $table->index('recovery_case_id');
        });
        DB::statement('CREATE UNIQUE INDEX recovery_holds_one_live ON recovery_holds (recovery_case_id) WHERE released_at IS NULL');
        DB::statement('ALTER TABLE recovery_holds ADD CONSTRAINT recovery_holds_released_by_whom CHECK ((released_at IS NULL) = (released_by_person_id IS NULL))');

        Schema::create('recovery_closures', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('recovery_case_id')->unique()->constrained('recovery_cases');
            $table->foreignId('closed_by_person_id')->constrained('people');
            $table->text('reason');
            $table->timestampTz('closed_at', 6);
            $table->timestampsTz(6);
        });

        Schema::create('method_requests', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('person_id')->constrained('people');
            $table->text('reason');
            $table->foreignId('requested_by_person_id')->nullable()->constrained('people');
            $table->timestampTz('requested_at', 6);
            $table->timestampsTz(6);

            $table->index('person_id');
        });
        DB::statement("ALTER TABLE method_requests ADD CONSTRAINT method_requests_reason CHECK (reason IN ('pluginClosing', 'cardNotTakenOver', 'legacySubscriber'))");

        Schema::create('recovery_announcements', function (Blueprint $table): void {
            $table->id();
            $table->text('subject_id');
            $table->text('moment');
            $table->timestampTz('announced_at', 6);

            $table->unique(['subject_id', 'moment']);
        });
    }
};
