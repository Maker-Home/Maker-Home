<?php

/*
 * The memberships records (docs/design.md MEM-3, MEM-6, MEM-8, MEM-11, MIG-14, MIG-25): plans, each
 * person's holding of a plan, each paid span of a membership and each pause. Every one of the four is a
 * record, audited, with a public id; no column has a default and no foreign key acts by itself (R51).
 *
 * No standing, paid-through date or start date is stored on a membership: each is derived from its
 * spans, its pauses, its plan's grace period and the holder's suspensions when it is asked (MEM-6, P6).
 * Who bills a membership is recorded on it (MIG-14), since while two systems run it decides which of
 * them may write the membership's dates.
 *
 * One working table beside them, membership_announcements, holds which change of standing was announced
 * for which membership on which day, so that the daily job that announces what the dates make true
 * announces each change once however often it runs. It is working state, not a record.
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
        Schema::create('plans', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->text('name');
            $table->bigInteger('price_amount');
            $table->text('price_currency');
            $table->text('term');
            $table->integer('people_covered');
            $table->bigInteger('grace_period_seconds');
            $table->boolean('needs_approval');
            $table->boolean('public_can_buy');
            $table->timestampsTz(6);
        });
        DB::statement("ALTER TABLE plans ADD CONSTRAINT plans_term_known CHECK (term IN ('monthly', 'yearly'))");
        DB::statement("ALTER TABLE plans ADD CONSTRAINT plans_currency_code CHECK (price_currency ~ '^[A-Z]{3}$')");
        DB::statement('ALTER TABLE plans ADD CONSTRAINT plans_covers_someone CHECK (people_covered >= 1)');
        DB::statement('ALTER TABLE plans ADD CONSTRAINT plans_grace_not_negative CHECK (grace_period_seconds >= 0)');

        Schema::create('memberships', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('person_id')->constrained('people');
            $table->foreignId('plan_id')->constrained('plans');
            $table->foreignId('payer_person_id')->constrained('people');
            $table->foreignId('household_id')->nullable()->constrained('households');
            $table->text('billed_by');
            $table->date('ends_on')->nullable();
            $table->timestampTz('canceled_at', 6)->nullable();
            $table->text('assignment_kind')->nullable();
            $table->text('assignment_reason')->nullable();
            $table->foreignId('assigned_by_person_id')->nullable()->constrained('people');
            $table->timestampsTz(6);

            $table->index('person_id');
            $table->index('plan_id');
            $table->index('payer_person_id');
            $table->index('household_id');
        });
        DB::statement("ALTER TABLE memberships ADD CONSTRAINT memberships_biller_known CHECK (billed_by IN ('here', 'importSource'))");
        DB::statement("ALTER TABLE memberships ADD CONSTRAINT memberships_assignment_kind_known CHECK (assignment_kind IS NULL OR assignment_kind IN ('sponsored', 'scholarship', 'volunteer'))");
        DB::statement('ALTER TABLE memberships ADD CONSTRAINT memberships_assignment_whole CHECK ((assignment_kind IS NULL) = (assignment_reason IS NULL) AND (assignment_kind IS NULL) = (assigned_by_person_id IS NULL))');

        Schema::create('membership_periods', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('membership_id')->constrained('memberships');
            $table->date('starts_on');
            $table->date('paid_through')->nullable();
            $table->text('recorded_by');
            $table->timestampsTz(6);

            $table->index('membership_id');
        });
        DB::statement("ALTER TABLE membership_periods ADD CONSTRAINT membership_periods_source_known CHECK (recorded_by IN ('payment', 'import', 'assignment'))");
        DB::statement('ALTER TABLE membership_periods ADD CONSTRAINT membership_periods_in_order CHECK (paid_through IS NULL OR paid_through >= starts_on)');

        Schema::create('membership_pauses', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('membership_id')->constrained('memberships');
            $table->date('starts_on');
            $table->date('resumes_on')->nullable();
            $table->text('reason');
            $table->foreignId('paused_by_person_id')->nullable()->constrained('people');
            $table->timestampsTz(6);

            $table->index('membership_id');
        });
        DB::statement('ALTER TABLE membership_pauses ADD CONSTRAINT membership_pauses_in_order CHECK (resumes_on IS NULL OR resumes_on >= starts_on)');

        Schema::create('membership_announcements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('membership_id')->constrained('memberships');
            $table->text('hook');
            $table->date('on_day');
            $table->timestampTz('created_at', 6)->useCurrent();

            $table->unique(['membership_id', 'hook', 'on_day']);
        });
    }
};
