<?php

declare(strict_types=1);

namespace App\Services\Sessions;

use App\Contracts\Authorizer;
use App\Contracts\Search\SearchSource;
use App\Contracts\Sessions\AreaRepository;
use App\Contracts\Sessions\CategoryRepository;
use App\Contracts\Sessions\ProgramRepository;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\SearchGroup;
use App\Enums\Search\SearchFieldType;
use App\Enums\Sessions\ProgramAudience;
use App\Enums\Sessions\SessionPlaceType;
use App\Http\Resources\Calendar\Session as SessionResource;
use App\Models\Sessions\Session;
use App\Models\Sessions\SessionArea;
use App\Support\Api\Caller;
use App\Support\Audit\ChangedRecord;
use App\Support\Documents\MarkdownText;
use App\Support\Search\MarkedText;
use App\Support\Search\SearchCollection;
use App\Support\Search\SearchCondition;
use App\Support\Search\SearchDocument;
use App\Support\Search\SearchField;
use App\Support\Search\SearchHit;
use App\Support\Search\SearchQuery;
use App\Support\Search\SearchResult;
use App\Support\Search\SearchWeight;
use App\Support\Sessions\CalendarViewer;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * What the events part offers search (docs/design.md ADM-13, D212, EVT-2): the group Events.
 *
 * A document holds what an event is called and what it is about, as its rules give them, a class's from
 * its program: its title, and its description with the names of its program, its area and its categories.
 * What it is about is held twice, the second time only for a session anyone may see whole, so a caller who
 * is given a session for members in its short form never finds it by words that form leaves out. Beside
 * those it holds the facts an ask is kept to: whether it is published, whether it is private, and when
 * it ends. It never holds the online link, a reason or a person.
 *
 * An admin who may see every session searches them all. Any other person signed in, a member or not,
 * searches the published sessions that are not private and not over, as the calendar lists them. The lines
 * are the final check, read through the reader of each list as this caller: the admins' answer for an
 * admin who may see every session, where one canceled or over is past; the calendar's answer for anyone
 * else, which gives a session for members short to a caller outside its audience, and gives no session the
 * calendar would not list.
 */
