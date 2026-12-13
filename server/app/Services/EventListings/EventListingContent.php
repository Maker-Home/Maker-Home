<?php

declare(strict_types=1);

namespace App\Services\EventListings;

use App\Contracts\Capabilities\EventListingMeeting;
use App\Contracts\Capabilities\EventListingPicture;
use App\Contracts\SettingsReader;
use App\Enums\Events\EventPlaceType;
use App\Http\Resources\Calendar\CalendarEvent;
use App\Http\Resources\Calendar\CalendarMeeting;
use App\Models\Events\Event;
use App\Services\CalendarFeeds\CalendarFeedFiles;
use App\Services\Events\EventAudiences;
use App\Services\Events\EventDays;
use App\Services\Events\EventResources;
use App\Support\Api\Caller;
use App\Support\EventListings\EventListingDestination;
use App\Support\EventListings\ListingRun;
use App\Support\EventListings\PreparedListing;
use App\Support\Files\PictureUrls;
use App\Support\System\SystemSettings;

/**
 * What a listing of an event says (docs/design.md EVT-13, EVT-38, EVT-2, EVT-28, EVT-29, R421), built
 * from what a caller who is nobody is answered of the event, and from nothing else, so nothing of a person
 * goes to any place: the title, the text, the link to the event's page here, its meetings, its place in
 * words and how a person comes. An event for members is posted in the short form a visitor is given: its
 * title, its meetings and the words that say who it is for, with no place and no picture. A run of repeats
 * names the dates of its events that still stand and are still to come, and is told from the first of those.
 * The listing carries the event's picture, where a visitor is given one, by the frontend's URL of it,
 * which anyone can read. The digest is of exactly what is said, the picture by its id, so a new picture is a
 * change.
 */
