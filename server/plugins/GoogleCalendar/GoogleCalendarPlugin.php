<?php

declare(strict_types=1);

namespace Plugins\GoogleCalendar;

use App\Contracts\Capabilities\EventListingRequest;
use App\Contracts\Capabilities\EventPublisherInterface;
use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\PluginFailure;
use App\Contracts\Capabilities\PluginTimedOut;
use App\Contracts\Capabilities\PublishedEventListing;
use App\Contracts\Capabilities\SelfTestOutcome;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Refusal;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Event listings on one Google Calendar (docs/design.md EVT-13, EVT-38): the first event publisher that
 * reaches an outside place. It writes to the one calendar its settings name, as a Google Cloud service
 * account the calendar is shared with, through {@see GoogleCalendarApi}.
 *
 * A listing is one Google event for each of its meetings ({@see CalendarEventBody}). Google takes no
 * idempotency key, but takes an event id the caller gives, so the listing's id is made from the post's
 * idempotency key and each event's id from the listing's id and the meeting's place in time order: a post
 * asked again makes the same ids, and an insert Google answers as a duplicate is an update instead. A
 * change updates each meeting's event, inserts one that is not there (a meeting added, or an event deleted
 * by hand in the calendar, since the member system is the source), and deletes the events past the last
 * meeting. A cancel deletes every event of the listing: the core cancels both for an event canceled and
 * for the place switched off for one that still stands, and does not say which.
 *
 * Every write tells Google to send no update to anyone. Google over its limit, refusing the key or the
 * token, the calendar not found or not shared with the service account to make changes, and Google
 * failing are code `unavailable`, so the core tries again and then waits for a person; a listing Google
 * finds not valid is code `invalidArgument`, so it waits for a person at once. It logs nothing of a listing's
 * words, the key, the JWT or the token.
 */
