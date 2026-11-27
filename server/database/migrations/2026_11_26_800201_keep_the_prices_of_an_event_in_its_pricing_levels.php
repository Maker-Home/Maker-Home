<?php

/*
 * Pricing levels (docs/design.md EVT-43, EVT-5, PAY-67): `pricing_levels`, a record, and
 * `event_purchase_seats`, a record.
 *
 * A pricing level is one of the ways an event is registered for. It belongs to a course, whose classes all
 * read it, or to a general event, exactly one of the two, and stands at its position among its owner's. It
 * has a name, null where its owner has it alone, a line of description, a member's price, a nonmember's
 * price and a materials fee, each null for none and never below nothing, the most registrations of it at one
 * event, null for no such number, and the tax class its seat and its materials fee are each set apart in,
 * with on whose advice. It is retired and never deleted. The prices, the materials fee and the tax classes
 * of a course and of an event move onto their levels, and the columns on the course and the event go: each
 * course and each general event is given one level holding them, and each registration names the level of
 * its event. A class keeps none of its own, so a class that recorded its prices keeps them no more.
 *
 * A registration names its level, and a purchase of seats keeps how many seats of each level it holds, so
 * the seats a level's open purchases hold are counted when asked and never stored. No column has a default
 * and no foreign key acts (R51).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The columns of the prices and the tax classes that move onto the levels. */
    private const array MOVED = ['member_price_amount', 'member_price_currency', 'nonmember_price_amount', 'nonmember_price_currency', 'materials_fee_amount', 'materials_fee_currency', 'seat_tax_class_key', 'seat_tax_class_advised_by', 'materials_fee_tax_class_key', 'materials_fee_tax_class_advised_by'];

    /**
     * Make the levels, give each course and general event one, name it on each registration, and take the
     * moved columns off the course and the event.
     */
    public function up(): void
    {
        Schema::create('pricing_levels', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('course_id')->nullable()->constrained('courses');
            $table->foreignId('event_id')->nullable()->constrained('events');
            $table->integer('position');
            $table->text('name')->nullable();
            $table->text('description')->nullable();
            $table->bigInteger('member_price_amount')->nullable();
            $table->text('member_price_currency')->nullable();
            $table->bigInteger('nonmember_price_amount')->nullable();
            $table->text('nonmember_price_currency')->nullable();
            $table->bigInteger('materials_fee_amount')->nullable();
            $table->text('materials_fee_currency')->nullable();
            $table->integer('registration_limit')->nullable();
            $table->timestampTz('retired_at', 6)->nullable();
            $table->text('seat_tax_class_key')->nullable();
            $table->text('seat_tax_class_advised_by')->nullable();
            $table->text('materials_fee_tax_class_key')->nullable();
            $table->text('materials_fee_tax_class_advised_by')->nullable();
            $table->timestampsTz(6);

            $table->index('course_id');
            $table->index('event_id');
        });
        DB::statement('ALTER TABLE pricing_levels ADD CONSTRAINT pricing_levels_one_owner CHECK ((course_id IS NULL) <> (event_id IS NULL))');
        DB::statement('ALTER TABLE pricing_levels ADD CONSTRAINT pricing_levels_position_not_below_nothing CHECK (position >= 0)');
        DB::statement('ALTER TABLE pricing_levels ADD CONSTRAINT pricing_levels_limit_at_least_one CHECK (registration_limit IS NULL OR registration_limit >= 1)');
        foreach (['member_price', 'nonmember_price', 'materials_fee'] as $price) {
            DB::statement("ALTER TABLE pricing_levels ADD CONSTRAINT pricing_levels_{$price}_whole CHECK (({$price}_amount IS NULL) = ({$price}_currency IS NULL) AND ({$price}_amount IS NULL OR {$price}_amount >= 0))");
        }

        $now = now()->format('Y-m-d H:i:s.uP');
        $moved = implode(', ', self::MOVED);
        DB::statement("INSERT INTO pricing_levels (public_id, course_id, event_id, position, {$moved}, created_at, updated_at)
            SELECT 'Lv' || substr(md5('course' || id::text || public_id), 1, 20), id, NULL, 0, {$moved}, '{$now}', '{$now}' FROM courses");
        DB::statement("INSERT INTO pricing_levels (public_id, course_id, event_id, position, {$moved}, created_at, updated_at)
            SELECT 'Lv' || substr(md5('event' || id::text || public_id), 1, 20), NULL, id, 0, {$moved}, '{$now}', '{$now}' FROM events WHERE course_id IS NULL");

        DB::statement('ALTER TABLE event_registrations ADD COLUMN pricing_level_id bigint NULL REFERENCES pricing_levels (id)');
        DB::statement('UPDATE event_registrations SET pricing_level_id = pricing_levels.id FROM events, pricing_levels
            WHERE events.id = event_registrations.event_id AND (pricing_levels.event_id = events.id OR pricing_levels.course_id = events.course_id)');
        DB::statement('ALTER TABLE event_registrations ALTER COLUMN pricing_level_id SET NOT NULL');
        DB::statement('CREATE INDEX event_registrations_pricing_level_id_index ON event_registrations (pricing_level_id)');

        Schema::create('event_purchase_seats', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('event_purchase_id')->constrained('event_purchases');
            $table->foreignId('pricing_level_id')->constrained('pricing_levels');
            $table->integer('seats');
            $table->timestampsTz(6);

            $table->unique(['event_purchase_id', 'pricing_level_id']);
            $table->index('pricing_level_id');
        });
        DB::statement('ALTER TABLE event_purchase_seats ADD CONSTRAINT event_purchase_seats_at_least_one CHECK (seats >= 1)');

        DB::statement('ALTER TABLE events DROP CONSTRAINT events_prices_and_seats_of_a_general_event_alone');
        DB::statement('ALTER TABLE events ADD CONSTRAINT events_seats_of_a_general_event_alone CHECK ((course_id IS NULL OR recorded_at IS NOT NULL) OR (seat_limit IS NULL AND length_seconds IS NULL))');
        foreach (['events', 'courses'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table): void {
                $table->dropColumn(self::MOVED);
            });
        }
    }
};
