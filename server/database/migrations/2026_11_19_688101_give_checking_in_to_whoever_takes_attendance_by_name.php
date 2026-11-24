<?php

/*
 * Checking a person in, finding one by a typed name and making a waiver request at check-in are a
 * permission of their own, events.checkIn.make (docs/design.md EVT-9, HW-11), where events.attendance.take
 * gave them before. So nobody loses a check-in, every integration key given events.attendance.take, and
 * every role that carries it by name, is given events.checkIn.make beside it. A role that holds the old
 * one by its level in events holds the new one by that level as well, and is not written. The other
 * permissions of a key, and their order, are kept, and the new one goes after them. Each change is a write
 * of the record through the audit path, as the system's doing. Run again, it finds each given already and
 * writes nothing. It names both permissions as plain strings.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * Nothing now: the overhaul's migration, `2026_11_19_796101_hold_permissions_one_by_one`, gives each starting
     * role its list of permissions, and every key holds nothing until it is set again.
     */
    public function up(): void {}
};
