<?php

declare(strict_types=1);

namespace App\Services\CalendarFeeds;

use App\Contracts\Sessions\CategoryRepository;
use App\Contracts\Sessions\RegistrationDetails;
use App\Contracts\SettingsReader;
use App\Enums\Sessions\SessionPlaceType;
use App\Http\Resources\Calendar\Session as SessionResource;
use App\Http\Resources\CalendarFeeds\CalendarFile;
use App\Models\People\Person;
use App\Models\Sessions\Session;
use App\Services\Sessions\ProgramAudiences;
use App\Services\Sessions\SessionDays;
use App\Services\Sessions\SessionInstructors;
use App\Services\Sessions\SessionLists;
use App\Services\Sessions\SessionResources;
use App\Services\SignInPages\FrontendHome;
use App\Support\Api\Caller;
use App\Support\Api\PageRequest;
use App\Support\CalendarFeeds\CalendarFeedEntry;
use App\Support\CalendarFeeds\CalendarFileWriter;
use App\Support\FrontendLinks;
use App\Support\FrontendPaths;
use App\Support\Refusal;
use App\Support\Sessions\CalendarFilter;
use App\Support\System\SystemSettings;

/**
 * What the calendar feeds hold (docs/design.md EVT-14, API-23, EVT-2, EVT-26, D216): the sessions of the
 * calendar from {@see DAYS_BEFORE} days back to {@see DAYS_AFTER} ahead, days where the organization is, one
 * entry a session that starts in that span, read through the calendar's own list and answers and nothing
 * of the events part's records directly.
 *
 * The public feed holds the published sessions as a visitor's calendar gives them, filtered by category
 * where asked: each session's title, times, status, place and the address of the session's page, and an
 * session for members its title, times and status alone. The private feed holds the sessions the person holds
 * a registration for that is not canceled or is named on as an instructor, each once, for members ones
 * included, by their titles, times and status alone, and nothing that says which are taught. A draft and a private session are in neither, and a canceled session is marked so until it is over,
 * as the calendar lists it.
 *
 * An entry's id is the session's id, so a calendar program updates a session in place on each fetch. Each feed holds at most {@see MOST_EVENTS}
 * sessions, the soonest first, so one call costs a bounded number of pages.
 */
