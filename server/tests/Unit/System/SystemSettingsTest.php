<?php

declare(strict_types=1);

namespace Tests\Unit\System;

use App\Http\Requests\Programs\ProgramFields;
use App\Support\System\SystemSettings;
use PHPUnit\Framework\TestCase;

/**
 * The system part's settings (docs/design.md OPS-9, LOG-4, LOG-5, LOG-6, SLK-8, SEC-31): neutral defaults, each of which its
 * own check passes, and a check that refuses what the setting cannot hold.
 */
final class SystemSettingsTest extends TestCase
{
    public function test_every_default_passes_its_own_check(): void
    {
        $checks = SystemSettings::checks();
        foreach (SystemSettings::declarations() as $declaration) {
            $this->assertArrayHasKey($declaration->name, $checks);
            $this->assertNull($checks[$declaration->name]($declaration->default), $declaration->name);
        }
    }

    public function test_each_check_refuses_what_its_setting_cannot_hold(): void
    {
        $checks = SystemSettings::checks();

        $this->assertNotNull($checks[SystemSettings::ORGANIZATION_NAME]('  '));
        $this->assertNotNull($checks[SystemSettings::ORGANIZATION_TIME_ZONE]('Middle/Nowhere'));
        $this->assertNull($checks[SystemSettings::ORGANIZATION_TIME_ZONE]('America/New_York'));
        $this->assertNotNull($checks[SystemSettings::ORGANIZATION_CURRENCY]('usd'));
        $this->assertNull($checks[SystemSettings::ORGANIZATION_CURRENCY]('EUR'));
        $this->assertNotNull($checks[SystemSettings::STORED_LOG_LEVEL]('notice'));
        $this->assertNotNull($checks[SystemSettings::STORED_LOG_KEEP_DAYS](0));
        foreach (['security@example.org', 'https://example.org/report', ''] as $contact) {
            $this->assertNull($checks[SystemSettings::SECURITY_CONTACT]($contact), $contact);
        }
        foreach (['http://example.org/report', 'ftp://example.org', 'not an address', 'mailto:security@example.org', 'https://example.org/a b'] as $contact) {
            $this->assertNotNull($checks[SystemSettings::SECURITY_CONTACT]($contact), $contact);
        }
    }

    public function test_a_security_contact_is_published_as_an_address(): void
    {
        $this->assertSame('mailto:security@example.org', SystemSettings::contactAddress('security@example.org'));
        $this->assertSame('https://example.org/report', SystemSettings::contactAddress('https://example.org/report'));
        $this->assertNull(SystemSettings::contactAddress(''));
        $this->assertNull(SystemSettings::contactAddress('http://example.org/report'));
    }

    public function test_the_frontend_address_is_a_web_address_with_no_query_and_the_alert_names_a_transport_and_one_line(): void
    {
        $checks = SystemSettings::checks();

        $this->assertNull($checks[SystemSettings::FRONTEND_URL]('https://members.example.org'));
        $this->assertNull($checks[SystemSettings::FRONTEND_URL]('https://example.org/members/'));
        foreach (['members.example.org', 'ftp://example.org', 'https://example.org/?next=1', 'https://someone:secret@example.org', 'https://example.org/a b'] as $refused) {
            $this->assertNotNull($checks[SystemSettings::FRONTEND_URL]($refused), $refused);
        }
        $this->assertNull($checks[SystemSettings::ALERT_TRANSPORT]('h4Tq9ZsLw2RxK7nVb5McJp'));
        $this->assertNotNull($checks[SystemSettings::ALERT_TRANSPORT]('the chat one'));
        $this->assertNull($checks[SystemSettings::ALERT_DESTINATION]('C0SAMPLE'));
        $this->assertNotNull($checks[SystemSettings::ALERT_DESTINATION]("two\nlines"));
    }

