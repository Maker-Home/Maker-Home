<?php

/*
 * Two corrections to the tax table (docs/design.md PAY-66, PAY-72).
 *
 * taxes: a rate is still only ever added, but a rate entered wrongly for a day that has not passed is
 * corrected by adding another of the same class, name and day, and the newest of them is the one in force.
 * The unique index on class, name and day is dropped for it, and a plain one on the same columns keeps the
 * read of a class's rates on an index.
 *
 * line_kind_tax_classes.advised_by: on whose advice a kind of line was put in its class, required where
 * that class is taxed, so a charge never becomes taxed with no advice on record; null where the class is
 * untaxed or the kind is in none. Its audit entry carries it.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Let a rate be superseded, and keep the advice a kind is put in a class on.
     */
    public function up(): void
    {
        Schema::table('taxes', function (Blueprint $table): void {
            $table->dropUnique(['tax_class_id', 'name', 'starts_on']);
            $table->index(['tax_class_id', 'name', 'starts_on']);
        });

        Schema::table('line_kind_tax_classes', function (Blueprint $table): void {
            $table->text('advised_by')->nullable();
        });
    }
};
