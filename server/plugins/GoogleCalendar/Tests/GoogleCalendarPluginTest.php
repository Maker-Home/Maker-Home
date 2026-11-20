<?php

declare(strict_types=1);

namespace Plugins\GoogleCalendar\Tests;

use App\Contracts\Capabilities\EventListingMeeting;
use App\Contracts\Capabilities\EventListingRequest;
use App\Contracts\Capabilities\EventPublisherInterface;
use App\Contracts\Capabilities\PluginSettings;
use App\Contracts\Capabilities\PluginTimedOut;
use App\Contracts\Capabilities\PostedEventListing;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Events\EventRegistration;
use App\Enums\Integrations\Capability;
use App\Services\Integrations\PluginFolders;
use App\Support\Integrations\ManifestSetting;
use App\Support\Integrations\PluginManifest;
use App\Support\Refusal;
use Illuminate\Http\Client\Request;
use Plugins\GoogleCalendar\GoogleCalendarApi;
use Plugins\GoogleCalendar\GoogleCalendarSettings;
use Tests\Support\Integrations\Conformance\EventPublisherInterfaceConformance;

/**
 * Event listings on Google Calendar (docs/design.md EVT-13, EVT-38) pass the `eventPublisherInterface`
 * conformance suite, and post, change and cancel as Google's reference documents the Event resource and
 * its insert, update, delete and list: one event for each meeting under ids made from the post's key, the
 * text escaped as HTML with a last line that says how a person comes, under one token for each call whose
 * JWT the recorded token address proved, and Google's refusals each to the code the core acts on, with
 * nothing of an answer's body and no secret in any words.
 */
final class GoogleCalendarPluginTest extends EventPublisherInterfaceConformance
{
    /** The plugin's world, fresh for each test. */
    private GoogleCalendarHarness $harness;

    /**
     * A fresh world.
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->harness = new GoogleCalendarHarness;
    }

    /**
     * The plugin, with complete settings.
     */
    #[\Override]
    protected function publisher(): EventPublisherInterface
    {
        return $this->harness->plugin();
    }

    /**
     * The time the plugin's clock shows.
     */
    #[\Override]
    protected function now(): \DateTimeImmutable
    {
        return $this->harness->now;
    }

    /**
     * Its manifest fits names dev mode credentials and needs both settings.
     */
    public function test_its_manifest_fits_names_dev_mode_credentials_and_needs_both_settings(): void
    {
        $manifest = PluginManifest::read((string) file_get_contents(dirname(__DIR__).'/manifest.json'), 'GoogleCalendar');

        $this->assertNull(PluginFolders::unfit($manifest));
        $this->assertSame(Capability::EventPublisherInterface, $manifest->capability);
        $this->assertSame([], $manifest->abilities);
        $this->assertNull($manifest->webhookContractVersion);
        $this->assertTrue(PluginFolders::reachesOutside($manifest), 'It reaches Google.');
        $this->assertFalse($manifest->local);
        $this->assertNull($manifest->devModeSetting, 'Google marks no calendar as a test one.');
        $this->assertNotNull($manifest->devModeCredentials, 'A development site uses it by the credentials of a calendar kept for testing.');
        $this->assertSame(['serviceAccountKey' => [true, true], 'calendarId' => [false, true]], array_combine(
            array_map(static fn (ManifestSetting $setting): string => $setting->key, $manifest->settings),
            array_map(static fn (ManifestSetting $setting): array => [$setting->secret, $setting->needed], $manifest->settings),
        ));
        $this->assertStringContainsString(GoogleCalendarApi::SCOPE, (string) $manifest->leastAuthority);
    }

