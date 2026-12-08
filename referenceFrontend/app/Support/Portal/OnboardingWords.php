<?php

declare(strict_types=1);

namespace App\Support\Portal;

use App\ApiClient\AgreementSigningPlace;
use App\ApiClient\PersonReference;
use App\Support\Admin\Words;

/**
 * The words of the onboarding pages (docs/design.md MEM-22): when a step's record was made, as a person
 * beside the new member reads it, "at 9:58" today and "on November 3, 2026" before; who made it, "by
 * Sample Admin", left out where the server gives no name; how an agreement was signed, by the place
 * the signature records; and the card step's lines and buttons.
 */
final class OnboardingWords
{
    /** The format of a day. */
    public const string DAY = 'F j, Y';

    /** The line of a credential's step that accepts an access card, where the person holds no card assigned now. */
    public const string NO_CARD = 'No card yet.';

    /** The line of a credential's step that accepts a QR badge, where the person's badge has not been used. */
    public const string NO_BADGE = 'Badge not scanned yet.';

    /** The line of a credential's step that accepts either, where neither is done. */
    public const string NO_CARD_OR_BADGE = 'No card yet, and badge not scanned yet.';

    /** The line of a credential's step that accepts a QR badge, once the person's badge has been used. */
    public const string BADGE_USED = 'Badge scanned.';

    /** The line of a credential's step that accepts either, once one is done, where the caller can't see the cards. */
    public const string CARD_OR_BADGE = 'Card assigned or badge scanned.';

    /** The card step's button where the person holds no card assigned now. */
    public const string ASSIGN_CARD = 'Assign card';

    /** The card step's button where the person holds one already. */
    public const string ASSIGN_ANOTHER = 'Assign another';

    /** What the person's page says once a card is assigned. */
    public const string CARD_ASSIGNED = 'Card assigned';

    /** What Scan badge says where the badge scanned is not the person's. */
    public const string SOMEONE_ELSES_BADGE = 'That badge is someone else\'s.';

    /** What Grant says while what is required cannot be read. */
    public const string REQUIREMENTS_UNREAD = 'You can\'t grant until what is required can be read.';

    /** The name of the place a check-in tablet's signature records, as every page that says where a signature was made calls it. */
    public const string CHECK_IN_TABLET = 'check-in tablet';

    /** The format of a time today. */
    private const string TIME = 'g:i';

    /**
     * A day of the calendar as `Y-m-d` gives it, as the page writes a day: "January 15, 2030"; the text
     * as it came where it is not one.
     *
     * @param  string  $day  The day.
     */
    public static function date(string $day): string
    {
        $read = \DateTimeImmutable::createFromFormat('!Y-m-d', $day);

        return $read === false ? $day : $read->format(self::DAY);
    }

    /**
     * When something was done: "at {time}" where it was today in the organization's time zone, and
     * "on {day}" otherwise.
     *
     * @param  \DateTimeImmutable  $at  When it was done.
     * @param  \DateTimeImmutable  $now  The moment now.
     * @param  \DateTimeZone  $zone  The organization's time zone.
     */
    public static function when(\DateTimeImmutable $at, \DateTimeImmutable $now, \DateTimeZone $zone): string
    {
        $there = $at->setTimezone($zone);

        return $there->format('Y-m-d') === $now->setTimezone($zone)->format('Y-m-d')
            ? 'at '.$there->format(self::TIME)
            : 'on '.$there->format(self::DAY);
    }

    /**
     * The day something was done, in the organization's time zone.
     *
     * @param  \DateTimeImmutable  $at  When it was done.
     * @param  \DateTimeZone  $zone  The organization's time zone.
     */
    public static function day(\DateTimeImmutable $at, \DateTimeZone $zone): string
    {
        return $at->setTimezone($zone)->format(self::DAY);
    }

    /**
     * Who did it, as " by {name}", with the space before it; empty where nobody is named.
     *
     * @param  ?PersonReference  $who  Who did it, as the server names them.
     */
    public static function by(?PersonReference $who): string
    {
        return $who === null ? '' : ' by '.$who->name;
    }

    /**
     * How an agreement was signed, by the place its signature records: "on their phone", "on paper".
     * A place this frontend does not know is shown as the kit shows any other unknown value.
     *
     * @param  AgreementSigningPlace|string  $place  The place, as the API answered it.
     */
    public static function how(AgreementSigningPlace|string $place): string
    {
        $known = $place instanceof AgreementSigningPlace ? $place : AgreementSigningPlace::tryFrom($place);

        return match ($known) {
            AgreementSigningPlace::Onboarding, AgreementSigningPlace::CheckIn => 'on their phone',
            AgreementSigningPlace::CheckInTablet => 'at a '.self::CHECK_IN_TABLET,
            AgreementSigningPlace::Portal => 'in their account',
            AgreementSigningPlace::Joining => 'when they joined',
            AgreementSigningPlace::Registering => 'when they registered',
            AgreementSigningPlace::HandOver => 'on a shared screen',
            AgreementSigningPlace::Paper => 'on paper',
            AgreementSigningPlace::Imported => 'brought in by the import',
            null => Words::of($place),
        };
    }

    /**
     * What Grant says while a requirement is not met, naming each: "Still needed: Shop safety agreement and ID check."
     *
     * @param  list<string>  $names  The requirements' names, in order; at least one.
     */
    public static function stillNeeded(array $names): string
    {
        return 'Still needed: '.self::names($names).'.';
    }

    /**
     * Names as a sentence lists them: "Orientation", "Orientation and Shop safety", "A, B and C".
     *
     * @param  list<string>  $names  The names, in order.
     */
    public static function names(array $names): string
    {
        $last = array_pop($names);

        return $names === [] ? (string) $last : implode(', ', $names).' and '.$last;
    }
}