final readonly class GoogleCalendarPlugin implements EventPublisherInterface
{
    /** The reasons Google gives for a call over its limit. */
    private const array OVER_LIMIT = ['rateLimitExceeded', 'userRateLimitExceeded', 'quotaExceeded'];

    /** The access roles on a calendar that let the service account change its events. */
    private const array WRITES = ['writer', 'writerWithoutPrivateAccess', 'owner'];

    /** The most events one page of a list asks for. */
    private const int PAGE_SIZE = 250;

    /** The most pages of a list read for one listing. */
    private const int MOST_PAGES = 4;

    /**
     * @param  PluginContext  $context  Its settings.
     * @param  GoogleCalendarApi  $api  Google's token address and the Google Calendar API.
     * @param  ClockInterface  $clock  The time a token is asked at.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private PluginContext $context,
        private GoogleCalendarApi $api,
        private ClockInterface $clock,
        private LoggerInterface $log,
    ) {}

    /**
     * Ask for a token and read one event of the calendar, which changes nothing, and say which calendar it
     * is and whether the service account may change its events.
     *
     * @throws PluginTimedOut When Google cannot be reached in time.
     * @throws PluginFailure When its answer is cut off past the size limit.
     */
    #[\Override]
    public function selfTest(): SelfTestOutcome
    {
        $settings = GoogleCalendarSettings::read($this->context->settings);
        $refused = $settings->callRefusal();
        if ($refused !== null) {
            return new SelfTestOutcome(false, $refused->message);
        }
        $token = $this->api->token($settings, $this->clock->now());
        if ($token instanceof Refusal) {
            return new SelfTestOutcome(false, $token->message);
        }
        $response = $this->api->call('GET', self::eventsPath($settings), ['maxResults' => 1], null, $token);
        if ($response instanceof Refusal) {
            return new SelfTestOutcome(false, $response->message);
        }
        if (! $response->ok()) {
            return new SelfTestOutcome(false, self::refusalOf($response, $settings)->message);
        }
        if (! in_array($response->body['accessRole'] ?? null, self::WRITES, true)) {
            return new SelfTestOutcome(false, "The calendar is shared with {$settings->clientEmail} to read only. Give it permission to make changes to events.");
        }
        $summary = is_string($response->body['summary'] ?? null) ? mb_substr(preg_replace('/[^\pL\pN .,&\'-]/u', '', $response->body['summary']) ?? '', 0, 100) : '';

        return new SelfTestOutcome(true, "Google Calendar took the key of {$settings->clientEmail}, for the calendar ".($summary === '' ? 'its ID names' : $summary).'.');
    }

    /**
     * Publish a listing: one event for each meeting, under ids made from its idempotency key.
     *
     * @param  EventListingRequest  $listing  What the listing says.
     * @return PublishedEventListing|Refusal The listing's id and the first meeting's url in the calendar; a
     *                                       refusal as {@see refusalOf()}, or with code `invalidArgument` for a
     *                                       listing of no meeting or of more than the plugin posts.
     *
     * @throws PluginTimedOut When Google cannot be reached in time.
     * @throws PluginFailure When its answer is cut off past the size limit.
     */
    #[\Override]
    public function publish(EventListingRequest $listing): PublishedEventListing|Refusal
    {
        $refused = self::meetingsRefusal($listing);
        if ($refused !== null) {
            return $refused;
        }
        $settings = GoogleCalendarSettings::read($this->context->settings);
        $token = $settings->callRefusal() ?? $this->api->token($settings, $this->clock->now());
        if ($token instanceof Refusal) {
            return $token;
        }
        $listingId = CalendarEventBody::listingId($listing->idempotencyKey);
        $url = null;
        foreach (array_keys($listing->meetings) as $index) {
            $event = CalendarEventBody::of($listingId, $index, $listing);
            $response = $this->api->call('POST', self::eventsPath($settings), ['sendUpdates' => 'none'], $event, $token);
            if ($response instanceof CalendarResponse && $response->status === 409) {
                // The post asked again: the event is there under its id, so it is made to say what it says.
                $response = $this->api->call('PUT', self::eventPath($settings, CalendarEventBody::eventId($listingId, $index)), ['sendUpdates' => 'none'], $event, $token);
            }
            if ($response instanceof Refusal) {
                return $response;
            }
            if (! $response->ok()) {
                return $this->failed($response, $settings, 'post');
            }
            $url ??= $response->body['htmlLink'] ?? null;
        }
        if (! is_string($url) || parse_url($url, PHP_URL_SCHEME) !== 'https' || ! is_string(parse_url($url, PHP_URL_HOST))) {
            return self::unavailable('Google Calendar\'s answer has no web address for the event, which its documentation gives.');
        }
        $this->log->info('A listing was posted to Google Calendar', ['listingId' => $listingId, 'meetings' => count($listing->meetings)]);

        return new PublishedEventListing($listingId, $url);
    }

    /**
     * Update a listing it published: each meeting's event is made to say what the listing now says, one that is
     * not there is put back, and the events past the last meeting are deleted.
     *
     * @param  string  $externalId  The listing's id, as {@see publish()} answered it.
     * @param  EventListingRequest  $listing  What the listing now says.
     * @return true|Refusal True once the calendar has the change; a refusal as {@see publish()}, or with code
     *                      `notFound` for an id that is not one of the plugin's.
     *
     * @throws PluginTimedOut When Google cannot be reached in time.
     * @throws PluginFailure When its answer is cut off past the size limit.
     */
    #[\Override]
    public function update(string $externalId, EventListingRequest $listing): true|Refusal
    {
        $refused = self::idRefusal($externalId) ?? self::meetingsRefusal($listing);
        if ($refused !== null) {
            return $refused;
        }
        $settings = GoogleCalendarSettings::read($this->context->settings);
        $token = $settings->callRefusal() ?? $this->api->token($settings, $this->clock->now());
        if ($token instanceof Refusal) {
            return $token;
        }
        $listed = $this->listed($settings, $externalId, $token);
        if ($listed instanceof Refusal) {
            return $listed;
        }
        foreach (array_keys($listing->meetings) as $index) {
            $event = CalendarEventBody::of($externalId, $index, $listing);
            $response = $this->api->call('PUT', self::eventPath($settings, CalendarEventBody::eventId($externalId, $index)), ['sendUpdates' => 'none'], $event, $token);
            if ($response instanceof CalendarResponse && in_array($response->status, [404, 410], true)) {
                // A meeting added, or an event deleted by hand in the calendar: the member system is the source.
                $response = $this->api->call('POST', self::eventsPath($settings), ['sendUpdates' => 'none'], $event, $token);
                if ($response instanceof CalendarResponse && $response->status === 409) {
                    return self::unavailable("Google Calendar holds a deleted event under this listing's id and would not take it again. Delete the listing's events in the calendar's bin, or post it there by hand.");
                }
            }
            $done = $this->done($response, $settings, 'change');
            if ($done !== true) {
                return $done;
            }
        }
        foreach ($listed as $index => $eventId) {
            if ($index >= count($listing->meetings)) {
                $done = $this->deleted($settings, $eventId, $token, 'change');
                if ($done !== true) {
                    return $done;
                }
            }
        }

        return true;
    }

    /**
     * Unpublish a listing it published: every event of it is deleted, and one already gone counts as done.
     *
     * @param  string  $externalId  The listing's id, as {@see publish()} answered it.
     * @param  EventListingRequest  $listing  What the listing says, which a deletion needs nothing of.
     * @return true|Refusal True once the calendar holds none of the listing's events; a refusal as
     *                      {@see update()}.
     *
     * @throws PluginTimedOut When Google cannot be reached in time.
     * @throws PluginFailure When its answer is cut off past the size limit.
     */
    #[\Override]
    public function unpublish(string $externalId, EventListingRequest $listing): true|Refusal
    {
        $refused = self::idRefusal($externalId);
        if ($refused !== null) {
            return $refused;
        }
        $settings = GoogleCalendarSettings::read($this->context->settings);
        $token = $settings->callRefusal() ?? $this->api->token($settings, $this->clock->now());
        if ($token instanceof Refusal) {
            return $token;
        }
        $listed = $this->listed($settings, $externalId, $token);
        if ($listed instanceof Refusal) {
            return $listed;
        }
        foreach ($listed as $eventId) {
            $done = $this->deleted($settings, $eventId, $token, 'cancel');
            if ($done !== true) {
                return $done;
            }
        }

        return true;
    }

    /**
     * The events the calendar holds of a listing, by the private property that names it, each by its
     * meeting's index: at most {@see MOST_PAGES} pages, and only events whose id is of the listing's form.
     *
     * @param  GoogleCalendarSettings  $settings  The settings.
     * @param  string  $listingId  The listing's id.
     * @param  string  $token  The access token.
     * @return array<int, string>|Refusal Each event's id by its meeting's index; a refusal as {@see refusalOf()}.
     *
     * @throws PluginTimedOut When Google cannot be reached in time.
     * @throws PluginFailure When its answer is cut off past the size limit.
     */
    private function listed(GoogleCalendarSettings $settings, string $listingId, #[\SensitiveParameter] string $token): array|Refusal
    {
        $events = [];
        $page = null;
        for ($read = 0; $read < self::MOST_PAGES; $read++) {
            $query = ['privateExtendedProperty' => CalendarEventBody::LISTING_PROPERTY.'='.$listingId, 'maxResults' => self::PAGE_SIZE, ...($page === null ? [] : ['pageToken' => $page])];
            $response = $this->api->call('GET', self::eventsPath($settings), $query, null, $token);
            if ($response instanceof Refusal) {
                return $response;
            }
            if (! $response->ok()) {
                return $this->failed($response, $settings, 'list');
            }
            $items = $response->body['items'] ?? [];
            foreach (is_array($items) ? $items : [] as $item) {
                $id = is_array($item) && is_string($item['id'] ?? null) ? $item['id'] : null;
                $index = $id === null ? null : CalendarEventBody::indexOf($listingId, $id);
                if ($id !== null && $index !== null) {
                    $events[$index] = $id;
                }
            }
            $page = $response->body['nextPageToken'] ?? null;
            if (! is_string($page) || $page === '') {
                break;
            }
        }
        ksort($events);

        return $events;
    }

    /**
     * Delete one event; one already gone counts as done.
     *
     * @param  GoogleCalendarSettings  $settings  The settings.
     * @param  string  $eventId  The event's id.
     * @param  string  $token  The access token.
     * @param  string  $call  Which call of the plugin it serves, for the log.
     * @return true|Refusal True once the event is gone; a refusal as {@see refusalOf()}.
     *
     * @throws PluginTimedOut When Google cannot be reached in time.
     * @throws PluginFailure When its answer is cut off past the size limit.
     */
    private function deleted(GoogleCalendarSettings $settings, string $eventId, #[\SensitiveParameter] string $token, string $call): true|Refusal
    {
        $response = $this->api->call('DELETE', self::eventPath($settings, $eventId), ['sendUpdates' => 'none'], null, $token);
        if ($response instanceof CalendarResponse && in_array($response->status, [404, 410], true)) {
            return true;
        }

        return $this->done($response, $settings, $call);
    }

    /**
     * Whether Google did what was asked, or the refusal of what it answered, which is logged by its status
     * and reason alone.
     *
     * @param  CalendarResponse|Refusal  $response  What Google answered.
     * @param  GoogleCalendarSettings  $settings  The settings, for the words of a calendar not shared.
     * @param  string  $call  Which call of the plugin it serves, for the log.
     */
    private function done(CalendarResponse|Refusal $response, GoogleCalendarSettings $settings, string $call): true|Refusal
    {
        if ($response instanceof Refusal) {
            return $response;
        }

        return $response->ok() ? true : $this->failed($response, $settings, $call);
    }

    /**
     * The refusal of an answer of Google's that did not do what was asked, logged by its status and reason
     * alone.
     *
     * @param  CalendarResponse  $response  What Google answered.
     * @param  GoogleCalendarSettings  $settings  The settings, for the words of a calendar not shared.
     * @param  string  $call  Which call of the plugin it serves, for the log.
     */
    private function failed(CalendarResponse $response, GoogleCalendarSettings $settings, string $call): Refusal
    {
        $this->log->warning('Google Calendar refused a call of the plugin', ['call' => $call, 'status' => $response->status, 'reason' => $response->reason]);

        return self::refusalOf($response, $settings);
    }

    /**
     * The refusal of an answer of Google's that did not do what was asked. Over its limit, the token
     * refused, the calendar not found or not shared to make changes, and Google failing are code
     * `unavailable`, so the core tries again; an event Google finds not valid is code `invalidArgument`, so the
     * listing waits for a person. A status of none of these is `unavailable` too.
     *
     * @param  CalendarResponse  $response  What Google answered.
     * @param  GoogleCalendarSettings  $settings  The settings, for the words of a calendar not shared.
     */
    private static function refusalOf(CalendarResponse $response, GoogleCalendarSettings $settings): Refusal
    {
        $overLimit = in_array($response->reason, self::OVER_LIMIT, true);
        $named = $response->reason === null ? '' : " ({$response->reason})";

        return match (true) {
            $response->status === 401 => self::unavailable('Google Calendar refused the access token'.$named.'. Check the service account\'s key, and that it is not disabled or deleted in Google Cloud.'),
            ($response->status === 403 || $response->status === 429) && $overLimit => self::unavailable('Google Calendar is over its limit just now.'),
            $response->status === 403, $response->status === 404 => self::unavailable("The calendar {$settings->calendarId} was not found, or is not shared with {$settings->clientEmail} with permission to make changes to events. Share it in Google Calendar's Settings and sharing."),
            $response->status === 400 => new Refusal(RefusalCode::InvalidArgument, 'Google Calendar refused the listing as not valid'.$named.'. Post it there by hand.', 'Google Calendar refused the event as not valid.'),
            default => self::unavailable("Google Calendar answered with status {$response->status}."),
        };
    }

    /**
     * Why a listing cannot be posted to the calendar, or null when it can: it has a meeting, and not more
     * than {@see CalendarEventBody::MOST_MEETINGS}.
     *
     * @param  EventListingRequest  $listing  What the listing says.
     */
    private static function meetingsRefusal(EventListingRequest $listing): ?Refusal
    {
        $count = count($listing->meetings);
        if ($count === 0) {
            return new Refusal(RefusalCode::InvalidArgument, 'This listing has no date to post to Google Calendar.', 'A listing has a meeting.');
        }
        if ($count > CalendarEventBody::MOST_MEETINGS) {
            return new Refusal(RefusalCode::InvalidArgument, 'This listing has more than '.CalendarEventBody::MOST_MEETINGS.' dates, more than the plugin posts to Google Calendar. Post it there by hand.', 'A listing has at most '.CalendarEventBody::MOST_MEETINGS.' meetings.');
        }

        return null;
    }

    /**
     * Why an id is not one of the plugin's listings, or null when it is of their form.
     *
     * @param  string  $externalId  The id handed back.
     */
    private static function idRefusal(string $externalId): ?Refusal
    {
        return preg_match(CalendarEventBody::LISTING_ID, $externalId) === 1 ? null : new Refusal(RefusalCode::NotFound, 'That was not found.', 'No listing of this plugin has that id.');
    }

    /**
     * The path of the calendar's events.
     *
     * @param  GoogleCalendarSettings  $settings  The settings, whose calendar ID is taken.
     */
    private static function eventsPath(GoogleCalendarSettings $settings): string
    {
        return 'calendars/'.rawurlencode((string) $settings->calendarId).'/events';
    }

    /**
     * The path of one event of the calendar.
     *
     * @param  GoogleCalendarSettings  $settings  The settings, whose calendar ID is taken.
     * @param  string  $eventId  The event's id.
     */
    private static function eventPath(GoogleCalendarSettings $settings, string $eventId): string
    {
        return self::eventsPath($settings).'/'.rawurlencode($eventId);
    }

    /**
     * A refusal with code `unavailable`, so the core tries again and then waits for a person.
     *
     * @param  string  $why  What happened, for an admin; nothing of an answer's body.
     */
    private static function unavailable(string $why): Refusal
    {
        return new Refusal(RefusalCode::Unavailable, $why, 'The event publisher\'s outside system did not take the call.');
    }
}