    /**
     * A post of two meetings makes two events under one proven token and answers the first link.
     */
    public function test_a_post_of_two_meetings_makes_two_events_under_one_proven_token_and_answers_the_first_link(): void
    {
        $listing = $this->listing('post-two', 2, text: "Bring <wood> & \"glue\".\nAsk at the door.");

        $posted = $this->harness->plugin()->post($listing);

        $listingId = substr(hash('sha256', 'post-two'), 0, 32);
        $this->assertInstanceOf(PostedEventListing::class, $posted);
        $this->assertSame($listingId, $posted->outsideId);
        $this->assertSame([$listingId.'000', $listingId.'001'], array_keys($this->harness->google->events));
        $this->assertSame($this->harness->google->events[$listingId.'000']['htmlLink'], $posted->address);
        $this->assertCount(1, $this->harness->google->tokenRequests());
        $this->assertSame(1, $this->harness->google->proven(), 'The token address proved the JWT\'s signature and claims.');
        $inserts = $this->harness->google->calendarRequests('POST');
        $this->assertCount(2, $inserts);
        $start = $this->harness->now->modify('+7 days');
        $this->assertSame([
            'id' => $listingId.'001',
            'summary' => 'A test listing',
            'location' => 'The workshop',
            'description' => 'Bring &lt;wood&gt; &amp; &quot;glue&quot;.<br>Ask at the door.<br><br>Register and pay: <a href="https://members.example.org/events/post-two">https://members.example.org/events/post-two</a>',
            'start' => ['dateTime' => $start->modify('+7 days')->format('Y-m-d\TH:i:s\Z')],
            'end' => ['dateTime' => $start->modify('+7 days +2 hours')->format('Y-m-d\TH:i:s\Z')],
            'status' => 'confirmed',
            'extendedProperties' => ['private' => ['memberSystemListing' => $listingId, 'memberSystemMeeting' => '1']],
        ], $inserts[1]->data(), 'No attendee, reminder, attachment or visibility is sent.');
        foreach ($inserts as $insert) {
            $this->assertSame(GoogleCalendarApi::ADDRESS.'calendars/'.rawurlencode(RecordedGoogleCalendar::CALENDAR_ID).'/events?sendUpdates=none', $insert->url());
            $this->assertTrue($insert->hasHeader('Authorization', 'Bearer '.RecordedGoogleCalendar::TOKEN));
        }
    }

    /**
     * The line of how a person comes follows the registration.
     */
    public function test_the_line_of_how_a_person_comes_follows_the_registration(): void
    {
        $plugin = $this->harness->plugin();
        $plugin->post($this->listing('come-none', 1, registration: EventRegistration::None));
        $plugin->post($this->listing('come-elsewhere', 1, registration: EventRegistration::Elsewhere));

        $descriptions = array_map(static fn (Request $request): string => (string) ($request->data()['description'] ?? ''), $this->harness->google->calendarRequests('POST'));
        $this->assertStringEndsWith('<br><br>Free, no registration needed. Details: <a href="https://members.example.org/events/come-none">https://members.example.org/events/come-none</a>', $descriptions[0]);
        $this->assertStringEndsWith('<br><br>Details: <a href="https://members.example.org/events/come-elsewhere">https://members.example.org/events/come-elsewhere</a>', $descriptions[1]);
    }

    /**
     * A post asked again with its key makes no second event.
     */
    public function test_a_post_asked_again_with_its_key_makes_no_second_event(): void
    {
        $plugin = $this->harness->plugin();
        $first = $plugin->post($this->listing('post-again', 2));

        $again = $plugin->post($this->listing('post-again', 2));

        $this->assertInstanceOf(PostedEventListing::class, $again);
        $this->assertInstanceOf(PostedEventListing::class, $first);
        $this->assertSame([$first->outsideId, $first->address], [$again->outsideId, $again->address]);
        $this->assertCount(2, $this->harness->google->events);
        $this->assertCount(2, $this->harness->google->calendarRequests('PUT'), 'Each insert Google answered as a duplicate is an update.');
    }

    /**
     * A change updates each event puts back one deleted by hand adds a meeting and deletes one gone.
     */
    public function test_a_change_updates_each_event_puts_back_one_deleted_by_hand_adds_a_meeting_and_deletes_one_gone(): void
    {
        $plugin = $this->harness->plugin();
        $posted = $plugin->post($this->listing('change', 3));
        $this->assertInstanceOf(PostedEventListing::class, $posted);
        $id = $posted->outsideId;
        $this->harness->google->deleteByHand($id.'001');

        $grown = $plugin->change($id, $this->listing('change', 4, 'A test listing, moved'));

        $this->assertTrue($grown);
        $this->assertSame([$id.'000', $id.'001', $id.'002', $id.'003'], $this->ids());
        $this->assertSame(['A test listing, moved'], array_values(array_unique(array_map(static fn (array $event): mixed => $event['summary'], $this->harness->google->events))));

        $shrunk = $plugin->change($id, $this->listing('change', 2, 'A test listing, shorter', place: ''));

        $this->assertTrue($shrunk);
        $this->assertSame([$id.'000', $id.'001'], $this->ids(), 'The meetings gone are deleted.');
        $sent = $this->harness->google->calendarRequests('PUT');
        $last = end($sent);
        $this->assertInstanceOf(Request::class, $last);
        $this->assertArrayNotHasKey('location', $last->data(), 'An empty place is left out.');
        $this->assertCount(3, $this->harness->google->tokenRequests(), 'One token for each call.');
    }

