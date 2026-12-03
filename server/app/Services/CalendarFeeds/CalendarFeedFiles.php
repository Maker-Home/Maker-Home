<?php

declare(strict_types=1);

namespace App\Services\CalendarFeeds;

use App\Contracts\EventGround\EventCategoryBook;
use App\Contracts\EventGround\RegistrationFacts;
use App\Contracts\SettingsReader;
use App\Enums\Events\EventPlaceType;
use App\Http\Resources\Calendar\CalendarEvent;
use App\Http\Resources\CalendarFeeds\CalendarFile;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Services\Events\EventAnswers;
use App\Services\Events\EventAudiences;
use App\Services\Events\EventDays;
use App\Services\Events\EventInstructors;
use App\Services\Events\EventLists;
use App\Support\Api\Caller;
use App\Support\Api\PageRequest;
use App\Support\CalendarFeeds\CalendarFeedEntry;
use App\Support\CalendarFeeds\CalendarFileWriter;
use App\Support\Events\CalendarFilter;
use App\Support\Refusal;
use App\Support\System\SystemSettings;

/**
 * What the calendar feeds hold (docs/design.md EVT-14, API-23, EVT-2, EVT-26, D216): the events of the
 * calendar from {@see DAYS_BEFORE} days back to {@see DAYS_AFTER} ahead, days where the organization is, one
 * entry a meeting that starts in that span, read through the calendar's own list and answers and nothing
 * of the events part's records directly.
 *
 * The public feed holds the published events as a visitor's calendar gives them, filtered by category
 * where asked: each meeting's title, times, status, place and the address of the event's page, and an
 * event for members its title, times and status alone. The private feed holds the events the person holds
 * a registration for that is not canceled or is named on as an instructor, each once, for members ones
 * included, by their titles, times and status alone, and nothing that says which are taught. A draft and a private event are in neither, and a canceled event is marked so until it is over,
 * as the calendar lists it.
 *
 * An entry's id is the event's id and the meeting's number among the event's meetings, the first 1, so a
 * calendar program updates a meeting in place on each fetch. Each feed holds at most {@see MOST_EVENTS}
 * events, the soonest first, so one call costs a bounded number of pages.
 */
