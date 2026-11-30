<?php

declare(strict_types=1);

namespace App\Support\Portal;

use App\ApiClient\HeldUpRegistration;
use App\ApiClient\RefusalErrorHeldUp;
use App\ApiClient\RegistrationRestsOn;

/**
 * What a person's own registration says of a certification on its way (docs/design.md CERT-5, EVT-7):
 * "Needs Wood Shop Safety. Your seat in Intro to the Wood Shop on Tuesday, March 3 gives it." for each
 * certification it rests on; "Your registration for Router Table on Saturday, March 14 depends on this
 * one." for the later registrations that rest on it; and, before a cancel that takes those with it, the
 * warning, its button ("Cancel both", "Cancel all 3") and what the page says once they are canceled.
 * To an admin, of another person's registration, the two lines are said in the third person: "Needs Wood
 * Shop Safety, from a seat in Intro to the Wood Shop on Tuesday, March 3." and "The registration for
 * Router Table on Saturday, March 14 depends on this one." A later registration is named by its event's
 * title and its first day, as the server answers it.
 */
final class OnItsWayWords
{
    /** How a day is said: "Tuesday, March 3". */
    private const string DAY = 'l, F j';

    /**
     * One line for each certification the registration rests on; none where it rests on nothing.
     *
     * @param  list<RegistrationRestsOn>  $restsOn  What the registration rests on, as the server answers it.
     * @param  bool  $own  Whether it is said to the registration's person; false says it to an admin.
     * @return list<string>
     */
    public static function restsOn(array $restsOn, bool $own = true): array
    {
        $lines = [];
        foreach ($restsOn as $resting) {
            $seat = $resting->registration->event->name.' on '.self::day($resting->registration->endsOn);
            $lines[] = $own
                ? 'Needs '.$resting->certification->name.'. Your seat in '.$seat.' gives it.'
                : 'Needs '.$resting->certification->name.', from a seat in '.$seat.'.';
        }

        return $lines;
    }

    /**
     * The later registrations, each as its title and its first day, from the read of a registration or
     * from the refusal of a cancel.
     *
     * @param  list<HeldUpRegistration|RefusalErrorHeldUp>  $later  The later registrations, as the server names them.
     * @return list<array{title: string, day: string}>
     */
    public static function named(array $later): array
    {
        return array_map(static fn (HeldUpRegistration|RefusalErrorHeldUp $one): array => ['title' => $one instanceof HeldUpRegistration ? $one->event->name : $one->eventTitle, 'day' => $one->startsOn], $later);
    }

    /**
     * The line that names the later registrations that depend on this one; null where none does.
     *
     * @param  list<array{title: string, day: string}>  $later  The later registrations ({@see named()}).
     * @param  bool  $own  Whether it is said to the registration's person; false says it to an admin.
     */
    public static function heldUp(array $later, bool $own = true): ?string
    {
        if ($later === []) {
            return null;
        }

        return ($own ? 'Your' : 'The').(count($later) === 1
            ? ' registration for '.self::listed($later).' depends on this one.'
            : ' registrations for '.self::listed($later).' depend on this one.');
    }

    /**
     * What the box that confirms a cancel says before its button, where later registrations are canceled
     * with it.
     *
     * @param  list<array{title: string, day: string}>  $later  The later registrations, not empty.
     */
    public static function warning(array $later): string
    {
        return 'Canceling this one also cancels your '.(count($later) === 1 ? 'registration' : 'registrations').' for '.self::listed($later).'.';
    }

    /**
     * What the button of that box says: "Cancel both", or "Cancel all 3".
     *
     * @param  list<array{title: string, day: string}>  $later  The later registrations, not empty.
     */
    public static function button(array $later): string
    {
        return count($later) === 1 ? 'Cancel both' : 'Cancel all '.(count($later) + 1);
    }

    /**
     * What the page says once the later registrations were canceled with this one; null where none were.
     *
     * @param  list<array{title: string, day: string}>  $later  The later registrations canceled.
     */
    public static function canceledToo(array $later): ?string
    {
        if ($later === []) {
            return null;
        }

        return count($later) === 1
            ? 'Your registration for '.self::listed($later).' is canceled too.'
            : 'Your registrations for '.self::listed($later).' are canceled too.';
    }

    /**
     * The registrations named one after the other: "Router Table on Saturday, March 14 and Lathe on
     * Monday, March 16".
     *
     * @param  list<array{title: string, day: string}>  $later  The registrations.
     */
    private static function listed(array $later): string
    {
        $named = array_map(static fn (array $one): string => $one['title'].' on '.self::day($one['day']), $later);
        $last = array_pop($named);

        return $named === [] ? (string) $last : implode(', ', $named).' and '.$last;
    }

    /**
     * A day the server sends as `Y-m-d`, as a line says it: "Tuesday, March 3". A day this frontend cannot
     * read is said as it came.
     *
     * @param  string  $day  The day.
     */
    public static function day(string $day): string
    {
        $read = \DateTimeImmutable::createFromFormat('!Y-m-d', $day);

        return $read === false ? $day : $read->format(self::DAY);
    }
}