    /**
     * An event whose id google keeps after a deletion is unavailable with words.
     */
    public function test_an_event_whose_id_google_keeps_after_a_deletion_is_unavailable_with_words(): void
    {
        $this->harness->google->keepsDeletedIds = true;
        $plugin = $this->harness->plugin();
        $posted = $plugin->post($this->listing('kept-id', 1));
        $this->assertInstanceOf(PostedEventListing::class, $posted);
        $this->harness->google->deleteByHand($posted->outsideId.'000');

        $changed = $plugin->change($posted->outsideId, $this->listing('kept-id', 1));

        $this->assertInstanceOf(Refusal::class, $changed);
        $this->assertSame(RefusalCode::Unavailable, $changed->code);
        $this->assertStringContainsString('holds a deleted event under this listing\'s id and would not take it again', $changed->message);
    }

    /**
     * A cancel deletes every event and one already gone counts as done.
     */
    public function test_a_cancel_deletes_every_event_and_one_already_gone_counts_as_done(): void
    {
        $plugin = $this->harness->plugin();
        $posted = $plugin->post($this->listing('cancel', 3));
        $other = $plugin->post($this->listing('cancel-other', 1));
        $this->assertInstanceOf(PostedEventListing::class, $posted);
        $this->assertInstanceOf(PostedEventListing::class, $other);
        $this->harness->google->deleteByHand($posted->outsideId.'002');

        $this->assertTrue($plugin->cancel($posted->outsideId, $this->listing('cancel', 3)));
        $this->assertSame([$other->outsideId.'000'], $this->ids(), 'Only the listing\'s events are deleted.');
        $this->assertTrue($plugin->cancel($posted->outsideId, $this->listing('cancel', 3)), 'A cancel asked again is done.');
    }

    /**
     * An id that is not one of its listings is not found and google is not called.
     */
    public function test_an_id_that_is_not_one_of_its_listings_is_not_found_and_google_is_not_called(): void
    {
        $changed = $this->harness->plugin()->change('../other', $this->listing('not-found', 1));

        $this->assertInstanceOf(Refusal::class, $changed);
        $this->assertSame(RefusalCode::NotFound, $changed->code);
        $this->assertSame([], $this->harness->google->requests());
    }

    /**
     * A listing of no meeting waits for a person.
     */
    public function test_a_listing_of_no_meeting_waits_for_a_person(): void
    {
        $posted = $this->harness->plugin()->post($this->listing('no-meeting', 0));

        $this->assertInstanceOf(Refusal::class, $posted);
        $this->assertSame(RefusalCode::Malformed, $posted->code);
        $this->assertSame([], $this->harness->google->requests());
    }

    /**
     * Google over its limit is unavailable.
     */
    public function test_google_over_its_limit_is_unavailable(): void
    {
        foreach ([[403, 'rateLimitExceeded'], [429, 'userRateLimitExceeded'], [403, 'quotaExceeded']] as $failure) {
            $this->harness->google->failure = $failure;

            $posted = $this->harness->plugin()->post($this->listing('over-limit', 1));

            $this->assertRefused($posted, RefusalCode::Unavailable, 'Google Calendar is over its limit just now.');
        }
    }

    /**
     * A key google refuses is unavailable and says to check the key.
     */
    public function test_a_key_google_refuses_is_unavailable_and_says_to_check_the_key(): void
    {
        $this->harness->google->tokenError = 'invalid_grant';

        $posted = $this->harness->plugin()->post($this->listing('token-refused', 1));

        $this->assertRefused($posted, RefusalCode::Unavailable, 'Google refused the service account\'s key (invalid_grant). Check the key in the plugin\'s settings, and that it is not disabled or deleted in Google Cloud.');
        $this->assertSame([], $this->harness->google->calendarRequests('POST'));
    }

