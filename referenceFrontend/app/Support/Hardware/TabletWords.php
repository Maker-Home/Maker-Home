<?php

declare(strict_types=1);

namespace App\Support\Hardware;

use App\ApiClient\HardwareState;
use App\Support\Admin\Words;

/**
 * The words of a check-in tablet (docs/design.md HW-11, HW-12, EVT-9, AGR-6): its screen at the door,
 * "Sign an agreement" or pointed at a class, its answers and its signing step, and the card "Check-in tablets" on a class's
 * page, from which an instructor or an admin points one. Short, and the usual words; a refusal is the
 * server's own.
 */
final class TabletWords
{
    /** How a time is written. */
    private const string TIME = 'g:i A';

    /** How a day other than today is written, as the server writes it. */
    private const string DAY = 'l, F j';

    /** The page's title. */
    public const string TITLE = 'Check-in';

    /** The title and the heading of the screen where a person scans to sign what the tablet's place asks. */
    public const string SIGN_AN_AGREEMENT = 'Sign an agreement';

    /** What that screen says where the camera could not be opened. */
    public const string NO_CAMERA = 'The camera could not be opened. Scan with the scanner.';

    /** The line under the scan on that screen. */
    public const string NO_BADGE = 'No badge or pass? Ask an admin.';

    /** What that screen says where the tablet's key may not make a request to sign. */
    public const string NO_SIGNATURES = 'This tablet doesn\'t take signatures. Ask an admin.';

    /** What that screen says once it has not been answered for a while. */
    public const string SIGNING_STALE = 'Signing is not working right now. Ask an admin.';

    /** What the screen says once the last part of a request made by a scan to sign is signed, and nothing is left. */
    public const string SIGNED_THANKS = 'Signed. Thank you.';

    /** The heading over the scan. */
    public const string SCAN = 'Scan your badge or pass';

    /** The label of the field a desk scanner types into. */
    public const string SCAN_FIELD = 'Badge or pass';

    /** The heading over the name. */
    public const string TYPE = 'Or type your name';

    /** What the screen says where nobody registered matches the name typed. */
    public const string NO_MATCH = 'No one registered by that name. Ask the instructor.';

    /** What the screen says once the last part is signed at the tablet. */
    public const string SIGNED = 'Signed. You are checked in.';

    /** What the screen says where a check-in may have been taken and no answer came. */
    public const string MAY_HAVE_GONE_THROUGH = 'This may have gone through. Ask the instructor.';

    /** What the screen says once it has not been answered for a while. */
    public const string STALE = 'Check-in is not working right now. Ask the instructor.';

    /** The button that leaves the document unsigned and goes back to check-in. */
    public const string CANCEL = 'Cancel signing';

    /** The line under the document, whose page goes back to check-in by itself. */
    public const string GOES_BACK = 'This page goes back to check-in after a minute with nothing typed or pressed.';

    /** The line under the document signed by a scan to sign, whose page goes back by itself. */
    public const string CLOSES = 'This page closes after a minute with nothing typed or pressed.';

    /** What the signing page says at a tablet where a request made by a scan to sign no longer works. */
    public const string SIGNING_ENDED = 'This no longer works. Scan your badge or pass again.';

    /** The card's title, on a class's page. */
    public const string CARD_TITLE = 'Check-in tablets';

    /** What the card says where no tablet is set up. */
    public const string NONE = 'No check-in tablets are set up.';

    /** The button that points an available tablet at the class. */
    public const string POINT = 'Point here';

    /** The button that releases a tablet pointed at the class. */
    public const string RELEASE = 'Release';

    /** The mark beside a tablet pointed at the class. */
    public const string POINTED_HERE = 'Pointed here';

    /** The mark of a tablet pointed at another class. */
    public const string IN_USE = 'In use';

    /** The button drawn disabled where the person may not point a tablet. */
    public const string POINT_A_TABLET = 'Point a tablet';

    /** Why that button is disabled. */
    public const string CANT_POINT = 'You can\'t point a tablet at this class.';

