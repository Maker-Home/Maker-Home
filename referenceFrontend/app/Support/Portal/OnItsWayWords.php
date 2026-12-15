<?php

declare(strict_types=1);

namespace App\Support\Portal;

use App\ApiClient\LinkedRegistration;
use App\ApiClient\RefusalErrorLinked;
use App\ApiClient\RegistrationCancellation;
use App\ApiClient\RegistrationLink;
use App\ApiClient\RegistrationRestsOn;
use App\Support\Admin\MoneyAmount;

/**
 * What a person's own registration says of a certification on its way (docs/design.md CERT-5, EVT-7):
 * "Needs Wood Shop Safety. Your seat in Intro to the Wood Shop on Tuesday, March 3 gives it." for each
 * certification it rests on; "Your registration for Router Table on Saturday, March 14 depends on this
 * one." for the later registrations that rest on it; and, before a cancel that takes its linked
 * registrations with it, the warning ("Canceling this one also cancels your seat in Wood Shop Safety on
 * Tuesday, March 3, which this class needs, and your registration for Lathe on Monday, March 16."), its
 * button ("Cancel both", "Cancel all 3") and what the page says once they are canceled, with what each
 * gave back. To an admin, of another person's registration, the lines are said in the third person:
 * "Needs Wood Shop Safety, from a seat in Intro to the Wood Shop on Tuesday, March 3.", "The
 * registration for Router Table on Saturday, March 14 depends on this one." and "Canceling this one also
 * cancels their registration for Router Table on Saturday, March 14." A linked registration is named by
 * its session's title and its first day, as the server answers it.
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
            $seat = $resting->registration->session->name.' on '.self::day($resting->registration->endsOn);
            $lines[] = $own
                ? 'Needs '.$resting->certification->name.'. Your seat in '.$seat.' gives it.'
                : 'Needs '.$resting->certification->name.', from a seat in '.$seat.'.';
        }

        return $lines;
    }

    /**
     * The linked registrations, each as its id, its title, its first day and how it is linked, from the
     * read of a registration or from the refusal of a cancel.
     *
     * @param  list<LinkedRegistration|RefusalErrorLinked>  $linked  The linked registrations, as the server names them.
     * @return list<array{id: string, title: string, day: string, link: string}>
     */
    public static function named(array $linked): array
    {
        return array_map(static fn (LinkedRegistration|RefusalErrorLinked $one): array => [
            'id' => $one->id,
            'title' => $one instanceof LinkedRegistration ? $one->session->name : $one->sessionTitle,
            'day' => $one->startsOn,
            'link' => $one->link instanceof RegistrationLink ? $one->link->value : $one->link,
        ], $linked);
    }

    /**
     * The line that names the later registrations that depend on this one; null where none does.
     *
     * @param  list<array{id: string, title: string, day: string, link: string}>  $linked  The linked registrations ({@see named()}).
     * @param  bool  $own  Whether it is said to the registration's person; false says it to an admin.
     */
    public static function dependents(array $linked, bool $own = true): ?string
    {
        $later = self::later($linked);
        if ($later === []) {
            return null;
        }

        return ($own ? 'Your' : 'The').(count($later) === 1
            ? ' registration for '.self::listed($later).' depends on this one.'
            : ' registrations for '.self::listed($later).' depend on this one.');
    }

    /**
     * What the box that confirms a cancel says before its button, where linked registrations are canceled
     * with it: the earlier seats this class needs first, then the later registrations that need it.
     *
     * @param  non-empty-list<array{id: string, title: string, day: string, link: string}>  $linked  The linked registrations.
     * @param  bool  $own  Whether it is said to the registration's person; false says it to an admin.
     */
    public static function warning(array $linked, bool $own = true): string
    {
        $whose = $own ? 'your' : 'their';
        $earlier = array_values(array_filter($linked, static fn (array $one): bool => $one['link'] === RegistrationLink::ThisRestsOn->value));
        $later = self::later($linked);
        $parts = [];
        if ($earlier !== []) {
            $parts[] = $whose.' '.(count($earlier) === 1 ? 'seat' : 'seats').' in '.self::listed($earlier).', which this class needs'.($later === [] ? '' : ',');
        }
        if ($later !== []) {
            $parts[] = $whose.' '.(count($later) === 1 ? 'registration' : 'registrations').' for '.self::listed($later);
        }

        return 'Canceling this one also cancels '.implode(' and ', $parts).'.';
    }

    /**
     * What the box says of the money of the linked registrations, which the read does not give before the
     * press: each is refunded by its own class's terms.
     */
    public static function eachRefunded(): string
    {
        return 'Each is refunded by its own class\'s terms.';
    }

    /**
     * What the button of that box says: "Cancel both", or "Cancel all 3".
     *
     * @param  non-empty-list<array{id: string, title: string, day: string, link: string}>  $linked  The linked registrations.
     */
    public static function button(array $linked): string
    {
        return count($linked) === 1 ? 'Cancel both' : 'Cancel all '.(count($linked) + 1);
    }

    /**
     * What the page says once the linked registrations were canceled with this one, each with what the
     * server answered it gave back; empty where none were.
     *
     * @param  list<array{id: string, title: string, day: string, link: string}>  $linked  The linked registrations, as the page named them before the press.
     * @param  RegistrationCancellation  $canceled  The server's answer, which names each canceled with what it gave back.
     * @param  bool  $own  Whether it is said to the registration's person; false says it to an admin.
     * @return list<string>
     */
    public static function canceledToo(array $linked, RegistrationCancellation $canceled, bool $own = true): array
    {
        $answered = [];
        foreach ($canceled->canceled ?? [] as $one) {
            $answered[$one->registrationId] = $one;
        }
        $whose = $own ? 'Your' : 'Their';
        $lines = [];
        foreach ($linked as $one) {
            if (! isset($answered[$one['id']])) {
                continue;
            }
            $line = $whose.($one['link'] === RegistrationLink::ThisRestsOn->value ? ' seat in ' : ' registration for ').$one['title'].' on '.self::day($one['day']).' is canceled too.';
            $back = $answered[$one['id']]->givenBack;
            if ($back !== null && $back->amount > 0) {
                $line .= ' '.MoneyAmount::shown($back->amount, $back->currency).($own ? ' is being refunded to the payment method you used.' : ' is refunded to the payment method used.');
            }
            $credit = $answered[$one['id']]->heldAsCredit;
            if ($credit !== null && $credit->amount > 0) {
                $line .= ' '.MoneyAmount::shown($credit->amount, $credit->currency).($own ? ' was added to your credit.' : ' was added to their credit.');
            }
            $lines[] = $line;
        }

        return $lines;
    }

    /**
     * Of the linked registrations, those that rest on this one: the later classes.
     *
     * @param  list<array{id: string, title: string, day: string, link: string}>  $linked  The linked registrations.
     * @return list<array{id: string, title: string, day: string, link: string}>
     */
    private static function later(array $linked): array
    {
        return array_values(array_filter($linked, static fn (array $one): bool => $one['link'] === RegistrationLink::RestsOnThis->value));
    }

    /**
     * The registrations named one after the other: "Router Table on Saturday, March 14 and Lathe on
     * Monday, March 16".
     *
     * @param  list<array{id: string, title: string, day: string, link: string}>  $later  The registrations.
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
