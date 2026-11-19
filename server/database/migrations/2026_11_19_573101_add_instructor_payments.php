<?php

/*
 * What the treasurer paid instructors outside the system (docs/design.md INS-6, P6, P7, API-22):
 * `instructor_payments`, one payment to one instructor, how it was paid, its reference (needed for a
 * check and a transfer), the day it was paid, a note, and who recorded it, a person or an integration key,
 * exactly one of the two; `instructor_payment_lines`, each approved line of earnings a payment covers; and
 * `instructor_payment_voids`, a payment recorded by mistake and voided, at most once, with why and who
 * voided it, exactly one of a person or a key. No amount and no status is stored: a payment's amount is
 * the total of its lines, and a line is paid while it is on a payment that is not voided.
 *
 * A line of earnings is on one payment that stands at most. Its first payment line names no line before
 * it, and one line of a line of earnings at most does so; a line of a later payment names the line of the
 * voided payment before it, of the same line of earnings, and each line is named so once at most. So the
 * lines of one line of earnings are one chain, and only its last can be on a payment that stands; that the
 * payment before was voided is the writer's to hold, under its lock. All three are records kept as
 * written: a merge of two people moves a column that names the person merged and changes nothing else.
 * No column has a default and no foreign key acts (R51).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the three tables.
     */
    public function up(): void
    {
        $payments = 'instructor_payments';
        Schema::create($payments, static function (Blueprint $blueprint): void {
            $blueprint->id();
            $blueprint->text('public_id')->unique();
            $blueprint->foreignId('person_id')->constrained('people');
            $blueprint->text('method');
            $blueprint->text('reference')->nullable();
            $blueprint->date('paid_on');
            $blueprint->text('note')->nullable();
            $blueprint->foreignId('recorded_by_person_id')->nullable()->constrained('people');
            $blueprint->foreignId('recorded_by_integration_key_id')->nullable()->constrained('integration_keys');
            $blueprint->timestampsTz(6);

            $blueprint->index('person_id');
            $blueprint->index(['paid_on', 'id']);
            $blueprint->index('recorded_by_person_id');
            $blueprint->index('recorded_by_integration_key_id');
        });
        DB::statement("ALTER TABLE {$payments} ADD CONSTRAINT {$payments}_method_known CHECK (method IN ('cash', 'check', 'transfer'))");
        DB::statement("ALTER TABLE {$payments} ADD CONSTRAINT {$payments}_reference_given CHECK (method = 'cash' OR reference IS NOT NULL)");
        DB::statement("ALTER TABLE {$payments} ADD CONSTRAINT {$payments}_one_recorded_by CHECK ((recorded_by_person_id IS NULL) <> (recorded_by_integration_key_id IS NULL))");

        $lines = 'instructor_payment_lines';
        Schema::create($lines, static function (Blueprint $blueprint): void {
            $blueprint->id();
            $blueprint->text('public_id')->unique();
            $blueprint->foreignId('instructor_payment_id')->constrained('instructor_payments');
            $blueprint->foreignId('instructor_earning_id')->constrained('instructor_earnings');
            $blueprint->unsignedBigInteger('previous_line_id')->nullable()->unique();
            $blueprint->timestampsTz(6);

            $blueprint->index('instructor_payment_id');
            $blueprint->index('instructor_earning_id');
            $blueprint->unique(['id', 'instructor_earning_id'], 'instructor_payment_lines_line_of_earning');
            $blueprint->foreign(['previous_line_id', 'instructor_earning_id'], 'instructor_payment_lines_follows_the_same_earning')->references(['id', 'instructor_earning_id'])->on('instructor_payment_lines');
        });
        DB::statement("CREATE UNIQUE INDEX {$lines}_one_first_line ON {$lines} (instructor_earning_id) WHERE previous_line_id IS NULL");

        $voids = 'instructor_payment_voids';
        Schema::create($voids, static function (Blueprint $blueprint): void {
            $blueprint->id();
            $blueprint->text('public_id')->unique();
            $blueprint->foreignId('instructor_payment_id')->unique()->constrained('instructor_payments');
            $blueprint->text('reason');
            $blueprint->foreignId('voided_by_person_id')->nullable()->constrained('people');
            $blueprint->foreignId('voided_by_integration_key_id')->nullable()->constrained('integration_keys');
            $blueprint->timestampsTz(6);

            $blueprint->index('voided_by_person_id');
            $blueprint->index('voided_by_integration_key_id');
        });
        DB::statement("ALTER TABLE {$voids} ADD CONSTRAINT {$voids}_one_voided_by CHECK ((voided_by_person_id IS NULL) <> (voided_by_integration_key_id IS NULL))");
    }
};
