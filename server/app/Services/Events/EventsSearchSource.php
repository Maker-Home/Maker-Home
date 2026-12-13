<?php

declare(strict_types=1);

namespace App\Services\Events;

use App\Contracts\Authorizer;
use App\Contracts\Events\AreaRepository;
use App\Contracts\Events\CourseRepository;
use App\Contracts\Events\EventCategoryRepository;
use App\Contracts\Search\SearchSource;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\SearchGroup;
use App\Enums\Events\EventAudience;
use App\Enums\Events\EventPlaceType;
use App\Enums\Search\SearchFieldType;
use App\Http\Resources\Calendar\CalendarEvent;
use App\Models\Events\Event;
use App\Models\Events\EventCategoryLink;
use App\Models\Events\EventMeeting;
use App\Support\Api\Caller;
use App\Support\Audit\ChangedRecord;
use App\Support\Documents\MarkdownText;
use App\Support\Events\CalendarViewer;
use App\Support\Search\MarkedText;
use App\Support\Search\SearchCollection;
use App\Support\Search\SearchCondition;
use App\Support\Search\SearchDocument;
use App\Support\Search\SearchField;
use App\Support\Search\SearchHit;
use App\Support\Search\SearchQuery;
use App\Support\Search\SearchResult;
use App\Support\Search\SearchWeight;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * What the events part offers search (docs/design.md ADM-13, D212, EVT-2): the group Events.
 *
 * A document holds what an event is called and what it is about, as its rules give them, a class's from
 * its course: its title, and its description with the names of its course, its area and its categories.
 * What it is about is held twice, the second time only for an event anyone may see whole, so a caller who
 * is given an event for members in its short form never finds it by words that form leaves out. Beside
 * those it holds the facts an ask is kept to: whether it is published, whether it is private, and when
 * its last meeting ends. It never holds the online link, a reason or a person.
 *
 * An admin who may see every event searches them all. Any other person signed in, a member or not,
 * searches the published events that are not private and not over, as the calendar lists them. The lines
 * are the final check, read through the reader of each list as this caller: the admins' answer for an
 * admin who may see every event, where one canceled or over is past; the calendar's answer for anyone
 * else, which gives an event for members short to a caller outside its audience, and gives no event the
 * calendar would not list.
 */
