<?php

/*
 * Setting and removing an event's picture is a permission of its own, events.eventText.edit for a general
 * event and events.courseText.edit for a class, whose picture is its course's (docs/design.md EVT-11,
 * EVT-38), where events.event.manage gave both before. So nobody loses a picture, every integration key given
 * events.event.manage, and every role that carries it by name, is given both beside it. A role that holds the
 * old one by its level in events holds the new ones by that level as well, and is not written. A
 * certification is not written: the catalogue puts all three at a level, so a certification holds them by
 * its level and carries none of them by name. The other permissions of a key, and their order, are kept,
 * and the new ones go after them in the catalogue's order. Each change is a write of the record through the
 * audit path, as the system's doing. Run again, it finds each given already and writes nothing. It names the
 * permissions as plain strings.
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