final readonly class EventListingContent
{
    /** What a place online is called in a listing. */
    private const string ONLINE = 'Online';

    /**
     * @param  EventResources  $resources  Each event as the calendar answers it.
     * @param  EventAudiences  $audiences  A visitor, as the calendar sees one.
     * @param  EventDays  $days  The time now.
     * @param  SettingsReader  $settings  The frontend's address.
     */
    public function __construct(
        private EventResources $resources,
        private EventAudiences $audiences,
        private EventDays $days,
        private SettingsReader $settings,
    ) {}

    /**
     * What the run's listing says now; null while the frontend's address is not set, since a listing links
     * to the event's page.
     *
     * @param  ListingRun  $run  The run.
     */
    public function of(ListingRun $run): ?PreparedListing
    {
        $frontend = rtrim($this->settings->text(SystemSettings::FRONTEND_URL), '/');
        if ($frontend === '') {
            return null;
        }
        $visitor = $this->audiences->viewerOf(Caller::nobody());
        $told = $run->standing === [] ? [$run->head] : $run->standing;
        $resources = $this->resources->calendar($told, $visitor, null, byId: true);
        $now = $this->days->now();
        $source = null;
        foreach ($resources as $index => $answer) {
            foreach ($answer->meetings as $meeting) {
                if ($meeting->endsAt > $now) {
                    $source ??= [$told[$index], $answer];
                }
            }
        }
        [$event, $answer] = $source ?? [$told[0], $resources[0]];
        $meetings = [];
        foreach ($run->repeats ? $resources : [$answer] as $each) {
            foreach ($each->meetings as $meeting) {
                if (! $run->repeats || $meeting->endsAt > $now) {
                    $meetings[] = self::meeting($meeting);
                }
            }
        }
        if ($meetings === []) {
            $meetings = array_map(self::meeting(...), $answer->meetings);
        }
        usort($meetings, static fn (EventListingMeeting $one, EventListingMeeting $other): int => $one->startsAt <=> $other->startsAt);
        $title = $answer->title;
        $text = $answer->whole ? (string) $answer->descriptionText : (string) $answer->forWhom;
        $link = $frontend.CalendarFeedFiles::EVENT_PAGE_PATH.$answer->id->value;
        $place = $answer->whole ? self::placeOf($answer) : '';
        $registration = $answer->registration ?? $event->registration;
        $shown = $answer->picture;
        $picture = $shown === null ? null : new EventListingPicture($frontend.PictureUrls::eventPicturePath($answer->id, $shown->id), $shown->mediaType(), $shown->width, $shown->height);
        $digest = hash('sha256', (string) json_encode([
            $title,
            $text,
            $link,
            array_map(static fn (EventListingMeeting $meeting): array => [$meeting->startsAt->format(\DATE_ATOM), $meeting->endsAt->format(\DATE_ATOM)], $meetings),
            $place,
            $registration->value,
            // Left out for none, so the digest of a listing with no picture is what it was before pictures.
            ...($shown === null ? [] : [$shown->id->value]),
        ], \JSON_THROW_ON_ERROR));

        return new PreparedListing($title, $text, $link, $meetings, $place, $registration, $digest, $picture);
    }

    /**
     * The digest of what a place shows of a listing: of the whole listing for a publisher, which is handed
     * all of it, and of its post's own values for a message transport, which shows those alone, so a
     * change a transport's post would not show posts nothing there.
     *
     * @param  EventListingDestination  $place  The place.
     * @param  PreparedListing  $prepared  What the listing says now.
     */
    public function digestAt(EventListingDestination $place, PreparedListing $prepared): string
    {
        return $place->isTransport() ? hash('sha256', (string) json_encode($this->noticeValues($prepared), \JSON_THROW_ON_ERROR)) : $prepared->digest;
    }

    /**
     * The values a transport's post of a listing carries: the title, when it is, where it is and the link.
     *
     * @param  PreparedListing  $prepared  What the listing says now.
     * @return array<string, string>
     */
    public function noticeValues(PreparedListing $prepared): array
    {
        return [
            EventListingNotices::TITLE => $prepared->title,
            EventListingNotices::WHEN => $this->when($prepared),
            EventListingNotices::PLACE => $prepared->location,
            EventListingNotices::LINK => $prepared->link,
        ];
    }

    /**
     * When the event is, in words, in the organization's time: its first meeting, with how many more there
     * are.
     *
     * @param  PreparedListing  $prepared  What the listing says.
     */
    private function when(PreparedListing $prepared): string
    {
        $first = $prepared->meetings[0] ?? null;
        if ($first === null) {
            return 'a time still to be set';
        }
        $words = $this->days->local($first->startsAt)->format('l j F \a\t g:i a');
        $more = count($prepared->meetings) - 1;

        return match (true) {
            $more === 0 => $words,
            $more === 1 => $words.', and 1 more date',
            default => $words.", and {$more} more dates",
        };
    }

    /**
     * A meeting, as a listing names it.
     *
     * @param  CalendarMeeting  $meeting  The meeting, as the calendar answers it.
     */
    private static function meeting(CalendarMeeting $meeting): EventListingMeeting
    {
        return new EventListingMeeting(\DateTimeImmutable::createFromInterface($meeting->startsAt)->setTimezone(new \DateTimeZone('UTC')), \DateTimeImmutable::createFromInterface($meeting->endsAt)->setTimezone(new \DateTimeZone('UTC')));
    }

    /**
     * Where an event answered whole is, in words: its area's name, the words of a place elsewhere, or that
     * it is online, whose link a listing never holds; empty for none.
     *
     * @param  CalendarEvent  $answer  The event, answered whole.
     */
    private static function placeOf(CalendarEvent $answer): string
    {
        $place = $answer->place;
        if ($place === null) {
            return '';
        }

        return match ($place->type) {
            EventPlaceType::Area => (string) $place->area?->name,
            EventPlaceType::Elsewhere => (string) $place->words,
            EventPlaceType::Online => self::ONLINE,
        };
    }
}
