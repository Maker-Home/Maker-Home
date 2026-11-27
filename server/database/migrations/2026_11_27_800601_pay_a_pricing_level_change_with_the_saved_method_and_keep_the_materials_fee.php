<?php

/*
 * courses.keeps_materials_fee, events.keeps_materials_fee and `pricing_level_change_charges`, a record
 * (docs/design.md EVT-7, EVT-44).
 *
 * A course, for every class of it, and a general event say whether a person's cancel after the time for
 * changing the pricing level keeps the materials fee. It is false for every one, and true only where that
 * time is set. A class has none of its own: it reads its course's.
 *
 * A change to a dearer pricing level paid with the payer's saved method raises an invoice of the difference
 * and orders its charge: one row names the registration, the level it changes from and to, the invoice and
 * the charge, so the new level's number is held while the charge is not settled, counted when asked and
 * never stored, and the paid invoice knows which registration takes which level. No foreign key acts (R51).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the setting and the table.
     */
    public function up(): void
    {
        foreach (['courses', 'events'] as $tableName) {
            DB::statement("ALTER TABLE {$tableName} ADD COLUMN keeps_materials_fee boolean NOT NULL DEFAULT false");
            // The default fills the rows that exist and is dropped: every new row states it.
            DB::statement("ALTER TABLE {$tableName} ALTER COLUMN keeps_materials_fee DROP DEFAULT");
            DB::statement("ALTER TABLE {$tableName} ADD CONSTRAINT {$tableName}_keeps_materials_fee_with_a_change_time CHECK (NOT keeps_materials_fee OR pricing_level_change_hours_before IS NOT NULL)");
        }

        Schema::create('pricing_level_change_charges', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('event_registration_id')->constrained('event_registrations');
            $table->foreignId('event_id')->constrained('events');
            $table->foreignId('from_pricing_level_id')->constrained('pricing_levels');
            $table->foreignId('to_pricing_level_id')->constrained('pricing_levels');
            $table->foreignId('invoice_id')->unique()->constrained('invoices');
            $table->foreignId('charge_id')->nullable()->unique()->constrained('charges');
            $table->boolean('by_staff');
            $table->timestampsTz(6);

            $table->index('event_registration_id');
            $table->index(['event_id', 'to_pricing_level_id']);
        });
        DB::statement('ALTER TABLE pricing_level_change_charges ADD CONSTRAINT pricing_level_change_charges_another_level CHECK (from_pricing_level_id <> to_pricing_level_id)');
    }
};
