<?php

/*
 * courses.pricing_level_change_hours_before, events.pricing_level_change_hours_before and
 * `pricing_level_change_purchases`, a record (docs/design.md EVT-44).
 *
 * A course, for every class of it, and a general event say until how many hours before the first meeting a
 * person may change the pricing level of their own registration, null where a person may not change it. A
 * class has none of its own: it reads its course's.
 *
 * A change to a dearer level is a purchase of its own type, `eventPricingLevelChange`, which pays the
 * difference: one row names the purchase, the registration it changes and the level it changes it to, so the
 * new level's number is held while the purchase is open, counted when asked and never stored. No foreign key
 * acts (R51).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the setting, the purchase type and the table.
     */
    public function up(): void
    {
        foreach (['courses', 'events'] as $tableName) {
            DB::statement("ALTER TABLE {$tableName} ADD COLUMN pricing_level_change_hours_before integer NULL");
            DB::statement("ALTER TABLE {$tableName} ADD CONSTRAINT {$tableName}_pricing_level_change_hours_before_range CHECK (pricing_level_change_hours_before IS NULL OR pricing_level_change_hours_before BETWEEN 0 AND 8760)");
        }
        DB::statement('ALTER TABLE events ADD CONSTRAINT events_pricing_level_change_of_a_general_event_alone CHECK (course_id IS NULL OR pricing_level_change_hours_before IS NULL)');

        DB::statement('ALTER TABLE purchases DROP CONSTRAINT purchases_type');
        DB::statement("ALTER TABLE purchases ADD CONSTRAINT purchases_type CHECK (type IN ('eventRegistration', 'membership', 'item', 'eventPricingLevelChange'))");

        Schema::create('pricing_level_change_purchases', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('purchase_id')->unique()->constrained('purchases');
            $table->foreignId('event_registration_id')->constrained('event_registrations');
            $table->foreignId('event_id')->constrained('events');
            $table->foreignId('from_pricing_level_id')->constrained('pricing_levels');
            $table->foreignId('to_pricing_level_id')->constrained('pricing_levels');
            $table->timestampsTz(6);

            $table->index('event_registration_id');
            $table->index(['event_id', 'to_pricing_level_id']);
        });
        DB::statement('ALTER TABLE pricing_level_change_purchases ADD CONSTRAINT pricing_level_change_purchases_another_level CHECK (from_pricing_level_id <> to_pricing_level_id)');
    }
};
