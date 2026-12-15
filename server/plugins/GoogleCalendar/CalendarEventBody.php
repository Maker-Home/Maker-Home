<?php

declare(strict_types=1);

namespace Plugins\GoogleCalendar;

use App\Contracts\Capabilities\SessionListingDate;
use App\Contracts\Capabilities\SessionListingRequest;
use App\Enums\Sessions\SessionRegistration;

/**
 * What one Google Calendar event says for one date of a listing, as the Event resource of Google's
 * reference documents it. A Google event has one start and one end, so a listing is one event for each of
 * its dates, one an event of the member system, each under an id made from the listing's id and the date's
 * place in time order.
 *
 * The event carries the title as written, the place's words where there are any, the date's start and
 * end in UTC, the text as HTML with every character shown as written (Google's description can contain
 * HTML) and a last line that says how a person comes with the link to the event's page, and private
 * properties that name the listing and the date, by which the plugin finds the listing's events again.
 * No attendee, reminder, attachment or visibility is sent: the picture is not carried, since an
 * attachment of Google's is a file in Google Drive.
 */
final readonly class CalendarEventBody
{
    /** The private property that names the listing an event is of. */
    public const string LISTING_PROPERTY = 'memberSystemListing';

    /** The private property that names which date of the listing an event is, by its place in time order. */
    public const string DATE_PROPERTY = 'memberSystemDate';

    /** The most dates a listing posted to the calendar has. */
    public const int MOST_DATES = 100;

    /** What the plugin's id for a listing looks like: 32 hexadecimal characters, within Google's base32hex. */
    public const string LISTING_ID = '/^[0-9a-f]{32}$/';

    /**
     * The plugin's id for a listing, from the idempotency key of its post: the first 32 characters of the
     * key's SHA-256 in hexadecimal, so that a post asked again makes the same ids.
     *
     * @param  string  $idempotencyKey  The post's idempotency key.
     */
    public static function listingId(string $idempotencyKey): string
    {
        return substr(hash('sha256', $idempotencyKey), 0, 32);
    }

    /**
     * The id of the event of one date of a listing: the listing's id and the date's index in three
     * digits.
     *
     * @param  string  $listingId  The plugin's id for the listing.
     * @param  int  $index  The date's index in time order, from nought.
     */
    public static function eventId(string $listingId, int $index): string
    {
        return $listingId.sprintf('%03d', $index);
    }

    /**
     * The index of the date an event of a listing is, from the event's id; null for an id that is not of
     * that listing's form.
     *
     * @param  string  $listingId  The plugin's id for the listing.
     * @param  string  $eventId  The event's id.
     */
    public static function indexOf(string $listingId, string $eventId): ?int
    {
        return preg_match('/^'.preg_quote($listingId, '/').'([0-9]{3})$/', $eventId, $match) === 1 ? (int) $match[1] : null;
    }

    /**
     * The event of one date.
     *
     * @param  string  $listingId  The plugin's id for the listing.
     * @param  int  $index  The date's index in time order, from nought.
     * @param  SessionListingRequest  $listing  What the listing says.
     * @return array<string, mixed>
     */
    public static function of(string $listingId, int $index, SessionListingRequest $listing): array
    {
        $date = $listing->dates[$index];

        $event = [
            'id' => self::eventId($listingId, $index),
            'summary' => $listing->title,
        ];
        if (trim($listing->location) !== '') {
            $event['location'] = $listing->location;
        }

        return [
            ...$event,
            'description' => self::description($listing),
            'start' => ['dateTime' => self::time($date, true)],
            'end' => ['dateTime' => self::time($date, false)],
            'status' => 'confirmed',
            'extendedProperties' => ['private' => [self::LISTING_PROPERTY => $listingId, self::DATE_PROPERTY => (string) $index]],
        ];
    }

    /**
     * The description: the text as HTML, each line break a `<br>`, then a line that says how a person comes,
     * with the link.
     *
     * @param  SessionListingRequest  $listing  What the listing says.
     */
    public static function description(SessionListingRequest $listing): string
    {
        $how = match ($listing->registration) {
            SessionRegistration::Here => 'Register and pay: ',
            SessionRegistration::None => 'Free, no registration needed. Details: ',
        };
        $text = implode('<br>', array_map(self::escaped(...), preg_split('/\r\n|\r|\n/', $listing->text) ?: [$listing->text]));
        $link = self::escaped($listing->url);

        return (trim($listing->text) === '' ? '' : $text.'<br><br>').self::escaped($how).'<a href="'.$link.'">'.$link.'</a>';
    }

    /**
     * A time of a date in RFC 3339, in UTC.
     *
     * @param  SessionListingDate  $date  The date.
     * @param  bool  $start  Its start, or else its end.
     */
    private static function time(SessionListingDate $date, bool $start): string
    {
        return ($start ? $date->startsAt : $date->endsAt)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }

    /**
     * Text with every character of HTML's markup escaped, so it shows as written.
     *
     * @param  string  $text  The text.
     */
    private static function escaped(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
}
