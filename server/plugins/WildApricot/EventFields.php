<?php

declare(strict_types=1);

namespace Plugins\WildApricot;

use App\Support\Documents\HtmlToMarkdown;
use App\Support\Imports\ImportFields;

/**
 * An event of the account as the import's fields of an event ({@see ImportFields}), as the vendor
 * documents an event, its registration types and its registrations (MIG-6, MIG-21).
 *
 * The account writes each of an event's moments with an offset that follows daylight time, so a moment
 * that carries its offset is read by it; one marked universal has not been seen from this account, and one
 * that carries none is read in the account's own time zone, which is one fixed offset all year (both
 * confirmed against the account). A day given with no time is the whole of that day in the offset the
 * value itself carries, from its start to the start of the next day. The account's list of events holds
 * past events as well as coming ones and gives no details and no sessions; only an event read by its id,
 * with its registrations asked with their details, gives its description, its tickets and each
 * registration's guests (confirmed). Each class has a host's ticket opened by a code (MIG-21), so a
 * registration type whose availability needs a code is the host's; whether the account opens any other
 * ticket by a code, and whether its seat limit counts the host's seat, are to confirm, and each is read as
 * not. A ticket's code and a registration's form answers, invoice, memo, fee, payment and check-in come
 * with the lists, and none of them is read.
 */
