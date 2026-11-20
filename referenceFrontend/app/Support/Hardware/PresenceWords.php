<?php

declare(strict_types=1);

namespace App\Support\Hardware;

/**
 * The words of the pages of who is in the building and of setting up a browser as hardware (docs/design.md
 * HW-10, HW-13, SEC-67): the set-up page, the hardware's own page, the who's-here screen and the admin's
 * Who's here page. Each count and each time is the server's or the moment of the read, never one the page
 * worked out.
 */
final class PresenceWords
{
    /** The title of the set-up page. */
    public const string SET_UP_TITLE = 'Set up this browser';

    /** The set-up code's field. */
    public const string CODE_LABEL = 'Set-up code';

    /** The line under the field. */
    public const string CODE_HINT = 'Shown once on the Hardware page when the hardware was added. It works for ten minutes.';

    /** The button that hands the code in. */
    public const string SET_UP = 'Set up';

    /** The title of the who's-here screen and of the admin's page. */
    public const string TITLE = "Who's here";

    /** The line under the admin's title. */
    public const string ADMIN_LINE = 'Everyone let in by a scan in the building lately. Nobody badges out, so a person stays here for some hours after their last scan.';

    /** A roster with nobody on it. */
    public const string NOBODY = 'Nobody is in the building.';

    /** A roster not updated for too long, whose names are no longer shown. */
    public const string STALE = 'Not updated for a while, so no names are shown.';

    /** A roster longer than the pages read. */
    public const string MORE = 'More people are in the building than are shown here.';

    /** The filter that shows every area. */
    public const string ALL = 'All';

    /** The title of the hardware's own page. */
    public const string HARDWARE_TITLE = 'Hardware';

    /** The line of a type with no screen of its own, before its name. */
    private const string SET_UP_AS = 'This browser is set up as ';

    /**
     * The line of a browser that is already set up.
     *
     * @param  string  $name  The hardware's name.
     */
    public static function alreadySetUp(string $name): string
    {
        return 'This browser is already set up as '.$name.'.';
    }

    /**
     * The line of a browser set up as hardware whose type has no screen here.
     *
     * @param  string  $name  The hardware's name.
     */
    public static function nothingToShow(string $name): string
    {
        return self::SET_UP_AS.$name.'. There is nothing to show here.';
    }

    /**
     * How many are in the building, by the rows the server answered.
     *
     * @param  int  $count  The rows.
     */
    public static function inTheBuilding(int $count): string
    {
        return $count.' in the building';
    }

    /**
     * The first words of the line under the roster, before the time of the last read answered.
     *
     * @param  bool  $read  Whether this read was answered.
     * @param  bool  $readBefore  Whether any read was answered, so a time follows.
     */
    public static function updated(bool $read, bool $readBefore): string
    {
        return $read ? 'Updated' : ($readBefore ? 'Not updated since' : 'Not updated');
    }
}
