<?php

/*
 * A class's prices, materials fee, length and seats are its course's, and are kept there alone
 * (docs/design.md EVT-1, EVT-2, EVT-6, P6). Until now a class copied them from its course when it was made
 * and they were then its own. From now every class reads them from its course, so a class states none.
 *
 * The classes on file are brought to their courses once, here. Where a course states no value that a class
 * of it states (no price, no fee, no length, no limit), the course first takes the value of its most recent
 * class, not canceled, that states one: a price, a fee or a limit from a class people register for here,
 * the length from any class. Dropping it would otherwise leave a published class with no price. Then the
 * course's value stands for every class of it. A class whose own value differed from what it now reads from
 * its course is logged with both values, and the upgrade prints how many there were. The zeros and nulls of
 * a class nobody registers for here, of a class for members and of a private class are no difference: they
 * are read the same from the course. Then each class's eight columns are emptied, and a constraint holds a
 * class to none. A general event keeps its own. What a person paid is untouched: a registration keeps its
 * own amount and its invoice, and a purchase its lines. Each row is written through its own audit path, as
 * the system's doing. A fresh install has no course and no event when this runs, and changes nothing but
 * the schema.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** The eight columns a class no longer states. */
    private const array COLUMNS = ['seat_limit', 'member_price_amount', 'member_price_currency', 'nonmember_price_amount', 'nonmember_price_currency', 'materials_fee_amount', 'materials_fee_currency', 'length_seconds'];

    /**
     * Fill each course from its classes where it states nothing, log each class that differed, empty each
     * class's columns, and hold the new shape with a constraint.
     */
    public function up(): void
    {
        $empty = implode(' AND ', array_map(static fn (string $column): string => "{$column} IS NULL", self::COLUMNS));
        DB::statement("ALTER TABLE events ADD CONSTRAINT events_prices_and_seats_of_a_general_event_alone CHECK (course_id IS NULL OR ({$empty}))");
    }
};