final readonly class EventFields
{
    /** The availability of the host's registration type. */
    private const string HOST_AVAILABILITY = 'CodeRequired';

    /** The availability of a type open to everyone. */
    private const string EVERYONE = 'Everyone';

    /** The availability of a type open to members alone. */
    private const string MEMBERS_ONLY = 'MembersOnly';

    /** The status of a canceled registration. */
    private const string CANCELED = 'Canceled';

    /** The status of a registration on the waiting list. */
    private const string ON_WAITLIST = 'OnWaitlist';

    /** How a moment is given to the import. */
    private const string MOMENT_FORMAT = 'Y-m-d\TH:i:sP';

    /**
     * An event as the account's list gives it: its title, `Name`; its first and last moment, `StartDate`
     * and `EndDate`, an empty `EndDate` giving none; who it is for, `AccessLevel`, `Public` for everyone,
     * `Restricted` for members (a limit to some levels or groups is not given, since an event here has
     * none) and `AdminOnly`, or a level the vendor does not document, for admins alone; its place,
     * `Location` trimmed, not given where empty; each of its `Tags` as a tag; how many are registered,
     * `ConfirmedRegistrationsCount` and `PendingRegistrationsCount` together, for the run's comparison
     * alone (whether they count guests is to confirm, and the confirmed count can differ from the rows of
     * the event's list of registrations, which is held to its own count instead); and how many were
     * checked in, `CheckedInAttendeesNumber`.
     *
     * @param  array<array-key, mixed>  $event  The event.
     * @param  \DateTimeZone  $zone  The account's time zone.
     * @return array<string, string|int|float|bool|null>
     */
    public static function outline(array $event, \DateTimeZone $zone): array
    {
        $fields = [];
        $name = $event['Name'] ?? null;
        if (is_string($name) && trim($name) !== '') {
            $fields[ImportFields::TITLE] = $name;
        }
        $start = self::moment($event['StartDate'] ?? null, $event['StartTimeSpecified'] ?? null, $zone, false);
        if ($start !== null) {
            $fields[ImportFields::STARTS_AT] = $start;
        }
        $end = self::moment($event['EndDate'] ?? null, $event['EndTimeSpecified'] ?? null, $zone, true);
        if ($end !== null) {
            $fields[ImportFields::ENDS_AT] = $end;
        }
        $fields[ImportFields::AUDIENCE] = match ($event['AccessLevel'] ?? null) {
            'Public' => ImportFields::AUDIENCE_EVERYONE,
            'Restricted' => ImportFields::AUDIENCE_MEMBERS,
            default => ImportFields::AUDIENCE_ADMINS,
        };
        $place = $event['Location'] ?? null;
        if (is_string($place) && trim($place) !== '') {
            $fields[ImportFields::PLACE] = trim($place);
        }
        $index = 0;
        foreach (is_array($event['Tags'] ?? null) ? $event['Tags'] : [] as $tag) {
            if (is_string($tag) && trim($tag) !== '') {
                $fields[ImportFields::tagField($index++)] = $tag;
            }
        }
        $confirmed = $event['ConfirmedRegistrationsCount'] ?? null;
        $pending = $event['PendingRegistrationsCount'] ?? null;
        if (is_int($confirmed) || is_int($pending)) {
            $fields[ImportFields::REGISTRATION_COUNT] = (is_int($confirmed) ? $confirmed : 0) + (is_int($pending) ? $pending : 0);
        }
        $checkedIn = $event['CheckedInAttendeesNumber'] ?? null;
        if (is_int($checkedIn)) {
            $fields[ImportFields::CHECKED_IN_COUNT] = $checkedIn;
        }

        return $fields;
    }

    /**
     * An event read by its id, with its registrations: the outline's fields and its description,
     * `Details.DescriptionHtml` as Markdown of the subset a document's text is written in
     * ({@see HtmlToMarkdown}), a picture dropped since an event has no files; its seat limit,
     * `RegistrationsLimit` where it is above zero, otherwise the sum of `MaximumRegistrantsCount` over the
     * enabled registration types that are not the host's where each states one above zero, and otherwise
     * none; its prices from the enabled types that are not the host's, each `BasePrice` in minor units,
     * the nonmember's the lowest of the `Everyone` types and the member's the lowest of the `MembersOnly`
     * types or, where there is none, the nonmember's, since a member may take a ticket open to everyone
     * (the lowest of several tickets of one availability, as a listing shows a price "from" its lowest;
     * `AvailableForMembershipLevels`, a guest price, tax and cancel terms are not read, since the event
     * takes this system's); a `Public` event with no enabled `Everyone` type left is for members, and one
     * with no enabled type but the host's gives no price. Each registration on a host's type that is not
     * canceled gives its contact as a host and no registration. Each other registration gives its id, its
     * contact, whether it is canceled, `Status` `Canceled` as the vendor documents it (the statuses seen
     * from this account were `Free` and `Paid`, so none is read as canceled on a guess, to confirm), and
     * how many guests it brings ({@see guestsOf()}); a guest's own row and one on the waiting list give no
     * registration, and every other status gives one, paid, unpaid or free, since each holds a seat there.
     *
     * @param  array<array-key, mixed>  $event  The event, with its details.
     * @param  list<array<array-key, mixed>>  $registrations  Its registrations, not on its waiting list.
     * @param  \DateTimeZone  $zone  The account's time zone.
     * @return array<string, string|int|float|bool|null>
     */
    public static function full(array $event, array $registrations, \DateTimeZone $zone): array
    {
        $fields = self::outline($event, $zone);
        $details = is_array($event['Details'] ?? null) ? $event['Details'] : [];
        $html = $details['DescriptionHtml'] ?? null;
        $fields[ImportFields::DESCRIPTION] = is_string($html) ? HtmlToMarkdown::of($html) : '';

        $hostTypes = [];
        $tickets = [];
        foreach (is_array($details['RegistrationTypes'] ?? null) ? $details['RegistrationTypes'] : [] as $type) {
            if (! is_array($type)) {
                continue;
            }
            if (($type['Availability'] ?? null) === self::HOST_AVAILABILITY) {
                if (is_int($type['Id'] ?? null)) {
                    $hostTypes[$type['Id']] = true;
                }

                continue;
            }
            if (($type['IsEnabled'] ?? null) === true) {
                $tickets[] = $type;
            }
        }
        $seats = $event['RegistrationsLimit'] ?? null;
        if (is_int($seats) && $seats > 0) {
            $fields[ImportFields::SEAT_LIMIT] = $seats;
        } else {
            $limits = array_map(static fn (array $type): mixed => $type['MaximumRegistrantsCount'] ?? null, $tickets);
            if ($limits !== [] && array_filter($limits, static fn (mixed $limit): bool => ! is_int($limit) || $limit < 1) === []) {
                $fields[ImportFields::SEAT_LIMIT] = array_sum($limits);
            }
        }
        $everyone = self::lowest($tickets, self::EVERYONE);
        $members = self::lowest($tickets, self::MEMBERS_ONLY) ?? $everyone;
        if ($everyone !== null) {
            $fields[ImportFields::NONMEMBER_PRICE] = $everyone;
        }
        if ($members !== null) {
            $fields[ImportFields::MEMBER_PRICE] = $members;
        }
        if ($everyone === null && $fields[ImportFields::AUDIENCE] === ImportFields::AUDIENCE_EVERYONE) {
            $fields[ImportFields::AUDIENCE] = ImportFields::AUDIENCE_MEMBERS;
        }

        $guestRows = [];
        foreach ($registrations as $registration) {
            $parent = is_array($registration['ParentRegistration'] ?? null) ? ($registration['ParentRegistration']['Id'] ?? null) : null;
            if (($registration['IsGuestRegistration'] ?? false) === true && is_int($parent)) {
                $guestRows[$parent] = ($guestRows[$parent] ?? 0) + 1;
            }
        }
        $hosts = [];
        $index = 0;
        foreach ($registrations as $registration) {
            $id = $registration['Id'] ?? null;
            $contact = is_array($registration['Contact'] ?? null) ? ($registration['Contact']['Id'] ?? null) : null;
            $status = $registration['Status'] ?? null;
            if (! is_int($id) || ($registration['IsGuestRegistration'] ?? false) === true || ($registration['OnWaitlist'] ?? false) === true || $status === self::ON_WAITLIST) {
                continue;
            }
            if (isset($hostTypes[$registration['RegistrationTypeId'] ?? null])) {
                if ($status !== self::CANCELED && is_int($contact)) {
                    $hosts[$contact] = true;
                }

                continue;
            }
            $fields[ImportFields::registrationField($index, ImportFields::REGISTRATION_ID)] = (string) $id;
            if (is_int($contact)) {
                $fields[ImportFields::registrationField($index, ImportFields::REGISTRATION_PERSON)] = (string) $contact;
            }
            $fields[ImportFields::registrationField($index, ImportFields::REGISTRATION_CANCELED)] = $status === self::CANCELED;
            $fields[ImportFields::registrationField($index, ImportFields::REGISTRATION_GUESTS)] = self::guestsOf($registration, $guestRows[$id] ?? 0);
            $index++;
        }
        foreach (array_keys($hosts) as $at => $contact) {
            $fields[ImportFields::instructorField($at)] = (string) $contact;
        }

        return $fields;
    }

    /**
     * How many guests a registration brings: the most of the number its guests' summary gives, the number
     * of guests it lists, and the number of guests' own rows of the list that name it, never their sum,
     * since each way counts the same guests. The summary comes only when the list is asked with its
     * details (confirmed against the account).
     *
     * @param  array<array-key, mixed>  $registration  The registration, as the list asked with its details gives it.
     * @param  int  $rows  How many guests' own rows of the list name it.
     */
    private static function guestsOf(array $registration, int $rows): int
    {
        $summary = is_array($registration['GuestRegistrationsSummary'] ?? null) ? $registration['GuestRegistrationsSummary'] : [];
        $number = $summary['NumberOfGuests'] ?? null;
        $listed = $summary['GuestRegistrations'] ?? null;

        return max(is_int($number) && $number > 0 ? $number : 0, is_array($listed) ? count($listed) : 0, $rows);
    }

    /**
     * The lowest base price, in minor units, of the tickets of one availability; null where none states one.
     *
     * @param  list<array<array-key, mixed>>  $tickets  The enabled types that are not the host's.
     * @param  string  $availability  The availability.
     */
    private static function lowest(array $tickets, string $availability): ?int
    {
        $prices = [];
        foreach ($tickets as $ticket) {
            $price = $ticket['BasePrice'] ?? null;
            if (($ticket['Availability'] ?? null) === $availability && (is_int($price) || is_float($price)) && $price >= 0) {
                $prices[] = (int) round($price * FieldMap::MINOR_UNITS);
            }
        }

        return $prices === [] ? null : min($prices);
    }

    /**
     * A moment as the import takes it, from one as the account writes it: a day with no time is the start
     * of that day in the offset the value carries, or in the account's zone where it carries none, or the
     * start of the next day where it ends something.
     *
     * @param  string|int|float|bool|array<array-key, mixed>|null  $value  The value as the account gives it.
     * @param  string|int|float|bool|array<array-key, mixed>|null  $timeSpecified  Whether it gives a time; only false gives none.
     * @param  \DateTimeZone  $zone  The account's time zone.
     * @param  bool  $ends  Whether it is the last moment of something.
     */
    private static function moment(string|int|float|bool|array|null $value, string|int|float|bool|array|null $timeSpecified, \DateTimeZone $zone, bool $ends): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }
        if ($timeSpecified === false) {
            if (preg_match('/^(\d{4}-\d{2}-\d{2})/', $value, $day) !== 1) {
                return null;
            }
            $start = \DateTimeImmutable::createFromFormat('!Y-m-d', $day[1], self::offsetOf($value) ?? $zone);
            if ($start === false || $start->format('Y-m-d') !== $day[1]) {
                return null;
            }

            return ($ends ? $start->modify('+1 day') : $start)->format(self::MOMENT_FORMAT);
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:?\d{2})?$/', $value) !== 1) {
            return null;
        }
        try {
            return (new \DateTimeImmutable($value, $zone))->format(self::MOMENT_FORMAT);
        } catch (\Exception) {
            return null;
        }
    }

    /**
     * The offset a moment as the account writes it carries after its time, as a zone; null where it
     * carries none.
     *
     * @param  string  $value  The value as the account gives it.
     */
    private static function offsetOf(string $value): ?\DateTimeZone
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(?::\d{2}(?:\.\d+)?)?(Z|[+-]\d{2}:?\d{2})$/', $value, $match) !== 1) {
            return null;
        }

        return new \DateTimeZone($match[1] === 'Z' ? '+00:00' : $match[1]);
    }
}
