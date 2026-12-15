<?php

declare(strict_types=1);

namespace Tests\Unit\CalendarFeeds;

use App\Support\CalendarFeeds\CalendarFeedEntry;
use App\Support\CalendarFeeds\CalendarFileWriter;
use Database\Fixtures\Samples\CertificationSamples;
use PHPUnit\Framework\TestCase;

/**
 * A calendar feed written as RFC 5545 writes an iCalendar file (docs/design.md EVT-14, API-23): the object
 * with its version, product, name and refresh interval (RFC 7986); one `VEVENT` a session with its id, stamp,
 * times in UTC, title and status, and its place and link where given; every line ending in CRLF and folded
 * at 75 octets with a leading space, never inside a character; and text escaped, a backslash, a semicolon,
 * a comma and a line break each as the standard writes it, with any other control character left out.
 */
final class CalendarFileWriterTest extends TestCase
{
    public function test_the_file_holds_the_object_and_one_vevent_an_event_in_utc(): void
    {
        $starts = (new \DateTimeImmutable('now', new \DateTimeZone('America/New_York')))->setTime(18, 30);
        $utc = static fn (string $change): string => $starts->modify($change)->setTimezone(new \DateTimeZone('UTC'))->format('Ymd\THis\Z');
        $file = CalendarFileWriter::write('Sample feed', [
            new CalendarFeedEntry('sampleSessionId', 'Open night', $starts, $starts->modify('+2 hours'), false, $starts->modify('-1 day'), 'Area one', 'https://frontend.example.org/sessions/sampleSessionId'),
            new CalendarFeedEntry('otherSessionId', 'Open night', $starts->modify('+7 days'), $starts->modify('+7 days 2 hours'), true, $starts->modify('-1 day')),
        ]);

        $this->assertSame(implode("\r\n", [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//MakerHome//Calendar feed//EN',
            'NAME:Sample feed',
            'REFRESH-INTERVAL;VALUE=DURATION:PT1H',
            'BEGIN:VEVENT',
            'UID:sampleSessionId',
            'DTSTAMP:'.$utc('-1 day'),
            'DTSTART:'.$utc('+0 days'),
            'DTEND:'.$utc('+2 hours'),
            'SUMMARY:Open night',
            'STATUS:CONFIRMED',
            'LOCATION:Area one',
            'URL:https://frontend.example.org/sessions/sampleSessionId',
            'END:VEVENT',
            'BEGIN:VEVENT',
            'UID:otherSessionId',
            'DTSTAMP:'.$utc('-1 day'),
            'DTSTART:'.$utc('+7 days'),
            'DTEND:'.$utc('+7 days 2 hours'),
            'SUMMARY:Open night',
            'STATUS:CANCELLED',
            'END:VEVENT',
            'END:VCALENDAR',
        ])."\r\n", $file);
    }

    public function test_text_escapes_a_backslash_a_semicolon_a_comma_and_a_line_break_and_drops_other_control_characters(): void
    {
        $this->assertSame('Wood\\, metal\; and \\\\ glass\\nSecond line\\nThird\\nFourth', CalendarFileWriter::text("Wood, metal; and \\ glass\r\nSecond line\nThird\rFourth"));
        $this->assertSame("Tab\tkept, bell gone", str_replace('\\,', ',', CalendarFileWriter::text("Tab\tkept, bell\x07 gone")));
        $this->assertSame('Café: 10:00 "sharp"', CalendarFileWriter::text('Café: 10:00 "sharp"'), 'A colon, a quote and a character of more than one octet are written as they are.');
    }

    public function test_a_line_longer_than_75_octets_is_folded_with_a_space_and_never_inside_a_character(): void
    {
        $line = 'SUMMARY:'.str_repeat('a', 200);
        $folded = CalendarFileWriter::fold($line);
        $physical = explode("\r\n", $folded);

        $this->assertSame(75, strlen($physical[0]));
        foreach (array_slice($physical, 1) as $continued) {
            $this->assertSame(' ', $continued[0]);
            $this->assertLessThanOrEqual(75, strlen($continued));
        }
        $this->assertSame($line, str_replace("\r\n ", '', $folded), 'Unfolding gives the line back.');
        $this->assertSame('SUMMARY:short', CalendarFileWriter::fold('SUMMARY:short'));

        $wide = 'SUMMARY:'.str_repeat('é', 100);
        $wideFolded = CalendarFileWriter::fold($wide);
        foreach (explode("\r\n", $wideFolded) as $part) {
            $this->assertLessThanOrEqual(75, strlen($part));
            $this->assertTrue(mb_check_encoding($part, 'UTF-8'), 'No line splits a character.');
        }
        $this->assertSame($wide, str_replace("\r\n ", '', $wideFolded));
    }

    public function test_every_line_of_a_long_title_ends_in_crlf_within_75_octets(): void
    {
        $starts = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $title = str_repeat(CertificationSamples::CERTIFICATIONS['laserCutter'][0].', safety; and basics ', 6);

        $file = CalendarFileWriter::write('Sample feed', [new CalendarFeedEntry('sampleSessionId', $title, $starts, $starts->modify('+1 hour'), false, $starts)]);

        $this->assertStringEndsWith("END:VCALENDAR\r\n", $file);
        $this->assertSame(0, preg_match('/(?<!\r)\n/', $file), 'Every line break is CRLF.');
        foreach (explode("\r\n", rtrim($file, "\r\n")) as $line) {
            $this->assertLessThanOrEqual(75, strlen($line));
        }
        $this->assertStringContainsString('SUMMARY:'.CalendarFileWriter::text($title), str_replace("\r\n ", '', $file));
    }
}