    public function test_a_headline_and_the_line_under_it_are_one_line_of_their_length_or_empty(): void
    {
        $checks = SystemSettings::checks();
        $lengths = [SystemSettings::ORGANIZATION_HEADLINE => SystemSettings::HEADLINE_MAX_LENGTH, SystemSettings::ORGANIZATION_INTRODUCTION => SystemSettings::INTRODUCTION_MAX_LENGTH];
        $this->assertSame(120, SystemSettings::HEADLINE_MAX_LENGTH);
        $this->assertSame(240, SystemSettings::INTRODUCTION_MAX_LENGTH);

        foreach ($lengths as $name => $most) {
            $check = $checks[$name];
            $this->assertNull($check(''), $name);
            $this->assertNull($check(str_repeat('é', $most)), $name.': its length is counted in characters.');
            $tooLong = $check(str_repeat('a', $most + 1));
            $this->assertNotNull($tooLong, $name);
            $this->assertStringContainsString('at most '.$most.' characters', $tooLong);
            foreach (["two\nlines", "two\r\nlines", "two\rlines", "two\u{2028}lines", "two\u{85}lines"] as $lines) {
                $refused = $check($lines);
                $this->assertNotNull($refused, $name.': '.json_encode($lines));
                $this->assertStringContainsString('one line', $refused);
            }
            $this->assertNotNull($check("\xff\xfe"), $name.': text that is not UTF-8 is no line.');
            $this->assertNotNull($check(7), $name);
        }
    }

    public function test_the_reasons_to_join_are_plain_lines_of_their_length_or_empty(): void
    {
        $check = SystemSettings::checks()[SystemSettings::ORGANIZATION_REASONS_TO_JOIN];

        $this->assertNull($check(''));
        $this->assertNull($check("Tools for members.\n\nClasses every week."));
        $this->assertNull($check(str_repeat('é', SystemSettings::REASONS_TO_JOIN_MAX_LENGTH)), 'Its length is counted in characters.');
        foreach ([str_repeat('a', SystemSettings::REASONS_TO_JOIN_MAX_LENGTH + 1), "two\r\nlines", "a\u{0}b", "\xff\xfe", 7] as $refused) {
            $this->assertNotNull($check($refused), json_encode($refused) ?: 'not UTF-8');
        }
    }

    public function test_the_text_about_teaching_is_markdown_as_a_description_is_or_empty(): void
    {
        $check = SystemSettings::checks()[SystemSettings::ORGANIZATION_ABOUT_TEACHING];

        $this->assertNull($check(''));
        $this->assertNull($check("## How it works\n\n- Say which class.\n- **Teach** it, with a\ttab."));
        $this->assertNull($check(str_repeat('é', ProgramFields::DESCRIPTION_MAX)), 'Its length is a description\'s, counted in characters.');
        foreach ([str_repeat('a', ProgramFields::DESCRIPTION_MAX + 1), "two\r\nlines", "a\u{0}b", "a\u{202E}b", "\xff\xfe", 7] as $refused) {
            $this->assertNotNull($check($refused), json_encode($refused) ?: 'not UTF-8');
        }
    }

    public function test_the_alert_repeat_window_is_held_between_a_minute_and_a_day(): void
    {
        $check = SystemSettings::checks()[SystemSettings::ALERT_REPEAT_SECONDS];

        $this->assertNull($check(SystemSettings::LEAST_ALERT_REPEAT_SECONDS));
        $this->assertNull($check(SystemSettings::MOST_ALERT_REPEAT_SECONDS));
        $this->assertNotNull($check(SystemSettings::LEAST_ALERT_REPEAT_SECONDS - 1));
        $this->assertNotNull($check(SystemSettings::MOST_ALERT_REPEAT_SECONDS + 1), 'A slip of a digit cannot silence repeats for good.');
        $this->assertSame(86400, SystemSettings::MOST_ALERT_REPEAT_SECONDS);
    }

    public function test_a_postal_address_is_a_few_lines_with_no_blank_one(): void
    {
        $check = SystemSettings::checks()[SystemSettings::ORGANIZATION_POSTAL_ADDRESS];

        $this->assertNull($check(''));
        $this->assertNull($check("12 Sample Street\nSample Town"));
        $this->assertNotNull($check("12 Sample Street\n\nSample Town"), 'No blank line.');
        $this->assertNotNull($check("12 Sample Street\r\nSample Town"), 'Lines end with a line feed alone.');
        $this->assertNotNull($check(implode("\n", array_fill(0, SystemSettings::POSTAL_ADDRESS_MOST_LINES + 1, 'Line'))));
        $this->assertNotNull($check(str_repeat('a', SystemSettings::POSTAL_ADDRESS_MAX_LENGTH + 1)));
        $this->assertNotNull($check(5));
    }
}
