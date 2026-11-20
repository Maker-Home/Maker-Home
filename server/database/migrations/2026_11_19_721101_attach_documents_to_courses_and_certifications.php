<?php

/*
 * A course and a certification each carry documents (docs/design.md CNT-7): `course_documents` and
 * `certification_documents`, one row for each document a record carries, at its place in the record's list,
 * from 1. A record carries a document once, and one document at each place; the place is checked when the
 * change commits, so a list put in another order is written row by row. One document may go with a course
 * and with a certification. Each table is a record, audited as a change of the course or the certification it
 * belongs to, with a public id; no column has a default and no reference acts by itself (R51). No row names a
 * person, so a merge touches neither. Every course and certification there carries none. Safe to run again.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Each table, by the column of the record it belongs to and that record's table. */
    private const array TABLES = [
        'course_documents' => ['course_id', 'courses'],
        'certification_documents' => ['certification_id', 'certifications'],
    ];

    /**
     * Make the tables.
     */
    public function up(): void
    {
        foreach (self::TABLES as $name => [$column, $records]) {
            if (Schema::hasTable($name)) {
                continue;
            }
            Schema::create($name, static function (Blueprint $table) use ($column, $records): void {
                $table->id();
                $table->text('public_id')->unique();
                $table->foreignId($column)->constrained($records);
                $table->foreignId('document_id')->constrained('documents');
                $table->smallInteger('position');
                $table->timestampsTz(6);

                $table->index('document_id');
            });
            DB::statement("ALTER TABLE {$name} ADD CONSTRAINT {$name}_position_from_one CHECK (position >= 1)");
            DB::statement("ALTER TABLE {$name} ADD CONSTRAINT {$name}_once UNIQUE ({$column}, document_id)");
            DB::statement("ALTER TABLE {$name} ADD CONSTRAINT {$name}_one_at_each_place UNIQUE ({$column}, position) DEFERRABLE INITIALLY DEFERRED");
        }
    }
};
