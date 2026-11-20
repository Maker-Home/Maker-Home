<?php

/*
 * events and courses: seat_tax_class_key, seat_tax_class_advised_by, materials_fee_tax_class_key and
 * materials_fee_tax_class_advised_by (docs/design.md PAY-67, PAY-72, EVT-1): the tax class a general event's
 * own seat and materials fee are set apart in, and a course's for every class of it, each with on whose
 * advice, required where that class is taxed, so such a line never becomes taxed with no advice on record;
 * null where the line is in its type's class. A class keeps none of its own: its course's are read. The
 * tax table sets them, and the record's audit entry carries them. No foreign key: a key no class has is
 * refused by the tax table, as a service's is.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Keep the class each own line of an event or a course is set apart in, and the advice.
     */
    public function up(): void
    {
        foreach (['events', 'courses'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table): void {
                $table->text('seat_tax_class_key')->nullable();
                $table->text('seat_tax_class_advised_by')->nullable();
                $table->text('materials_fee_tax_class_key')->nullable();
                $table->text('materials_fee_tax_class_advised_by')->nullable();
            });
        }
    }
};
