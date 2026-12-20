<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Addresses;

use App\ApiClient\Organization;
use App\ApiClient\Session;
use App\Support\Addresses\EventMarkup;
use PHPUnit\Framework\TestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;

/**
 * A session's Event markup (docs/design.md POR-24), as Google's guidance for events lists its properties: a
 * session open to everyone is scheduled, a canceled one keeps its start and says so, a full one is sold out,
 * a session elsewhere with words alone is placed by them, and a session for members has none.
 */
final class EventMarkupTest extends TestCase
{
    /** The session's canonical address. */
    private const string URL = 'https://frontend.example.org/sessions/abcdefgh/sample-program-2030-01-15';

    /** The frontend's home. */
    private const string HOME = 'https://frontend.example.org/';

    public function test_a_session_open_to_everyone_is_a_scheduled_event_at_the_organizations_address_with_its_offer(): void
    {
        $markup = self::markupOf([]);

        $this->assertSame([
            '@context' => 'https://schema.org',
            '@type' => 'Event',
            'name' => 'Sample class',
            'startDate' => '2030-01-15T18:00:00+00:00',
            'endDate' => '2030-01-15T20:00:00+00:00',
            'eventStatus' => 'https://schema.org/EventScheduled',
            'eventAttendanceMode' => 'https://schema.org/OfflineEventAttendanceMode',
            'location' => ['@type' => 'Place', 'name' => 'Sample organization', 'address' => ['@type' => 'PostalAddress', 'streetAddress' => '1 Sample Street, Sample City, FL 33601']],
            'description' => 'A sample description.',
            'offers' => ['@type' => 'Offer', 'price' => '35.00', 'priceCurrency' => 'USD', 'url' => self::URL, 'availability' => 'https://schema.org/InStock'],
            'organizer' => ['@type' => 'Organization', 'name' => 'Sample organization', 'url' => self::HOME],
        ], $markup);
    }

    public function test_a_canceled_session_keeps_its_start_and_says_it_is_canceled(): void
    {
        $markup = self::markupOf(['cancellation' => ['canceledAt' => A::MOMENT, 'reason' => 'The instructor is away.']]);

        $this->assertSame('https://schema.org/EventCancelled', $markup['eventStatus'] ?? null);
        $this->assertSame('2030-01-15T18:00:00+00:00', $markup['startDate'] ?? null);
    }

    public function test_a_full_session_is_sold_out(): void
    {
        $markup = self::markupOf(['seats' => ['limit' => 8, 'left' => 0, 'status' => 'full', 'waitlistOpen' => true, 'reservedForWaitlistUntil' => null]]);

        $this->assertSame('https://schema.org/SoldOut', $markup['offers']['availability'] ?? null);
    }

    public function test_a_session_elsewhere_with_words_and_no_structured_address_is_placed_by_its_words(): void
    {
        $markup = self::markupOf(['place' => ['type' => 'elsewhere', 'area' => null, 'address' => null, 'words' => 'The park, 1 Green Lane, Sample City']]);

        $this->assertSame(['@type' => 'Place', 'name' => 'The park, 1 Green Lane, Sample City', 'address' => ['@type' => 'PostalAddress', 'streetAddress' => 'The park, 1 Green Lane, Sample City']], $markup['location'] ?? null);
    }

    public function test_a_session_for_members_has_none(): void
    {
        $this->assertNull(self::markupOf(['audience' => 'members']));
    }

    /**
     * The markup of the sample session, with fields in place of its own, at an organization with a postal address.
     *
     * @param  array<string, mixed>  $fields  The session's fields in place of the sample's.
     * @return array<string, mixed>|null
     */
    private static function markupOf(array $fields): ?array
    {
        $session = Session::fromArray(C::session('event', 'Sample class', new \DateTimeImmutable('2030-01-15T18:00:00Z'), ['descriptionText' => 'A sample description.', ...$fields]));
        $organization = Organization::fromArray(['etag' => '"rf4e76d73d6e07b6d63747fd9e8db5fe7"', ...A::organization(), 'postalAddress' => ['1 Sample Street', 'Sample City, FL 33601']]);

        return EventMarkup::of($session, $organization, self::URL, self::HOME);
    }
}
