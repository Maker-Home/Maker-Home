<?php

declare(strict_types=1);

namespace Plugins\GoogleCalendar\Tests;

use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\PluginSettings;
use App\Contracts\Capabilities\PublishedSessionListing;
use App\Contracts\Capabilities\SessionListingDate;
use App\Contracts\Capabilities\SessionListingRequest;
use App\Enums\Sessions\SessionRegistration;
use Illuminate\Contracts\Config\Repository;
use PHPUnit\Framework\Attributes\Group;
use Plugins\GoogleCalendar\GoogleCalendarApi;
use Plugins\GoogleCalendar\GoogleCalendarPlugin;
use Psr\Clock\ClockInterface;
use Tests\Support\Integrations\MemoryPluginStore;
use Tests\Support\MemoryLogger;
use Tests\TestCase;

/**
 * The Google Calendar plugin against a real calendar, in the sandbox group, which the default run leaves
 * out: run on purpose with `mh test sandbox`, with `MH_SANDBOX_GOOGLE_CALENDAR` set to a JSON object of the
 * plugin's settings (`settings`), the key of a service account kept for testing and the ID of a calendar
 * kept for testing, shared with that account with permission to make changes to events. Every listing it
 * posts says it is a test, and each is canceled at the end of its case. It is skipped when nothing is set.
 *
 * What is still to confirm, built meanwhile to Google's reference documentation and the recorded fake:
 * - what an update does to an event deleted by hand, which the plugin takes as 404 or 410, and whether an
 *   insert of a deleted event's id answers 409;
 * - that a list by `privateExtendedProperty` finds an event at once after its insert;
 * - how the calendar draws a description of HTML with `<br>` and a link;
 * - that the calendar ID is the one shown in the calendar's Settings and sharing;
 * - that a calendar shared with a service account is reached by its ID with no acceptance of the
 *   invitation;
 * - the status a delete answers, which the plugin takes as any of 2xx;
 * - the body of an answer over the limit, which the plugin reads by its status and reason alone;
 * - that Google keeps the event ids given across a deletion, so that an id once deleted is taken again or
 *   refused.
 * A person reads the calendar after a run to see the description drawn and the events gone.
 */
#[Group('sandbox')]
final class GoogleCalendarSandboxTest extends TestCase
{
    /**
     * Its own test passes with the sandbox's settings and names the calendar.
     */
    public function test_its_own_test_passes_and_names_the_calendar(): void
    {
        $outcome = $this->plugin()->selfTest();

        $this->assertTrue($outcome->passed, $outcome->detail);
        $this->assertMatchesRegularExpression('/^Google Calendar took the key of \S+, for the calendar (?!its ID names)\S/', $outcome->detail);
    }

    /**
     * A listing a week ahead is posted, changed, moved and canceled.
     */
    public function test_a_listing_is_posted_changed_moved_and_canceled(): void
    {
        $plugin = $this->plugin();
        $key = 'sandbox-'.bin2hex(random_bytes(8));
        $start = $this->now()->modify('+7 days');

        $posted = $plugin->publish($this->listing($key, 'A test of the member system', [$start]));
        $this->assertInstanceOf(PublishedSessionListing::class, $posted);
        $moved = $this->listing($key, 'A test of the member system, moved', [$start->modify('+1 day')]);
        $canceled = false;
        try {
            $this->assertStringStartsWith('https://', $posted->url);
            $this->assertTrue($plugin->update($posted->externalId, $this->listing($key, 'A test of the member system, changed', [$start])));
            $this->assertTrue($plugin->update($posted->externalId, $moved));
            $canceled = true;
            $this->assertTrue($plugin->unpublish($posted->externalId, $moved));
        } finally {
            // Whatever failed above, the test's events do not stay on the calendar.
            if (! $canceled) {
                $plugin->unpublish($posted->externalId, $moved);
            }
        }
    }

    /**
     * A run of three dates is posted as three events, then canceled.
     */
    public function test_a_run_of_three_dates_is_posted(): void
    {
        $plugin = $this->plugin();
        $key = 'sandbox-'.bin2hex(random_bytes(8));
        $start = $this->now()->modify('+7 days');
        $listing = $this->listing($key, 'A test run of the member system', [$start, $start->modify('+7 days'), $start->modify('+14 days')]);

        $posted = $plugin->publish($listing);

        $this->assertInstanceOf(PublishedSessionListing::class, $posted);
        $this->assertTrue($plugin->unpublish($posted->externalId, $listing));
    }

    /**
     * The plugin, made as the registry makes it, with the sandbox's settings.
     */
    private function plugin(): GoogleCalendarPlugin
    {
        return new GoogleCalendarPlugin(
            new PluginContext('GoogleCalendar', new PluginSettings($this->sandbox()), new MemoryPluginStore),
            $this->app->make(GoogleCalendarApi::class),
            $this->app->make(ClockInterface::class),
            new MemoryLogger,
        );
    }

    /**
     * The time now, from the application's clock.
     */
    private function now(): \DateTimeImmutable
    {
        return $this->app->make(ClockInterface::class)->now()->setTime(18, 0);
    }

    /**
     * A listing that says it is a test, of dates of two hours.
     *
     * @param  string  $key  Its idempotency key.
     * @param  string  $title  Its title.
     * @param  list<\DateTimeImmutable>  $starts  When each date starts.
     */
    private function listing(string $key, string $title, array $starts): SessionListingRequest
    {
        $dates = array_map(static fn (\DateTimeImmutable $startsAt): SessionListingDate => new SessionListingDate($startsAt, $startsAt->modify('+2 hours')), $starts);

        return new SessionListingRequest($key, $title, "This listing is a test of the member system.\nIt is <b>not</b> an event & is deleted at once.", 'https://members.example.org/events/'.$key, $dates, 'The workshop', SessionRegistration::Here);
    }

    /**
     * The sandbox's settings; the test is skipped when none are given.
     *
     * @return array<string, string>
     */
    private function sandbox(): array
    {
        $given = $this->app->make(Repository::class)->get('sandbox.GoogleCalendar');
        $sandbox = is_string($given) ? json_decode($given, true) : null;
        if (! is_array($sandbox) || ! is_array($sandbox['settings'] ?? null)) {
            $this->markTestSkipped('MH_SANDBOX_GOOGLE_CALENDAR is not set to the sandbox\'s settings.');
        }
        $settings = [];
        foreach ($sandbox['settings'] as $key => $value) {
            if (is_string($key) && is_string($value)) {
                $settings[$key] = $value;
            }
        }

        return $settings;
    }
}
