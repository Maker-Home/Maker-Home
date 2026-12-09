<?php

/*
 * An instructor's reimbursement requests (docs/design.md PAY-74 to PAY-77): `reimbursement_requests`, a record
 * that belongs to the instructor who asked, naming the class, the amount asked and what it was for, and how it
 * ended once: approved, declined or withdrawn, when, by a person or an integration key (at most one of the two,
 * API-22), the reason of a decline, the amount approved and the line of pay the approval wrote. A request that
 * has not ended waits; one whose line a negating line names is voided, which is worked out and not stored (P6).
 * `reimbursement_receipts` holds the pictures of a request's receipt, one to three, each the record its stored
 * file belongs to, with its place and the width and height its header gave. A line of instructor earnings may
 * now be of the type `reimbursement`: the approval's line, which names no line and has no reason, and a void's
 * line, which names the line it voids and says why, one void for a line at most. No column has a default and no foreign key acts (R51).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the two tables, and let a line of earnings be a reimbursement.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE instructor_earnings DROP CONSTRAINT IF EXISTS instructor_earnings_type_known');
        DB::statement("ALTER TABLE instructor_earnings ADD CONSTRAINT instructor_earnings_type_known CHECK (type IN ('pay', 'correction', 'reimbursement'))");
        DB::statement('ALTER TABLE instructor_earnings DROP CONSTRAINT IF EXISTS instructor_earnings_correction_names_its_line');
        DB::statement("ALTER TABLE instructor_earnings ADD CONSTRAINT instructor_earnings_correction_names_its_line CHECK ((corrects_earning_id IS NULL) = (reason IS NULL) AND (type <> 'pay' OR corrects_earning_id IS NULL) AND (type <> 'correction' OR corrects_earning_id IS NOT NULL))");
        DB::statement("CREATE UNIQUE INDEX instructor_earnings_one_reimbursement_void ON instructor_earnings (corrects_earning_id) WHERE type = 'reimbursement'");
        DB::statement("ALTER TABLE instructor_earnings ADD CONSTRAINT instructor_earnings_reimbursement_by_hand CHECK (type <> 'reimbursement' OR (NOT worked_out AND (made_by_person_id IS NOT NULL OR made_by_integration_key_id IS NOT NULL)))");

        Schema::create('reimbursement_requests', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('person_id')->constrained('people');
            $table->foreignId('event_id')->constrained('events');
            $table->bigInteger('amount');
            $table->text('currency');
            $table->text('description');
            $table->timestampTz('ended_at', 6)->nullable();
            $table->text('ended_as')->nullable();
            $table->foreignId('ended_by_person_id')->nullable()->constrained('people');
            $table->foreignId('ended_by_integration_key_id')->nullable()->constrained('integration_keys');
            $table->text('end_reason')->nullable();
            $table->bigInteger('approved_amount')->nullable();
            $table->foreignId('earning_id')->nullable()->unique()->constrained('instructor_earnings');
            $table->timestampsTz(6);

            $table->index(['person_id', 'id']);
            $table->index(['event_id', 'id']);
            $table->index(['ended_as', 'id']);
            $table->index('ended_by_person_id');
            $table->index('ended_by_integration_key_id');
        });
        DB::statement('ALTER TABLE reimbursement_requests ADD CONSTRAINT reimbursement_requests_amount_above_nothing CHECK (amount > 0)');
        DB::statement("ALTER TABLE reimbursement_requests ADD CONSTRAINT reimbursement_requests_ended_as_known CHECK ((ended_at IS NULL AND ended_as IS NULL) OR (ended_at IS NOT NULL AND ended_as IN ('approved', 'declined', 'withdrawn')))");
        DB::statement('ALTER TABLE reimbursement_requests ADD CONSTRAINT reimbursement_requests_one_ended_by CHECK (ended_by_person_id IS NULL OR ended_by_integration_key_id IS NULL)');
        DB::statement("ALTER TABLE reimbursement_requests ADD CONSTRAINT reimbursement_requests_approval_has_its_line CHECK ((ended_as = 'approved') = (earning_id IS NOT NULL AND approved_amount IS NOT NULL) AND (approved_amount IS NULL OR (approved_amount >= 0 AND approved_amount <= amount)))");
        DB::statement('CREATE INDEX reimbursement_requests_waiting ON reimbursement_requests (id) WHERE ended_at IS NULL');

        Schema::create('reimbursement_receipts', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('reimbursement_request_id')->constrained('reimbursement_requests');
            $table->smallInteger('position');
            $table->integer('width');
            $table->integer('height');
            $table->timestampsTz(6);

            $table->unique(['reimbursement_request_id', 'position']);
        });
        DB::statement('ALTER TABLE reimbursement_receipts ADD CONSTRAINT reimbursement_receipts_position_of_three CHECK (position >= 0 AND position < 3)');
        DB::statement('ALTER TABLE reimbursement_receipts ADD CONSTRAINT reimbursement_receipts_size_above_nothing CHECK (width > 0 AND height > 0)');
    }
};
