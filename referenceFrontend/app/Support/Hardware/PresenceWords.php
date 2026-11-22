<?php

declare(strict_types=1);

namespace App\Support\Hardware;

/**
 * The words of the pages of who is in the building and of setting up a browser as hardware (docs/design.md
 * HW-10, HW-13, SEC-67): the set-up page, the hardware's own page and the admin's Who's here page.
 */
final class PresenceWords
{
    /** The title of the set-up page. */
    public const string SET_UP_TITLE = 'Set up this browser';

    /** The key's field. */
    public const string KEY_LABEL = 'The key';

    /** The line under the field. */
    public const string KEY_HINT = 'Paste the key the Hardware page showed when this device was set up, or scan its QR code.';

    /** The button that sends the key. */
    public const string SET_UP = 'Set up';

    /** The refusal of a field sent empty. */
    public const string NO_KEY = 'Paste the key the Hardware page showed for this device.';

    /** The refusal of a key the server takes that is no device's. */
    public const string NOT_A_DEVICE = 'This key is not set up for a device. Use the key the Hardware page showed for this tablet.';

    /** The title of the admin's page. */
    public const string TITLE = "Who's here";

    /** The line under the admin's title. */
    public const string ADMIN_LINE = 'Everyone let in by a scan in the building lately. Nobody badges out, so a person stays here for some hours after their last scan.';

    /** A roster with nobody on it. */
    public const string NOBODY = 'Nobody is in the building.';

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
}