final readonly class CalendarFeedFiles
{
    /** How many days back the span starts. */
    public const int DAYS_BEFORE = 30;

    /** How many days ahead the span ends. */
    public const int DAYS_AFTER = 366;

    /** The most events one feed holds. */
    public const int MOST_EVENTS = 1000;

    /** The path of the frontend's page of an event, before its id. */
    public const string EVENT_PAGE_PATH = '/events/';

    /** The path of the frontend's address of an event's picture, after the event's page and before the picture's id. */
    public const string EVENT_PICTURE_PATH = '/pictures/';

    /** What a place online is called in a feed. */
    private const string ONLINE = 'Online';

    /**
     * @param  EventLists  $lists  The calendar.
     * @param  EventAnswers  $answers  Each event as the calendar answers it.
     * @param  EventAudiences  $audiences  A visitor, as the calendar sees one.
     * @param  EventDays  $days  The organization's days.
     * @param  EventCategoryBook  $categories  A category's name.
     * @param  RegistrationFacts  $registrations  The events a person holds a registration for.
     * @param  EventInstructors  $instructors  The events a person is named on as an instructor.
     * @param  SettingsReader  $settings  The organization's name and the frontend's address.
     */
    public function __construct(
        private EventLists $lists,
        private EventAnswers $answers,
        private EventAudiences $audiences,
        private EventDays $days,
        private EventCategoryBook $categories,
        private RegistrationFacts $registrations,
        private EventInstructors $instructors,
        private SettingsReader $settings,
    ) {}

    /**
     * The public feed, of every category or of one.
     *
     * @param  ?string  $categoryId  Only the events that name this category; null for every event. One
     *                               that names no category holds no event.
     */
    public function publicFeed(?string $categoryId): CalendarFile
    {
        $organization = $this->settings->text(SystemSettings::ORGANIZATION_NAME);
        $category = $categoryId === null ? null : $this->categories->find($categoryId);
        $name = $category === null ? $organization : $organization.': '.$category->name;
        $frontend = rtrim($this->settings->text(SystemSettings::FRONTEND_ADDRESS), '/');
        $entries = [];
        foreach ($this->events($categoryId, false, []) as [$event, $answer]) {
            $page = $frontend === '' || ! $answer->whole ? null : $frontend.self::EVENT_PAGE_PATH.$answer->id->value;
            foreach ($this->entries($event, $answer, $answer->whole ? self::placeOf($answer) : null, $page) as $entry) {
                $entries[] = $entry;
            }
        }

        return new CalendarFile(CalendarFileWriter::write($name, $entries));
    }

    /**
     * A person's private feed: the events they hold a registration for or teach, each once, by titles, times
     * and status alone.
     *
     * @param  Person  $person  Whose feed it is.
     */
    public function personFeed(Person $person): CalendarFile
    {
        $name = $this->settings->text(SystemSettings::ORGANIZATION_NAME).': my events';
        $held = array_values(array_unique([...$this->registrations->heldEventKeys($person), ...$this->instructors->taughtEventKeys($person)]));
        $entries = [];
        if ($held !== []) {
            foreach ($this->events(null, true, $held) as [$event, $answer]) {
                foreach ($this->entries($event, $answer, null, null) as $entry) {
                    $entries[] = $entry;
                }
            }
        }

        return new CalendarFile(CalendarFileWriter::write($name, $entries));
    }

    /**
     * The events of the span, the soonest first, each with the answer a visitor is given of it.
     *
     * @param  ?string  $categoryId  Only the events that name this category; null for any.
     * @param  bool  $own  Whether only the events of {@see $ownKeys} are read, events for members among them.
     * @param  list<int>  $ownKeys  The row keys of the events a person holds a registration for or teaches.
     * @return list<array{0: Event, 1: CalendarEvent}>
     *
     * @throws \LogicException When the calendar refuses a cursor it gave.
     */
    private function events(?string $categoryId, bool $own, array $ownKeys): array
    {
        $today = $this->days->dayOf($this->days->now());
        $filter = new CalendarFilter(EventDays::daysAfter($today, -self::DAYS_BEFORE), EventDays::daysAfter($today, self::DAYS_AFTER), $categoryId, mine: $own);
        $visitor = $this->audiences->viewerOf(Caller::nobody());
        $found = [];
        $cursor = null;
        do {
            $page = $this->lists->calendar($filter, $own, new PageRequest($cursor, PageRequest::MAXIMUM_LIMIT), $ownKeys);
            if ($page instanceof Refusal) {
                throw new \LogicException('The calendar refused a cursor it gave: '.$page->devMessage);
            }
            $events = array_slice($page->items, 0, self::MOST_EVENTS - count($found));
            foreach ($this->answers->calendar($events, $visitor) as $index => $answer) {
                $found[] = [$events[$index], $answer];
            }
            $cursor = $page->nextCursor;
        } while ($cursor !== null && count($found) < self::MOST_EVENTS);

        return $found;
    }

    /**
     * An event's entries: one a meeting that starts in the span, each where its first area is, for an event in
     * areas answered whole.
     *
     * @param  Event  $event  The event.
     * @param  CalendarEvent  $answer  The event as a visitor is given it.
     * @param  ?string  $location  Where it is, in words; null to give none.
     * @param  ?string  $page  The address of its page; null to give none.
     * @return list<CalendarFeedEntry>
     */
    private function entries(Event $event, CalendarEvent $answer, ?string $location, ?string $page): array
    {
        $today = $this->days->dayOf($this->days->now());
        $from = $this->days->startOf(EventDays::daysAfter($today, -self::DAYS_BEFORE));
        $until = $this->days->startOf(EventDays::daysAfter($today, self::DAYS_AFTER + 1));
        $entries = [];
        foreach ($answer->meetings as $index => $meeting) {
            if ($meeting->startsAt < $from || $meeting->startsAt >= $until) {
                continue;
            }
            $firstArea = ($meeting->areas ?? [])[0] ?? null;
            $entries[] = new CalendarFeedEntry(
                $answer->id->value.'-'.($index + 1),
                $answer->title,
                $meeting->startsAt,
                $meeting->endsAt,
                $answer->cancellation !== null,
                $event->updated_at,
                // An event in areas is where each meeting's first area is (EVT-25).
                $location !== null && $firstArea !== null ? $firstArea->area->name : $location,
                $page,
            );
        }

        return $entries;
    }

    /**
     * Where an event answered whole is, in words: its area's name, the words of a place elsewhere, or
     * that it is online, whose link a feed never holds; null for none.
     *
     * @param  CalendarEvent  $answer  The event, answered whole.
     */
    private static function placeOf(CalendarEvent $answer): ?string
    {
        $place = $answer->place;
        if ($place === null) {
            return null;
        }

        return match ($place->type) {
            EventPlaceType::Area => $place->area?->name,
            EventPlaceType::Elsewhere => $place->words,
            EventPlaceType::Online => self::ONLINE,
        };
    }
}
