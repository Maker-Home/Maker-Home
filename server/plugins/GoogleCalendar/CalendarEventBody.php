<?php

declare(strict_types=1);

namespace Plugins\GoogleCalendar;

use App\Contracts\Capabilities\EventListingMeeting;
use App\Contracts\Capabilities\EventListingRequest;
use App\Enums\Events\EventRegistration;

/**
 * What one Google Calendar event says for one meeting of a listing, as the Event resource of Google's
 * reference documents it. A Google event has one start and one end, so a listing is one event for each of
 * its meetings, each under an id made from the listing's id and the meeting's place in time order.
 *
 * The event carries the title as written, the place's words where there are any, the meeting's start and
 * end in UTC, the text as HTML with every character shown as written (Google's description can contain
 * HTML) and a last line that says how a person comes with the link to the event's page, and private
 * properties that name the listing and the meeting, by which the plugin finds the listing's events again.
 * No attendee, reminder, attachment or visibility is sent: the picture is not carried, since an
 * attachment of Google's is a file in Google Drive.
 */
final readonly class CalendarEventBody
{
    /** The private property that names the listing an event is of. */
    public const string LISTING_PROPERTY = 'memberSystemListing';

    /** The private property that names which meeting of the listing an event is, by its place in time order. */
    public const string MEETING_PROPERTY = 'memberSystemMeeting';

    /** The most meetings a listing posted to the calendar has. */
    public const int MOST_MEETINGS = 100;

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
     * The id of the event of one meeting of a listing: the listing's id and the meeting's index in three
     * digits.
     *
     * @param  string  $listingId  The plugin's id for the listing.
     * @param  int  $index  The meeting's index in time order, from nought.
     */
    public static function eventId(string $listingId, int $index): string
    {
        return $listingId.sprintf('%03d', $index);
    }

    /**
     * The index of the meeting an event of a listing is, from the event's id; null for an id that is not of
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
     * The event of one meeting.
     *
     * @param  string  $listingId  The plugin's id for the listing.
     * @param  int  $index  The meeting's index in time order, from nought.
     * @param  EventListingRequest  $listing  What the listing says.
     * @return array<string, mixed>
     */
    public static function of(string $listingId, int $index, EventListingRequest $listing): array
    {
        $meeting = $listing->meetings[$index];

        $event = [
            'id' => self::eventId($listingId, $index),
            'summary' => $listing->title,
        ];
        if (trim($listing->place) !== '') {
            $event['location'] = $listing->place;
        }

        return [
            ...$event,
            'description' => self::description($listing),
            'start' => ['dateTime' => self::time($meeting, true)],
            'end' => ['dateTime' => self::time($meeting, false)],
            'status' => 'confirmed',
            'extendedProperties' => ['private' => [self::LISTING_PROPERTY => $listingId, self::MEETING_PROPERTY => (string) $index]],
        ];
    }

    /**
     * The description: the text as HTML, each line break a `<br>`, then a line that says how a person comes,
     * with the link.
     *
     * @param  EventListingRequest  $listing  What the listing says.
     */
    public static function description(EventListingRequest $listing): string
    {
        $how = match ($listing->registration) {
            EventRegistration::Here => 'Register and pay: ',
            EventRegistration::None => 'Free, no registration needed. Details: ',
            EventRegistration::Elsewhere => 'Details: ',
        };
        $text = implode('<br>', array_map(self::escaped(...), preg_split('/\r\n|\r|\n/', $listing->text) ?: [$listing->text]));
        $link = self::escaped($listing->link);

        return (trim($listing->text) === '' ? '' : $text.'<br><br>').self::escaped($how).'<a href="'.$link.'">'.$link.'</a>';
    }

    /**
     * A time of a meeting in RFC 3339, in UTC.
     *
     * @param  EventListingMeeting  $meeting  The meeting.
     * @param  bool  $start  Its start, or else its end.
     */
    private static function time(EventListingMeeting $meeting, bool $start): string
    {
        return ($start ? $meeting->startsAt : $meeting->endsAt)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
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