final readonly class SessionsSearchSource implements SearchSource
{
    /** The collection's name at the engine. */
    public const string COLLECTION = 'sessions';

    /** The type of a program, as the audit trail names it: a class takes its title and text from it. */
    private const string PROGRAM_TYPE = 'program';

    /** The type of the link from a program to a category, as the audit trail names it. */
    private const string PROGRAM_CATEGORY_LINK_TYPE = 'programCategory';

    /** The type of an area, as the audit trail names it. */
    private const string AREA_TYPE = 'area';

    /** The type of a category of sessions, as the audit trail names it. */
    private const string CATEGORY_TYPE = 'category';

    /** How a session's start is written in a line. */
    private const string WHEN = 'D j M Y, g:i a';

    /**
     * @param  Authorizer  $permissions  Who may see every session.
     * @param  ProgramAudiences  $audiences  Whether the caller is a member, and whether they read every session.
     * @param  SessionResources  $resources  The calendar's and the admins' answers.
     * @param  SessionRepository  $repository  The areas each session books, and whether a session is over.
     * @param  SessionRules  $rules  What each event is, a class's from its program.
     * @param  SessionDays  $days  Now, and a moment on the organization's clock.
     * @param  ProgramRepository  $programs  The programs' names.
     * @param  AreaRepository  $areas  The areas' names.
     * @param  CategoryRepository  $categories  The categories' names.
     * @param  ConnectionResolverInterface  $connections  The links of programs to categories. Its default connection is asked at each call.
     */
    public function __construct(
        private Authorizer $permissions,
        private ProgramAudiences $audiences,
        private SessionResources $resources,
        private SessionRepository $repository,
        private SessionRules $rules,
        private SessionDays $days,
        private ProgramRepository $programs,
        private AreaRepository $areas,
        private CategoryRepository $categories,
        private ConnectionResolverInterface $connections,
    ) {}

    /**
     * Sessions.
     */
    #[\Override]
    public function group(): SearchGroup
    {
        return SearchGroup::Sessions;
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
        return [Permission::EventsSessionView];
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
     * A session, the areas it books, and the programs, their categories, the areas and the categories whose
     * names and rules it reads.
     *
     * @return list<string>
     */
    #[\Override]
    public function watches(): array
    {
        return [
            (new Session)->getAuditRecordType(),
            (new SessionArea)->getAuditRecordType(),
            self::PROGRAM_TYPE,
            self::PROGRAM_CATEGORY_LINK_TYPE,
            self::AREA_TYPE,
            self::CATEGORY_TYPE,
        ];
    }

    /**
     * The sessions a changed record feeds: the session itself, the session of a booked area, every session
     * of a program, every session in an area, and every session of a program a category names. A booked area
     * or a link already removed names no session any more, and its session's document is put right by the
     * catch-up.
     *
     * @param  ChangedRecord  $record  The record.
     * @return list<string>
     */
    #[\Override]
    public function listFedBy(ChangedRecord $record): array
    {
        $sessions = Session::query();
        switch ($record->type) {
            case (new Session)->getAuditRecordType():
                return [$record->publicId];
            case (new SessionArea)->getAuditRecordType():
                $sessions->whereIn('id', SessionArea::query()->select('session_id')->where('public_id', $record->publicId));

                break;
            case self::PROGRAM_TYPE:
                $program = $this->programs->find($record->publicId);
                if ($program === null) {
                    return [];
                }
                $sessions->where('program_id', $program->key);

                break;
            case self::PROGRAM_CATEGORY_LINK_TYPE:
                $sessions->whereIn('program_id', $this->connections->connection()->table('program_categories')->select('program_id')->where('public_id', $record->publicId));

                break;
            case self::AREA_TYPE:
                $area = $this->areas->find($record->publicId);
                if ($area === null) {
                    return [];
                }
                $sessions->where('place_type', SessionPlaceType::Area->value)->whereIn('id', $this->connections->connection()->table('session_areas')
                    ->select('session_areas.session_id')
                    ->where('session_areas.area_id', $area->key));

                break;
            case self::CATEGORY_TYPE:
                $category = $this->categories->find($record->publicId);
                if ($category === null) {
                    return [];
                }
                $sessions->whereIn('program_id', $this->connections->connection()->table('program_categories')->select('program_id')->where('category_id', $category->key));

                break;
            default:
                return [];
        }

        return array_values(array_map(strval(...), $sessions->pluck('public_id')->all()));
    }

    /**
     * Every session, drafts and private ones among them, in the byte order of their ids.
     *
     * @param  ?string  $after  The last id of the page before.
     * @param  int  $limit  The most to answer.
     * @return list<string>
     */
    #[\Override]
    public function listIds(?string $after, int $limit): array
    {
        $query = Session::query()->orderByRaw('public_id collate "C"')->limit($limit);
        if ($after !== null) {
            $query->whereRaw('public_id collate "C" > ?', [$after]);
        }

        return array_values(array_map(strval(...), $query->pluck('public_id')->all()));
    }

    /**
     * Each session as its rules give it now, with the names it copies, in a few reads for them all.
     *
     * @param  list<string>  $ids  The ids.
     * @return list<SearchDocument>
     */
    #[\Override]
    public function getDocuments(array $ids): array
    {
        $sessions = $this->events($ids);
        if ($sessions === []) {
            return [];
        }
        $rules = $this->rules->of($sessions);
        $booked = $this->repository->areasOf($sessions);
        $areaKeys = [];
        $programKeys = [];
        $categoryKeys = [];
        // The areas each session books, each once, in the order first named (EVT-25).
        $named = [];
        foreach ($sessions as $session) {
            $named[$session->id] = [];
            if ($session->place_type === SessionPlaceType::Area) {
                foreach ($booked[$session->id] ?? [] as $area) {
                    $named[$session->id][$area->areaKey] = $area->areaKey;
                    $areaKeys[$area->areaKey] = true;
                }
            }
            $programKeys[$session->program_id] = true;
            foreach ($rules[$session->id]->categoryKeys as $key) {
                $categoryKeys[$key] = true;
            }
        }
        $areas = $this->areas->getByKeys(array_keys($areaKeys));
        $programs = $this->programs->getByKeys(array_keys($programKeys));
        $categories = $this->categories->getByKeys(array_keys($categoryKeys));
        $documents = [];
        foreach ($sessions as $session) {
            $set = $rules[$session->id];
            $about = [];
            $text = MarkdownText::plain($set->description);
            if ($text !== '') {
                $about[] = $text;
            }
            if (isset($programs[$session->program_id])) {
                $about[] = $programs[$session->program_id]->name;
            }
            foreach ($named[$session->id] as $key) {
                if (isset($areas[$key])) {
                    $about[] = $areas[$key]->name;
                }
            }
            foreach ($set->categoryKeys as $key) {
                if (isset($categories[$key])) {
                    $about[] = $categories[$key]->name;
                }
            }
            $endsAt = $session->ends_at->getTimestamp();
            $documents[] = new SearchDocument($session->public_id, [
                'title' => $set->title,
                'about' => $about,
                'aboutForAnyone' => $set->whoCanCome->audience === ProgramAudience::Everyone ? $about : [],
                'published' => $session->published_at !== null,
                'private' => (bool) $session->private,
                'endsAt' => $endsAt,
            ]);
        }

        return $documents;
    }

    /**
     * Every session by all it holds for an admin who may see every one. For anyone else signed in, the
     * published sessions that are not private and not over, by their title, and by what they are about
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
     * A line for each session found as the caller's own list gives it now: the title, its start,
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
        $sessions = $this->events(array_map(static fn (SearchHit $hit): string => $hit->id, $hits));
        $all = $this->seesAll($caller);
        if (! $all && $caller->personId === null) {
            return [];
        }
        $viewer = $this->audiences->viewerOf($caller);
        $resources = $all ? $this->forAdmins($sessions, $viewer, $this->audiences->readsEverySession($caller)) : $this->onCalendar($sessions, $viewer);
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
     * Whether the caller may see every session.
     *
     * @param  Caller  $caller  Who asked.
     */
    private function seesAll(Caller $caller): bool
    {
        return $this->permissions->checkAllRecords($caller, Permission::EventsSessionView) === true;
    }

    /**
     * The sessions of some ids, in one read.
     *
     * @param  list<string>  $ids  The public ids.
     * @return list<Session>
     */
    private function events(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return array_values(Session::query()->whereIn('public_id', $ids)->orderBy('id')->get()->all());
    }

    /**
     * The admins' answers of some sessions, by their ids, as the list of sessions gives them to the caller: each
     * whole, with the facts that manage it, to a caller who reads every session, and as the calendar answers
     * it to any other.
     *
     * @param  list<Session>  $sessions  The sessions.
     * @param  CalendarViewer  $viewer  Who reads them.
     * @param  bool  $everySession  Whether the caller reads every session.
     * @return array<string, SessionResource>
     */
    private function forAdmins(array $sessions, CalendarViewer $viewer, bool $everySession): array
    {
        $resources = [];
        foreach ($sessions === [] ? [] : $this->resources->calendar($sessions, $viewer, everySession: $everySession) as $answer) {
            $resources[$answer->id->value] = $answer;
        }

        return $resources;
    }

    /**
     * The calendar's answers of the sessions among some that the calendar lists: published, not private
     * and not over, by their ids.
     *
     * @param  list<Session>  $sessions  The sessions.
     * @param  CalendarViewer  $viewer  Who reads them.
     * @return array<string, SessionResource>
     */
    private function onCalendar(array $sessions, CalendarViewer $viewer): array
    {
        $listed = array_values(array_filter($sessions, fn (Session $session): bool => $session->published_at !== null && ! $session->private && ! $this->repository->isOver($session)));
        $resources = [];
        foreach ($listed === [] ? [] : $this->resources->calendar($listed, $viewer) as $answer) {
            $resources[$answer->id->value] = $answer;
        }

        return $resources;
    }

    /**
     * What a line says beside a session's title: its start, its place where the answer gives it,
     * and whether it is canceled.
     *
     * @param  SessionResource  $answer  The session as the caller's list gives it.
     */
    private function detail(SessionResource $answer): MarkedText
    {
        $parts = [$this->days->local($answer->startsAt)->format(self::WHEN)];
        $place = match ($answer->place?->type) {
            null => null,
            SessionPlaceType::Area => $answer->place->area?->name,
            SessionPlaceType::Online => 'Online',
            SessionPlaceType::Elsewhere => $answer->place->words,
        };
        if ($place !== null && $place !== '') {
            $parts[] = $place;
        }
        if ($answer->cancellation !== null) {
            $parts[] = 'Canceled';
        }

        return new MarkedText(implode(' · ', $parts));
    }
}
