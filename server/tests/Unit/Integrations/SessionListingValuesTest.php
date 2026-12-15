<?php

declare(strict_types=1);

namespace Tests\Unit\Integrations;

use App\Contracts\Capabilities\PluginNonsense;
use App\Contracts\Capabilities\PublishedSessionListing;
use App\Contracts\Capabilities\SessionListingDate;
use App\Contracts\Capabilities\SessionListingRequest;
use App\Contracts\Capabilities\SessionPublisherInterface;
use App\Enums\Integrations\Capability;
use App\Enums\Sessions\SessionRegistration;
use PHPUnit\Framework\TestCase;

/**
 * The session publisher's contract (docs/design.md EVT-13, INT-1, INT-12): the capability names it at its
 * version, a listing is handed what the public may read of a session and nothing more, and a value that
 * breaks the contract's rules is nonsense the guard records (INT-11).
 */
final class SessionListingValuesTest extends TestCase
{
    public function test_the_capability_names_the_contract_at_its_version_with_no_abilities(): void
    {
        $this->assertSame(SessionPublisherInterface::class, Capability::SessionPublisherInterface->contract());
        $this->assertSame('3', Capability::SessionPublisherInterface->contractVersion());
        $this->assertSame([], Capability::SessionPublisherInterface->abilities());
        $this->assertFalse(Capability::SessionPublisherInterface->onlyReads(), 'A publisher writes at its place.');
    }

    public function test_a_listing_holds_what_the_public_may_read_of_an_event_and_nothing_else(): void
    {
        $fields = array_map(static fn (\ReflectionProperty $property): string => $property->getName(), (new \ReflectionClass(SessionListingRequest::class))->getProperties());

        $this->assertSame(['idempotencyKey', 'title', 'text', 'url', 'dates', 'location', 'registration', 'picture'], $fields);
    }

    public function test_a_listing_without_a_key_a_title_or_a_url_is_nonsense(): void
    {
        foreach ([['', 'Title', 'https://members.example.org/e'], ['k', ' ', 'https://members.example.org/e'], ['k', 'Title', '']] as [$key, $title, $url]) {
            try {
                new SessionListingRequest($key, $title, 'Text', $url, [], 'Online', SessionRegistration::None);
                $this->fail('A listing that breaks its rules is nonsense.');
            } catch (PluginNonsense) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_a_date_that_does_not_end_after_it_starts_is_nonsense(): void
    {
        $now = new \DateTimeImmutable;
        $this->assertSame($now, (new SessionListingDate($now, $now->modify('+1 minute')))->startsAt);
        $this->expectException(PluginNonsense::class);

        new SessionListingDate($now, $now);
    }

    public function test_a_posted_listing_has_an_id_and_a_web_address(): void
    {
        $this->assertSame('abc', (new PublishedSessionListing('abc', 'https://calendar.example.org/abc'))->externalId);
        foreach ([['', 'https://calendar.example.org/abc'], ['abc', 'javascript:alert(1)'], ['abc', 'calendar.example.org/abc'], ['abc', 'https:///abc']] as [$id, $address]) {
            try {
                new PublishedSessionListing($id, $address);
                $this->fail("A posted listing of {$address} is nonsense.");
            } catch (PluginNonsense) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