    /** What a class's page says once a tablet is released. */
    public const string RELEASED = 'The tablet is released.';

    /** The title of the box that asks before a release. */
    public const string RELEASE_TITLE = 'Release this tablet?';

    /** What that box says. */
    public const string RELEASE_WORDS = 'It stops checking people in to this class.';

    /**
     * What the screen says once a person is checked in: "Checked in. Welcome, Sample Person."
     *
     * @param  string  $name  The name the server answered.
     */
    public static function checkedIn(string $name): string
    {
        return 'Checked in. Welcome, '.$name.'.';
    }

    /**
     * What the screen says where something is still to sign, with the title of the first document left:
     * "Sample Person, sign Shop safety agreement to finish checking in."
     *
     * @param  string  $name  The name the server answered.
     * @param  string  $title  The title of the first document left to sign.
     */
    public static function toSign(string $name, string $title): string
    {
        return $name.', sign '.$title.' to finish checking in.';
    }

    /**
     * The button that opens the first document left to sign: "Sign Shop safety agreement", or "Sign"
     * where no title is kept.
     *
     * @param  ?string  $title  Its title; null for none.
     */
    public static function sign(?string $title): string
    {
        return $title === null || $title === '' ? 'Sign' : 'Sign '.$title;
    }

    /**
     * What the screen says to a check-in too early, with when check-in opens, in the organization's time
     * zone: "Check-in opens at 5:00 PM." on today, and with its day on another, "Check-in opens Tuesday,
     * November 24 at 5:00 PM.", in the day words the server writes.
     *
     * @param  \DateTimeImmutable  $opensAt  When check-in opens, as the server answered it.
     * @param  \DateTimeImmutable  $now  Now.
     * @param  \DateTimeZone  $zone  The organization's time zone.
     */
    public static function tooEarly(\DateTimeImmutable $opensAt, \DateTimeImmutable $now, \DateTimeZone $zone): string
    {
        $opens = $opensAt->setTimezone($zone);
        $time = $opens->format(self::TIME);

        return $opens->format('Y-m-d') === $now->setTimezone($zone)->format('Y-m-d')
            ? 'Check-in opens at '.$time.'.'
            : 'Check-in opens '.$opens->format(self::DAY).' at '.$time.'.';
    }

    /**
     * The line on a class's screen over the way to "Sign an agreement": "Not here for Woodshop basics?".
     *
     * @param  string  $class  The class's title.
     */
    public static function notHereFor(string $class): string
    {
        return 'Not here for '.$class.'?';
    }

    /**
     * The button that goes back from "Sign an agreement" to the class's screen: "Back to Woodshop basics",
     * or "Back" where the class's title is not known.
     *
     * @param  ?string  $class  The class's title; null where it is not known.
     */
    public static function backTo(?string $class): string
    {
        return $class === null || $class === '' ? 'Back' : 'Back to '.$class;
    }

    /**
     * What the screen says once a part is signed and the tablet's place asks another agreement: "Signed.
     * Scan again to sign Shop rules."
     *
     * @param  string  $title  The title of the next agreement left.
     */
    public static function scanAgain(string $title): string
    {
        return 'Signed. Scan again to sign '.$title.'.';
    }

    /**
     * What a class's page says once a tablet is pointed at it.
     *
     * @param  string  $name  The tablet's name.
     */
    public static function pointed(string $name): string
    {
        return $name.' is pointed here.';
    }

    /**
     * A tablet's status, in the words of the Hardware page.
     *
     * @param  HardwareState|string  $state  The status the server worked out, or the text of one a newer server sent.
     */
    public static function status(HardwareState|string $state): string
    {
        return match ($state) {
            HardwareState::Online => 'Online',
            HardwareState::Offline => 'Offline',
            HardwareState::NotSetUp => 'Not set up',
            HardwareState::Revoked => 'Revoked',
            HardwareState::Retired => 'Deleted',
            default => Words::of($state),
        };
    }
}
