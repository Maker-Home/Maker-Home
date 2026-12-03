<?php

/*
 * What clearing a unit of an extra item needs (docs/design.md SVC-14, SVC-15, NTF-4).
 *
 * `items.clear_days`: how many days the holder of a unit has to clear it once the holding ends or expires.
 * Every item on file takes 30, the default a new one is given unless said; the default is dropped once they
 * have it, so no column of a record is filled by the database (R51).
 *
 * `unit_releases.note`: the line a steward writes when confirming a unit empty, what was found and what
 * became of it; null where there was nothing to say. Ordinary.
 *
 * `notification_step_sends.anchor_at`, a working table: the day a sequence anchored to a day of its record
 * counts its steps back from, as the moment that day begins; null for a sequence counted from its start.
 *
 * `item_announcements.public_id`, a working table: the id a claim of the moment a unit is to be cleared is
 * given, which the sequence that tells the holder is about; null on the other moments.
 *
 * An item's units are listed by where each is, then by number, then as they were added, and may be kept to
 * one place, through an index that ends in that order.
 *
 * The holder notices of a holding keep its id among their plain parameters, and are read by it through an
 * index kept to those notices.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Add the columns and the index.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE items ADD COLUMN clear_days integer NOT NULL DEFAULT 30');
        DB::statement('ALTER TABLE items ALTER COLUMN clear_days DROP DEFAULT');
        DB::statement('ALTER TABLE items ADD CONSTRAINT items_clear_days_in_range CHECK (clear_days BETWEEN 0 AND 365)');
        DB::statement('ALTER TABLE unit_releases ADD COLUMN note text NULL');
        DB::statement('ALTER TABLE notification_step_sends ADD COLUMN anchor_at timestamptz NULL');
        DB::statement('ALTER TABLE item_announcements ADD COLUMN public_id text NULL UNIQUE');
        DB::statement('CREATE INDEX item_units_in_list_order ON item_units (item_id, location, number, id)');
        DB::statement("CREATE INDEX messages_recurring_item ON messages (((parameters::jsonb) ->> 'recurringItemId'), id) WHERE notification_key IN ('item.taken', 'item.unitAssigned', 'item.expiring', 'item.expired', 'item.noLongerIncluded', 'item.unitToClear')");
    }
};