    /**
     * A calendar not found or not shared is unavailable and says to share it.
     */
    public function test_a_calendar_not_found_or_not_shared_is_unavailable_and_says_to_share_it(): void
    {
        $words = 'The calendar other@group.calendar.google.com was not found, or is not shared with '.RecordedGoogleCalendar::CLIENT_EMAIL.' with permission to make changes to events. Share it in Google Calendar\'s Settings and sharing.';

        $posted = $this->harness->plugin(['calendarId' => 'other@group.calendar.google.com'])->post($this->listing('not-shared', 1));
        $this->harness->google->failure = [403, 'requiredAccessLevel'];
        $forbidden = $this->harness->plugin(['calendarId' => 'other@group.calendar.google.com'])->post($this->listing('not-shared', 1));

        $this->assertRefused($posted, RefusalCode::Unavailable, $words);
        $this->assertRefused($forbidden, RefusalCode::Unavailable, $words);
    }

    /**
     * An event google finds not valid waits for a person.
     */
    public function test_an_event_google_finds_not_valid_waits_for_a_person(): void
    {
        $this->harness->google->failure = [400, 'invalid'];

        $posted = $this->harness->plugin()->post($this->listing('not-valid', 1));

        $this->assertRefused($posted, RefusalCode::Malformed, 'Google Calendar refused the listing as not valid (invalid). Post it there by hand.');
    }

    /**
     * Google failing or answering another status is unavailable.
     */
    public function test_google_failing_or_answering_another_status_is_unavailable(): void
    {
        foreach ([503 => 'backendError', 401 => 'authError', 418 => 'teapot'] as $status => $reason) {
            $this->harness->google->failure = [$status, $reason];

            $posted = $this->harness->plugin()->post($this->listing('failing', 1));

            $this->assertInstanceOf(Refusal::class, $posted);
            $this->assertSame(RefusalCode::Unavailable, $posted->code, (string) $status);
        }
    }

    /**
     * Google out of reach is a time out.
     */
    public function test_google_out_of_reach_is_a_time_out(): void
    {
        $this->harness->google->unreachable = true;

        $this->expectException(PluginTimedOut::class);
        $this->expectExceptionMessage('Google Calendar could not be reached in time.');

        $this->harness->plugin()->post($this->listing('out-of-reach', 1));
    }

    /**
     * Its own test passes and names the calendar and changes nothing.
     */
    public function test_its_own_test_passes_and_names_the_calendar_and_changes_nothing(): void
    {
        $outcome = $this->harness->plugin()->selfTest();

        $this->assertTrue($outcome->passed, $outcome->detail);
        $this->assertSame('Google Calendar took the key of '.RecordedGoogleCalendar::CLIENT_EMAIL.', for the calendar '.RecordedGoogleCalendar::SUMMARY.'.', $outcome->detail);
        $this->assertSame(['GET'], array_values(array_unique(array_map(static fn (Request $request): string => $request->method(), $this->harness->google->calendarRequests('GET')))));
        $this->assertCount(1, $this->harness->google->calendarRequests('GET'));
        $this->assertSame([], [...$this->harness->google->calendarRequests('POST'), ...$this->harness->google->calendarRequests('PUT'), ...$this->harness->google->calendarRequests('DELETE')]);
    }

    /**
     * Its own test fails for a calendar shared to read only.
     */
    public function test_its_own_test_fails_for_a_calendar_shared_to_read_only(): void
    {
        $this->harness->google->accessRole = 'reader';

        $outcome = $this->harness->plugin()->selfTest();

        $this->assertFalse($outcome->passed);
        $this->assertSame('The calendar is shared with '.RecordedGoogleCalendar::CLIENT_EMAIL.' to read only. Give it permission to make changes to events.', $outcome->detail);
    }

    /**
     * Settings not complete name the setting and nothing is called.
     */
    public function test_settings_not_complete_name_the_setting_and_nothing_is_called(): void
    {
        $plugin = $this->harness->plugin(['serviceAccountKey' => '{"type": "authorized_user", "client_email": "someone@example.org"}']);
        $noCalendar = $this->harness->plugin(['calendarId' => null]);

        $posted = $plugin->post($this->listing('settings', 1));
        $changed = $noCalendar->change(substr(hash('sha256', 'settings'), 0, 32), $this->listing('settings', 1));
        $outcome = $noCalendar->selfTest();

        $this->assertInstanceOf(Refusal::class, $posted);
        $this->assertSame([RefusalCode::Unavailable, ['serviceAccountKey']], [$posted->code, array_keys($posted->fields)]);
        $this->assertInstanceOf(Refusal::class, $changed);
        $this->assertSame([RefusalCode::Unavailable, ['calendarId']], [$changed->code, array_keys($changed->fields)]);
        $this->assertFalse($outcome->passed);
        $this->assertStringContainsString('calendar ID', $outcome->detail);
        $this->assertSame([], $this->harness->google->requests());
    }

