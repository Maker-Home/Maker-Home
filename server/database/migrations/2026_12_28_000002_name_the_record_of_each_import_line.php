<?php

/*
 * Each line of an import run says what it is about and what settles it (MIG-3, INT-6): the record's name and
 * moment as the source gave them, the type and row key of the record here it is about, where it is not a person,
 * whose row key is `person_id`, the step that settles it and where that step is done, and the fields that differ,
 * a list kept with its line as `{field, source, here}` objects. A record's row key is set exactly where its type is
 * one that is not a person. A line written before has none of them.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the columns, their index and their check.
     */
    public function up(): void
    {
        Schema::table('import_unplaced_records', function (Blueprint $table): void {
            $table->text('name')->nullable();
            $table->timestampTz('at', 6)->nullable();
            $table->text('record_type')->nullable();
            $table->bigInteger('record_id')->nullable();
            $table->text('step')->nullable();
            $table->text('step_at')->nullable();
            $table->jsonb('differences')->nullable();

            $table->index(['record_type', 'record_id']);
        });
        DB::statement("ALTER TABLE import_unplaced_records ADD CONSTRAINT import_unplaced_records_record_known CHECK ((record_type IS NOT NULL AND record_type <> 'person') = (record_id IS NOT NULL))");
    }
};