final readonly class EventsSearchSource implements SearchSource
{
    /** The collection's name at the engine. */
    public const string COLLECTION = 'events';

    /** The type of a course, as the audit trail names it: a class takes its title and text from it. */
    private const string COURSE_TYPE = 'course';

    /** The type of the link from a course to a category, as the audit trail names it. */
    private const string COURSE_CATEGORY_LINK_TYPE = 'courseCategoryLink';

    /** The type of an area, as the audit trail names it. */
    private const string AREA_TYPE = 'area';

    /** The type of a category of events, as the audit trail names it. */
    private const string CATEGORY_TYPE = 'eventCategory';

    /** How the first meeting is written in a line. */
    private const string WHEN = 'D j M Y, g:i a';

    /**
     * @param  Authorizer  $permissions  Who may see every event.
     * @param  EventAudiences  $audiences  Whether the caller is a member, and whether they read every event.
     * @param  EventResources  $resources  The calendar's and the admins' answers.
     * @param  EventRepository  $repository  The meetings, and whether an event is over.
     * @param  EventRules  $rules  What each event is, a class's from its course.
     * @param  EventDays  $days  Now, and a moment on the organization's clock.
     * @param  CourseRepository  $courses  The courses' names.
     * @param  AreaRepository  $areas  The areas' names.
     * @param  EventCategoryRepository  $categories  The categories' names.
     * @param  ConnectionResolverInterface  $connections  The links of courses to categories. Its default connection is asked at each call.
     */
    public function __construct(
        private Authorizer $permissions,
        private EventAudiences $audiences,
        private EventResources $resources,
        private EventRepository $repository,
        private EventRules $rules,
        private EventDays $days,
        private CourseRepository $courses,
        private AreaRepository $areas,
        private EventCategoryRepository $categories,
        private ConnectionResolverInterface $connections,
    ) {}

    /**
     * Events.
     */
    #[\Override]
    public function group(): SearchGroup
    {
        return SearchGroup::Events;
    }

    /**
     * The permission its group asks, whose area a personal token its person narrowed must be given for the
     * group to be asked at all (API-18).
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::EventsEventView];
    }

    /**
     * The title and what it is about, searched, and the facts an ask is kept to.
     */
    #[\Override]
    public function collection(): SearchCollection
    {
        return new SearchCollection(self::COLLECTION, [
            SearchField::searchedText('title'),
            new SearchField('about', SearchFieldType::TextList, true, true, false),
            new SearchField('aboutForAnyone', SearchFieldType::TextList, true, true, false),
            SearchField::condition('published', SearchFieldType::Boolean),
            SearchField::condition('private', SearchFieldType::Boolean),
            SearchField::condition('endsAt', SearchFieldType::Integer),
        ]);
    }

    /**
     * An event, its meetings and its categories, and the courses, areas and categories whose names and
     * rules it copies.
     *
     * @return list<string>
     */
    #[\Override]
    public function watches(): array
    {
        return [
            (new Event)->getAuditRecordType(),
            (new EventMeeting)->getAuditRecordType(),
            (new EventCategoryLink)->getAuditRecordType(),
            self::COURSE_TYPE,
            self::COURSE_CATEGORY_LINK_TYPE,
            self::AREA_TYPE,
            self::CATEGORY_TYPE,
        ];
    }

    /**
     * The events a changed record feeds: the event itself, the event of a meeting or a category link,
     * every class of a course, every event in an area, and every event a category names, by itself or
     * through its course. A meeting or a link already removed names no event any more, and its event's
     * document is put right by the catch-up.
     *
     * @param  ChangedRecord  $record  The record.
     * @return list<string>
     */
    #[\Override]
    public function listFedBy(ChangedRecord $record): array
    {
        $events = Event::query();
        switch ($record->type) {
            case (new Event)->getAuditRecordType():
                return [$record->publicId];
            case (new EventMeeting)->getAuditRecordType():
                $events->whereIn('id', EventMeeting::query()->select('event_id')->where('public_id', $record->publicId));

                break;
            case (new EventCategoryLink)->getAuditRecordType():
                $events->whereIn('id', EventCategoryLink::query()->select('event_id')->where('public_id', $record->publicId));

                break;
            case self::COURSE_TYPE:
                $course = $this->courses->find($record->publicId);
                if ($course === null) {
                    return [];
                }
                $events->where('course_id', $course->key);

                break;
            case self::COURSE_CATEGORY_LINK_TYPE:
                $events->whereIn('course_id', $this->connections->connection()->table('course_category_links')->select('course_id')->where('public_id', $record->publicId));

                break;
            case self::AREA_TYPE:
                $area = $this->areas->find($record->publicId);
                if ($area === null) {
                    return [];
                }
                $events->where('place_type', EventPlaceType::Area->value)->whereIn('id', $this->connections->connection()->table('event_meeting_areas')
                    ->join('event_meetings', 'event_meetings.id', '=', 'event_meeting_areas.event_meeting_id')
                    ->select('event_meetings.event_id')
                    ->where('event_meeting_areas.area_id', $area->key));

                break;
            case self::CATEGORY_TYPE:
                $category = $this->categories->find($record->publicId);
                if ($category === null) {
                    return [];
                }
                $events->where(function (Builder $named) use ($category): void {
                    $named->whereIn('id', EventCategoryLink::query()->select('event_id')->where('event_category_id', $category->key))
                        ->orWhereIn('course_id', $this->connections->connection()->table('course_category_links')->select('course_id')->where('event_category_id', $category->key));
                });

                break;
            default:
                return [];
        }

        return array_values(array_map(strval(...), $events->pluck('public_id')->all()));
    }

    /**
     * Every event, drafts and private ones among them, in the byte order of their ids.
     *
     * @param  ?string  $after  The last id of the page before.
     * @param  int  $limit  The most to answer.
     * @return list<string>
     */
    #[\Override]
    public function listIds(?string $after, int $limit): array
    {
        $query = Event::query()->orderByRaw('public_id collate "C"')->limit($limit);
        if ($after !== null) {
            $query->whereRaw('public_id collate "C" > ?', [$after]);
        }

        return array_values(array_map(strval(...), $query->pluck('public_id')->all()));
    }

    /**
     * Each event as its rules give it now, with the names it copies, in a few reads for them all.
     *
     * @param  list<string>  $ids  The ids.
     * @return list<SearchDocument>
     */
    #[\Override]
    public function getDocuments(array $ids): array
    {
        $events = $this->events($ids);
        if ($events === []) {
            return [];
        }
        $rules = $this->rules->of($events);
        $meetings = $this->repository->meetingsOf($events);
        $meetingAreas = $this->repository->meetingAreasOf($events);
        $areaKeys = [];
        $courseKeys = [];
        $categoryKeys = [];
        // The areas each event's meetings name, each once, in the order first named (EVT-25).
        $named = [];
        foreach ($events as $event) {
            $named[$event->id] = [];
            if ($event->place_type === EventPlaceType::Area) {
                foreach ($meetings[$event->id] ?? [] as $meeting) {
                    foreach ($meetingAreas[$meeting->id] ?? [] as $area) {
                        $named[$event->id][$area->areaKey] = $area->areaKey;
                        $areaKeys[$area->areaKey] = true;
                    }
                }
            }
            if ($event->course_id !== null) {
                $courseKeys[$event->course_id] = true;
            }
            foreach ($rules[$event->id]->categoryKeys as $key) {
                $categoryKeys[$key] = true;
            }
        }
        $areas = $this->areas->getByKeys(array_keys($areaKeys));
        $courses = $this->courses->getByKeys(array_keys($courseKeys));
        $categories = $this->categories->getByKeys(array_keys($categoryKeys));
        $documents = [];
        foreach ($events as $event) {
            $set = $rules[$event->id];
            $about = [];
            $text = MarkdownText::plain($set->description);
            if ($text !== '') {
                $about[] = $text;
            }
            if ($event->course_id !== null && isset($courses[$event->course_id])) {
                $about[] = $courses[$event->course_id]->name;
            }
            foreach ($named[$event->id] as $key) {
                if (isset($areas[$key])) {
                    $about[] = $areas[$key]->name;
                }
            }
            foreach ($set->categoryKeys as $key) {
                if (isset($categories[$key])) {
                    $about[] = $categories[$key]->name;
                }
            }
            $endsAt = 0;
            foreach ($meetings[$event->id] ?? [] as $meeting) {
                $endsAt = max($endsAt, $meeting->ends_at->getTimestamp());
            }
            $documents[] = new SearchDocument($event->public_id, [
                'title' => $set->title,
                'about' => $about,
                'aboutForAnyone' => $set->whoCanCome->audience === EventAudience::Everyone ? $about : [],
                'published' => $event->published_at !== null,
                'private' => (bool) $event->private,
                'endsAt' => $endsAt,
            ]);
        }

        return $documents;
    }

    /**
     * Every event by all it holds for an admin who may see every one. For anyone else signed in, the
     * published events that are not private and not over, by their title, and by what they are about
     * where the caller is given them whole; nothing for a caller with no person.
     *
     * @param  Caller  $caller  Who asked.
     * @param  string  $words  The words.
     * @param  int  $limit  The most to ask for.
     * @param  int  $offset  The place to start from.
     */
    #[\Override]
    public function getQuery(Caller $caller, string $words, int $limit, int $offset): ?SearchQuery
    {
        if ($this->seesAll($caller)) {
            return new SearchQuery($this->collection(), $words, [new SearchWeight('title', 2), new SearchWeight('about')], [], $limit, $offset);
        }
        if ($caller->personId === null) {
            return null;
        }
        $about = $this->audiences->viewerOf($caller)->isMember() ? 'about' : 'aboutForAnyone';

        return new SearchQuery($this->collection(), $words, [new SearchWeight('title', 2), new SearchWeight($about)], [
            SearchCondition::equals('published', true),
            SearchCondition::equals('private', false),
            SearchCondition::above('endsAt', $this->days->now()->getTimestamp()),
        ], $limit, $offset);
    }

    /**
     * A line for each event found as the caller's own list gives it now: the title, the first meeting,
     * the place where the caller is given it, and the mark of a canceling.
     *
     * @param  Caller  $caller  Who asked.
     * @param  list<SearchHit>  $hits  The hits.
     * @return list<SearchResult>
     */
    #[\Override]
    public function listLines(Caller $caller, array $hits): array
    {
        if ($hits === []) {
            return [];
        }
        $events = $this->events(array_map(static fn (SearchHit $hit): string => $hit->id, $hits));
        $all = $this->seesAll($caller);
        if (! $all && $caller->personId === null) {
            return [];
        }
        $viewer = $this->audiences->viewerOf($caller);
        $resources = $all ? $this->forAdmins($events, $viewer, $this->audiences->readsEveryEvent($caller)) : $this->onCalendar($events, $viewer);
        $lines = [];
        foreach ($hits as $hit) {
            $answer = $resources[$hit->id] ?? null;
            if ($answer === null) {
                continue;
            }
            $lines[] = new SearchResult($hit->id, MarkedText::marking($answer->title, $hit->matched['title'] ?? []), $this->detail($answer), $all && ($answer->cancellation !== null || $answer->over === true));
        }

        return $lines;
    }

    /**
     * Whether the caller may see every event.
     *
     * @param  Caller  $caller  Who asked.
     */
    private function seesAll(Caller $caller): bool
    {
        return $this->permissions->checkAllRecords($caller, Permission::EventsEventView) === true;
    }

    /**
     * The events of some ids, in one read.
     *
     * @param  list<string>  $ids  The public ids.
     * @return list<Event>
     */
    private function events(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return array_values(Event::query()->whereIn('public_id', $ids)->orderBy('id')->get()->all());
    }

    /**
     * The admins' answers of some events, by their ids, as the list of events gives them to the caller: each
     * whole, with the facts that manage it, to a caller who reads every event, and as the calendar answers
     * it to any other.
     *
     * @param  list<Event>  $events  The events.
     * @param  CalendarViewer  $viewer  Who reads them.
     * @param  bool  $everyEvent  Whether the caller reads every event.
     * @return array<string, CalendarEvent>
     */
    private function forAdmins(array $events, CalendarViewer $viewer, bool $everyEvent): array
    {
        $resources = [];
        foreach ($events === [] ? [] : $this->resources->calendar($events, $viewer, everyEvent: $everyEvent) as $answer) {
            $resources[$answer->id->value] = $answer;
        }

        return $resources;
    }

    /**
     * The calendar's answers of the events among some that the calendar lists: published, not private,
     * with a meeting and not over, by their ids.
     *
     * @param  list<Event>  $events  The events.
     * @param  CalendarViewer  $viewer  Who reads them.
     * @return array<string, CalendarEvent>
     */
    private function onCalendar(array $events, CalendarViewer $viewer): array
    {
        $meetings = $this->repository->meetingsOf($events);
        $listed = array_values(array_filter($events, fn (Event $event): bool => $event->published_at !== null && ! $event->private
            && ($meetings[$event->id] ?? []) !== [] && ! $this->repository->isOver($meetings[$event->id])));
        $resources = [];
        foreach ($listed === [] ? [] : $this->resources->calendar($listed, $viewer) as $answer) {
            $resources[$answer->id->value] = $answer;
        }

        return $resources;
    }

    /**
     * What a line says beside an event's title: its first meeting, its place where the answer gives it,
     * and whether it is canceled.
     *
     * @param  CalendarEvent  $answer  The event as the caller's list gives it.
     */
    private function detail(CalendarEvent $answer): ?MarkedText
    {
        $parts = [];
        if ($answer->meetings !== []) {
            $parts[] = $this->days->local($answer->meetings[0]->startsAt)->format(self::WHEN);
        }
        $place = match ($answer->place?->type) {
            null => null,
            EventPlaceType::Area => $answer->place->area?->name,
            EventPlaceType::Online => 'Online',
            EventPlaceType::Elsewhere => $answer->place->words,
        };
        if ($place !== null && $place !== '') {
            $parts[] = $place;
        }
        if ($answer->cancellation !== null) {
            $parts[] = 'Canceled';
        }

        return $parts === [] ? null : new MarkedText(implode(' · ', $parts));
    }
}