    /**
     * The key the token and the assertion are in no words log line or dump.
     */
    public function test_the_key_the_token_and_the_assertion_are_in_no_words_log_line_or_dump(): void
    {
        $plugin = $this->harness->plugin();
        $words = [];
        $plugin->post($this->listing('secrets', 2));
        $words[] = $plugin->selfTest()->detail;
        $this->harness->google->failure = [404, 'notFound'];
        $words[] = $this->refusalWords($plugin->post($this->listing('secrets-refused', 1)));
        $words[] = $plugin->selfTest()->detail;
        $this->harness->google->failure = null;
        $this->harness->google->tokenError = 'invalid_grant';
        $words[] = $this->refusalWords($plugin->post($this->listing('secrets-token', 1)));
        $words[] = $this->harness->plugin(['serviceAccountKey' => str_replace('"service_account"', '"other"', RecordedGoogleCalendar::keyFile())])->selfTest()->detail;
        $words[] = print_r(GoogleCalendarSettings::read(new PluginSettings(GoogleCalendarHarness::settings())), true);
        $words[] = (string) json_encode($this->harness->log->entries());

        $assertion = (string) ($this->harness->google->tokenRequests()[0]->data()['assertion'] ?? '');
        $this->assertNotSame('', $assertion);
        $keyBody = explode("\n", RecordedGoogleCalendar::privateKey())[1];
        $all = implode("\n", $words);
        foreach (['the private key' => $keyBody, 'the access token' => RecordedGoogleCalendar::TOKEN, 'the assertion' => $assertion, 'an answer\'s body' => RecordedGoogleCalendar::ERROR_WORDS] as $what => $secret) {
            $this->assertStringNotContainsString($secret, $all, "No words hold {$what}.");
        }
    }

    /**
     * That a call refused with a code and words that hold nothing of an answer's body.
     *
     * @param  PostedEventListing|true|Refusal  $answer  What the call answered.
     * @param  RefusalCode  $code  The code it refused with.
     * @param  string  $message  Its words.
     */
    private function assertRefused(PostedEventListing|true|Refusal $answer, RefusalCode $code, string $message): void
    {
        $this->assertInstanceOf(Refusal::class, $answer);
        $this->assertSame([$code, $message], [$answer->code, $answer->message]);
        $this->assertStringNotContainsString(RecordedGoogleCalendar::ERROR_WORDS, $answer->message.$answer->devMessage);
    }

    /**
     * The words of a refusal, for a person and for a developer.
     *
     * @param  PostedEventListing|true|Refusal  $answer  What the call answered.
     */
    private function refusalWords(PostedEventListing|true|Refusal $answer): string
    {
        $this->assertInstanceOf(Refusal::class, $answer);

        return $answer->message."\n".$answer->devMessage."\n".implode("\n", $answer->fields);
    }

    /**
     * The ids of the events the calendar holds, in order.
     *
     * @return list<string>
     */
    private function ids(): array
    {
        $ids = array_map(strval(...), array_keys($this->harness->google->events));
        sort($ids);

        return $ids;
    }

    /**
     * A listing of meetings a week apart, the first a week from the clock's time, each of two hours.
     *
     * @param  string  $key  Its idempotency key, which its link ends in.
     * @param  int  $meetings  How many meetings.
     * @param  string  $title  Its title.
     * @param  string  $text  Its text.
     * @param  string  $place  Its place's words.
     * @param  EventRegistration  $registration  How a person comes.
     */
    private function listing(string $key, int $meetings, string $title = 'A test listing', string $text = 'A listing the tests post.', string $place = 'The workshop', EventRegistration $registration = EventRegistration::Here): EventListingRequest
    {
        $list = [];
        for ($index = 0; $index < $meetings; $index++) {
            $startsAt = $this->harness->now->modify('+'.(7 * ($index + 1)).' days');
            $list[] = new EventListingMeeting($startsAt, $startsAt->modify('+2 hours'));
        }

        return new EventListingRequest($key, $title, $text, 'https://members.example.org/events/'.$key, $list, $place, $registration);
    }
}
