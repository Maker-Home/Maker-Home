<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Calendar;

use App\ApiClient\AdminMessageSentAs;
use App\ApiClient\Organization;
use App\ApiClient\OrganizationSessionTerms;
use App\ApiClient\WaitlistMode;
use App\Support\Calendar\CalendarHeadline;
use PHPUnit\Framework\TestCase;

/**
 * The calendar's headline and line are the organization's own words, or its name and the system's own line where
 * neither is set.
 */
final class CalendarHeadlineTest extends TestCase
{
    /**
     * The organization as readOrganization answers it, with its two sentences.
     *
     * @param  string  $headline  Its headline.
     * @param  string  $introduction  The line under it.
     */
    private static function organization(string $headline, string $introduction): Organization
    {
        return new Organization('"r8e475d73c182428158f3ca09bf020f83"', 'Sample organization', 'UTC', 'USD', null, $headline, $introduction, null, null, null, [], [], [0, 16, 18], WaitlistMode::Everyone, 'https://server.example.org/api/v1/calendarFeed', false, false, false, 28800, true, true, 'The admins', AdminMessageSentAs::Organization, 60, new OrganizationSessionTerms(0, false, 24, 100, false, true, null), null, null, null, null);
    }

    public function test_the_organizations_own_words_are_the_headline_and_the_line(): void
    {
        $block = CalendarHeadline::of(self::organization('A sample headline.', 'A sample line.'), 'Sample organization');

        $this->assertSame('A sample headline.', $block->headline);
        $this->assertSame('A sample line.', $block->line);
    }

    public function test_with_neither_set_the_name_is_the_headline_and_the_line_is_the_systems_own(): void
    {
        foreach ([self::organization('', '  '), null] as $organization) {
            $block = CalendarHeadline::of($organization, 'Sample organization');

            $this->assertSame('Sample organization', $block->headline);
            $this->assertSame('Classes and events, and the way in for members.', $block->line);
        }
    }
}
