<?php

declare(strict_types=1);

namespace App\Support\CalendarFeeds;

/**
 * Writes a calendar feed as an iCalendar file (docs/design.md EVT-14, API-23), as RFC 5545 writes one,
 * with the two calendar properties of RFC 7986 that name a feed and say how often to fetch it again.
 *
 * - The object (RFC 5545 section 3.4, 3.6): `VCALENDAR` holding `VERSION:2.0` (3.7.4), the product
 *   (`PRODID`, 3.7.3), `NAME` (RFC 7986 section 5.1) and `REFRESH-INTERVAL` as a duration (RFC 7986
 *   section 5.7, 3.3.6 of RFC 5545), then one `VEVENT` a meeting.
 * - A `VEVENT` (3.6.1): `UID` (3.8.4.7), `DTSTAMP` (3.8.7.2), `DTSTART` (3.8.2.4), `DTEND` (3.8.2.2),
 *   `SUMMARY` (3.8.1.12), `STATUS` as `CONFIRMED` or `CANCELLED` (3.8.1.11), and, where given,
 *   `LOCATION` (3.8.1.7) and `URL` (3.8.4.6).
 * - Each moment is a date and time in UTC, its form with `Z` (3.3.5).
 * - Each text value escapes a backslash, a semicolon and a comma with a backslash and writes a line break
 *   as `\n` (3.3.11); any other control character but a tab is left out, since text may hold none.
 * - Each content line ends in CRLF (3.1), and one longer than 75 octets is folded: a CRLF and one space
 *   are put in before the octet that would pass 75, never inside a character of more than one octet.
 */
final readonly class CalendarFileWriter
{
    /** What made the file (RFC 5545 section 3.7.3). */
    public const string PRODUCT = '-//MakerHome//Calendar feed//EN';

    /** How often a calendar program is asked to fetch the feed again: an hour (RFC 7986 section 5.7). */
    public const string REFRESH_INTERVAL = 'PT1H';

    /** The most octets of one line, its line break left out (RFC 5545 section 3.1). */
    public const int LINE_OCTETS = 75;

    /** How a line ends. */
    private const string LINE_BREAK = "\r\n";

    /** How a moment in UTC is written (RFC 5545 section 3.3.5). */
    private const string MOMENT = 'Ymd\THis\Z';

    /**
     * The whole file.
     *
     * @param  string  $name  What the feed is called in a calendar program.
     * @param  list<CalendarFeedEntry>  $entries  Its meetings, in the order they are written.
     */
    public static function write(string $name, array $entries): string
    {
        $lines = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:'.self::text(self::PRODUCT),
            'NAME:'.self::text($name),
            'REFRESH-INTERVAL;VALUE=DURATION:'.self::REFRESH_INTERVAL,
        ];
        foreach ($entries as $entry) {
            $lines[] = 'BEGIN:VEVENT';
            $lines[] = 'UID:'.self::text($entry->uid);
            $lines[] = 'DTSTAMP:'.self::moment($entry->revisedAt);
            $lines[] = 'DTSTART:'.self::moment($entry->startsAt);
            $lines[] = 'DTEND:'.self::moment($entry->endsAt);
            $lines[] = 'SUMMARY:'.self::text($entry->title);
            $lines[] = 'STATUS:'.($entry->canceled ? 'CANCELLED' : 'CONFIRMED');
            if ($entry->location !== null) {
                $lines[] = 'LOCATION:'.self::text($entry->location);
            }
            if ($entry->url !== null) {
                $lines[] = 'URL:'.self::uri($entry->url);
            }
            $lines[] = 'END:VEVENT';
        }
        $lines[] = 'END:VCALENDAR';

        return implode('', array_map(static fn (string $line): string => self::fold($line).self::LINE_BREAK, $lines));
    }

    /**
     * A text value, escaped (RFC 5545 section 3.3.11).
     *
     * @param  string  $value  The text as people read it, in UTF-8.
     */
    public static function text(string $value): string
    {
        $lines = str_replace(["\r\n", "\r"], "\n", $value);
        $kept = (string) preg_replace('/[\x00-\x08\x0B-\x1F\x7F]/u', '', $lines);

        return str_replace(['\\', ';', ',', "\n"], ['\\\\', '\\;', '\\,', '\\n'], $kept);
    }

    /**
     * A content line folded to lines of at most {@see LINE_OCTETS} octets each, the line break left out,
     * every line after the first beginning with one space, and no character of more than one octet split.
     *
     * @param  string  $line  The whole content line, in UTF-8, with no line break.
     */
    public static function fold(string $line): string
    {
        $folded = '';
        $current = '';
        $limit = self::LINE_OCTETS;
        foreach (mb_str_split($line, 1, 'UTF-8') as $character) {
            if (strlen($current) + strlen($character) > $limit) {
                $folded .= $current.self::LINE_BREAK.' ';
                $current = '';
                // A line after the first begins with a space, which counts among its octets.
                $limit = self::LINE_OCTETS - 1;
            }
            $current .= $character;
        }

        return $folded.$current;
    }

    /**
     * A moment as a date and time in UTC (RFC 5545 section 3.3.5).
     *
     * @param  \DateTimeInterface  $moment  The moment.
     */
    private static function moment(\DateTimeInterface $moment): string
    {
        return \DateTimeImmutable::createFromInterface($moment)->setTimezone(new \DateTimeZone('UTC'))->format(self::MOMENT);
    }

    /**
     * An address as a URI value (RFC 5545 section 3.3.13), which is not escaped and may hold no control character.
     *
     * @param  string  $address  The address.
     */
    private static function uri(string $address): string
    {
        return (string) preg_replace('/[\x00-\x20\x7F]/', '', $address);
    }
}