final readonly class CalendarFeedFiles
{
    /** How many days back the span starts. */
    public const int DAYS_BEFORE = 30;

    /** How many days ahead the span ends. */
    public const int DAYS_AFTER = 366;

    /** The most sessions one feed holds. */
    public const int MOST_EVENTS = 1000;

    /** The path of the frontend's page of a session, before its id. */
    public const string EVENT_PAGE_PATH = FrontendPaths::SESSION;

    /** What a place online is called in a feed. */
    private const string ONLINE = 'Online';

    /**
     * @param  SessionLists  $lists  The calendar.
     * @param  SessionResources  $resources  Each session as the calendar answers it.
     * @param  ProgramAudiences  $audiences  A visitor, as the calendar sees one.
     * @param  SessionDays  $days  The organization's days.
     * @param  CategoryRepository  $categories  A category's name.
     * @param  RegistrationDetails  $registrations  The sessions a person holds a registration for.
     * @param  SessionInstructors  $instructors  The sessions a person is named on as an instructor.
     * @param  SettingsReader  $settings  The organization's name.
     * @param  FrontendHome  $frontendHome  The first-party frontend on file, whose origin a link is made from.
     */
    public function __construct(
        private SessionLists $lists,
        private SessionResources $resources,
        private ProgramAudiences $audiences,
        private SessionDays $days,
        private CategoryRepository $categories,
        private RegistrationDetails $registrations,
        private SessionInstructors $instructors,
        private SettingsReader $settings,
        private FrontendHome $frontendHome,
    ) {}

    /**
     * The public feed, of every category or of one.
     *
     * @param  ?string  $categoryId  Only the sessions that name this category; null for every session. One
     *                               that names no category holds no session.
     */
    public function publicFeed(?string $categoryId): CalendarFile
    {
        $organization = $this->settings->text(SystemSettings::ORGANIZATION_NAME);
        $category = $categoryId === null ? null : $this->categories->find($categoryId);
        $name = $category === null ? $organization : $organization.': '.$category->name;
        $frontend = FrontendLinks::of($this->frontendHome);
        $entries = [];
        foreach ($this->events($categoryId, false, []) as [$session, $answer]) {
            $page = ! $frontend->isSet() || ! $answer->whole ? null : $frontend->to(self::EVENT_PAGE_PATH.$answer->id->value);
            foreach ($this->entries($session, $answer, $answer->whole ? self::placeOf($answer) : null, $page) as $entry) {
                $entries[] = $entry;
            }
        }

        return new CalendarFile(CalendarFileWriter::write($name, $entries));
    }

    /**
     * A person's private feed: the sessions they hold a registration for or teach, each once, by titles, times
     * and status alone.
     *
     * @param  Person  $person  Whose feed it is.
     */
    public function personFeed(Person $person): CalendarFile
    {
        $name = $this->settings->text(SystemSettings::ORGANIZATION_NAME).': my events';
        $held = array_values(array_unique([...$this->registrations->listRegisteredSessionKeys($person), ...$this->instructors->taughtSessionKeys($person)]));
        $entries = [];
        if ($held !== []) {
            foreach ($this->events(null, true, $held) as [$session, $answer]) {
                foreach ($this->entries($session, $answer, null, null) as $entry) {
                    $entries[] = $entry;
                }
            }
        }

        return new CalendarFile(CalendarFileWriter::write($name, $entries));
    }

    /**
     * The sessions of the span, the soonest first, each with the answer a visitor is given of it.
     *
     * @param  ?string  $categoryId  Only the sessions that name this category; null for any.
     * @param  bool  $own  Whether only the sessions of {@see $ownKeys} are read, sessions for members among them.
     * @param  list<int>  $ownKeys  The row keys of the sessions a person holds a registration for or teaches.
     * @return list<array{0: Session, 1: SessionResource}>
     *
     * @throws \LogicException When the calendar refuses a cursor it gave.
     */
    private function events(?string $categoryId, bool $own, array $ownKeys): array
    {
        $today = $this->days->dayOf($this->days->now());
        $filter = new CalendarFilter(SessionDays::daysAfter($today, -self::DAYS_BEFORE), SessionDays::daysAfter($today, self::DAYS_AFTER), $categoryId, mine: $own);
        $visitor = $this->audiences->viewerOf(Caller::nobody());
        $found = [];
        $cursor = null;
        do {
            $page = $this->lists->calendar($filter, $own, new PageRequest($cursor, PageRequest::MAXIMUM_LIMIT), $ownKeys);
            if ($page instanceof Refusal) {
                throw new \LogicException('The calendar refused a cursor it gave: '.$page->devMessage);
            }
            $sessions = array_slice($page->items, 0, self::MOST_EVENTS - count($found));
            foreach ($this->resources->calendar($sessions, $visitor) as $index => $answer) {
                $found[] = [$sessions[$index], $answer];
            }
            $cursor = $page->nextCursor;
        } while ($cursor !== null && count($found) < self::MOST_EVENTS);

        return $found;
    }

    /**
     * A session's entry where it starts in the span, where its first area is, for a session in areas answered
     * whole; none where it starts outside the span.
     *
     * @param  Session  $session  The session.
     * @param  SessionResource  $answer  The session as a visitor is given it.
     * @param  ?string  $location  Where it is, in words; null to give none.
     * @param  ?string  $page  The address of its page; null to give none.
     * @return list<CalendarFeedEntry>
     */
    private function entries(Session $session, SessionResource $answer, ?string $location, ?string $page): array
    {
        $today = $this->days->dayOf($this->days->now());
        $from = $this->days->startOf(SessionDays::daysAfter($today, -self::DAYS_BEFORE));
        $until = $this->days->startOf(SessionDays::daysAfter($today, self::DAYS_AFTER + 1));
        if ($answer->startsAt < $from || $answer->startsAt >= $until) {
            return [];
        }
        $firstArea = ($answer->areas ?? [])[0] ?? null;

        return [new CalendarFeedEntry(
            $answer->id->value,
            $answer->title,
            $answer->startsAt,
            $answer->endsAt,
            $answer->cancellation !== null,
            $session->updated_at,
            // A session in areas is where its first area is (EVT-25).
            $location !== null && $firstArea !== null ? $firstArea->area->name : $location,
            $page,
        )];
    }

    /**
     * Where a session answered whole is, in words: its area's name, the words of a place elsewhere, or
     * that it is online, whose link a feed never holds; null for none.
     *
     * @param  SessionResource  $answer  The session, answered whole.
     */
    private static function placeOf(SessionResource $answer): ?string
    {
        $place = $answer->place;
        if ($place === null) {
            return null;
        }

        return match ($place->type) {
            SessionPlaceType::Area => $place->area?->name,
            SessionPlaceType::Elsewhere => $place->words,
            SessionPlaceType::Online => self::ONLINE,
        };
    }
}
