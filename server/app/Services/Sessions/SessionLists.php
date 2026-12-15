<?php

declare(strict_types=1);

namespace App\Services\Sessions;

use App\Contracts\People\PersonRepository;
use App\Contracts\Sessions\AreaRepository;
use App\Contracts\Sessions\CategoryRepository;
use App\Contracts\Sessions\ComingSessionCounts;
use App\Contracts\Sessions\ProgramRepository;
use App\Enums\Sessions\ProgramAudience;
use App\Enums\Sessions\SessionPlaceType;
use App\Enums\Sessions\SessionRegistration;
use App\Enums\Sessions\SessionState;
use App\Models\Programs\Program;
use App\Models\Sessions\Session;
use App\Services\TeachingOffers\TeacherNeeds;
use App\Support\Api\CursorPager;
use App\Support\Api\Neighbors;
use App\Support\Api\Page as ListPage;
use App\Support\Api\PageRequest;
use App\Support\Refusal;
use App\Support\Sessions\CalendarFilter;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * The lists of sessions (docs/design.md EVT-2, ADM-1, API-5): the calendar, and every session for the admins.
 *
 * The calendar holds the published sessions that start on a day of the span, a day where the organization is
 * ({@see SessionDays}), so a session late in the evening there is on that evening's day whatever the day is
 * in UTC. Each session is listed once, in the order of its start, so two pages neither repeat nor skip one. A class is listed under its
 * program's categories and for its program's audience (R570). A canceled session is listed,
 * marked, until it is over. An event for members is listed to a member, and to anyone else only where
 * the list is filtered on nothing but what its short form gives, the span of days, whether it is still to
 * come and a class's program, which anyone reads (API-5, R402, EVT-17): a filter by category, type, free or
 * how a person comes, or of the caller's own, leaves it out for them. A draft and a private session are on no calendar. Asked for states,
 * the list keeps the sessions in them, and lists drafts and private sessions to a caller who reads every session
 * alone. Without a span, a session is placed by its start.
 *
 * It also counts the coming sessions that name each category, as every caller sees them whole
 * ({@see ComingSessionCounts}).
 */
final readonly class SessionLists implements ComingSessionCounts
{
    /** How a moment is written into a query, with its microseconds and its offset. */
    private const string MOMENT = 'Y-m-d H:i:s.uP';

    /**
     * @param  ConnectionResolverInterface  $connections  The records. Its default connection is asked at each call.
     * @param  CursorPager  $pager  Pages the lists.
     * @param  SessionRepository  $repository  The sessions a page names.
     * @param  SessionDays  $days  The organization's days.
     * @param  CategoryRepository  $categories  A category asked for by its id.
     * @param  ProgramRepository  $programs  A program asked for by its id.
     * @param  AreaRepository  $areas  An area asked for by its id.
     * @param  PersonRepository  $people  A person who teaches, asked for by their id.
     * @param  TeacherNeeds  $needs  The classes that need a teacher.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private CursorPager $pager,
        private SessionRepository $repository,
        private SessionDays $days,
        private CategoryRepository $categories,
        private ProgramRepository $programs,
        private AreaRepository $areas,
        private PersonRepository $people,
        private TeacherNeeds $needs,
    ) {}

    /**
     * One page of the list of sessions: without a state, the calendar; with states, the sessions in one of
     * them, drafts and private sessions for a caller who reads every session alone.
     *
     * @param  CalendarFilter  $filter  The span, the states and the filters.
     * @param  bool  $members  Whether the caller is a member, who sees the sessions for members whole; anyone
     *                         else is given them in the short form, and only where the filter asks
     *                         nothing that form leaves out.
     * @param  PageRequest  $request  The page of the list asked for.
     * @param  list<int>  $ownKeys  For a filter of the caller's own, the row keys of the sessions they hold a
     *                              registration for, as the registrations part answers them; none for a
     *                              caller nobody signed in.
     * @param  bool  $everySession  Whether the caller reads every session: they are listed drafts and private
     *                              sessions where a state asks for them, and every session whole.
     * @return ListPage<Session>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function calendar(CalendarFilter $filter, bool $members, PageRequest $request, array $ownKeys = [], bool $everySession = false): ListPage|Refusal
    {
        $inner = $this->calendarSessions($filter, $members, $ownKeys, $everySession);
        if ($inner === null) {
            return ListPage::empty($request);
        }

        return $this->paged($this->starts($inner), $request);
    }

    /**
     * How many coming events name each of some categories: published, not private, not canceled, for
     * everyone by their own audience or their program's, not yet over by the server's clock,
     * each named by its own categories or, for a class that follows its program, its program's (R570).
     *
     * @param  list<int>  $categoryKeys  The categories' row keys.
     * @return array<int, int> By the categories' row keys, every key given among them.
     */
    #[\Override]
    public function countByCategory(array $categoryKeys): array
    {
        if ($categoryKeys === []) {
            return [];
        }
        $now = CarbonImmutable::instance($this->days->now())->format(self::MOMENT);
        $connection = $this->connections->connection();
        $shown = static function (QueryBuilder $sessions) use ($now): void {
            $sessions->whereNotNull('sessions.published_at')->where('sessions.private', false)->whereNull('sessions.canceled_at')
                ->where(static function (QueryBuilder $forThem): void {
                    self::forAudiences($forThem, [ProgramAudience::Everyone->value]);
                })
                ->where('sessions.ends_at', '>', $now);
        };
        $ofProgram = $connection->table('sessions')
            ->join('program_categories', 'program_categories.program_id', '=', 'sessions.program_id')
            ->whereIn('program_categories.category_id', $categoryKeys)
            ->select(['program_categories.category_id as category_id', 'sessions.id as session_id']);
        $shown($ofProgram);
        $counts = array_fill_keys($categoryKeys, 0);
        $rows = $connection->table($ofProgram, 'named')
            ->groupBy('named.category_id')
            ->select(['named.category_id', $connection->raw('count(distinct named.session_id) as sessions')])
            ->get();
        foreach ($rows as $row) {
            if (is_numeric($row->category_id ?? null) && is_numeric($row->sessions ?? null)) {
                $counts[(int) $row->category_id] = (int) $row->sessions;
            }
        }

        return $counts;
    }

    /**
     * Where a session stands in the list of sessions a filter keeps (docs/design.md ADM-1, R526), as
     * {@see calendar()} lists them to the same caller: the sessions on either side, its place and the total.
     * It is placed by its start, whether or not the filter keeps it now.
     *
     * @param  CalendarFilter  $filter  The span, the states and the filters.
     * @param  Session  $session  The session.
     * @param  bool  $members  Whether the caller is a member, as {@see calendar()} takes it.
     * @param  list<int>  $ownKeys  For a filter of the caller's own, the row keys of the sessions they hold a registration for.
     * @param  bool  $everySession  Whether the caller reads every session.
     * @return Neighbors<Session>
     */
    public function calendarNeighbors(CalendarFilter $filter, Session $session, bool $members, array $ownKeys = [], bool $everySession = false): Neighbors
    {
        $inner = $this->calendarSessions($filter, $members, $ownKeys, $everySession);
        if ($inner === null) {
            return Neighbors::none();
        }
        $row = $this->connections->connection()->table('sessions')
            ->where('sessions.id', $session->id)
            ->select(['sessions.id as session_id', 'sessions.starts_at as starts'])
            ->first();
        if (! $row instanceof \stdClass) {
            return Neighbors::none();
        }
        $placed = $this->pager->neighbors($this->ordered($this->starts($inner)), $row);
        $keys = [];
        foreach ([$placed->previous, $placed->next] as $beside) {
            if ($beside instanceof \stdClass && is_numeric($beside->session_id ?? null)) {
                $keys[] = (int) $beside->session_id;
            }
        }
        $sessions = [];
        foreach ($this->repository->byKeys($keys) as $found) {
            $sessions[$found->id] = $found;
        }

        return $placed->map(static fn (mixed $beside): Session => $sessions[$beside instanceof \stdClass && is_numeric($beside->session_id ?? null) ? (int) $beside->session_id : 0]);
    }

    /**
     * The query of the sessions a filter of the list keeps for a caller, those that start in the span; null
     * where nothing is kept: a filter of the caller's own for one who holds no registration, or
     * a category, a program, an area, a person who teaches or a run's first session that is not on file.
     *
     * @param  CalendarFilter  $filter  The span, the states and the filters.
     * @param  bool  $members  Whether the caller is a member, as {@see calendar()} takes it.
     * @param  list<int>  $ownKeys  For a filter of the caller's own, the row keys of the sessions they hold a registration for.
     * @param  bool  $everySession  Whether the caller reads every session.
     */
    private function calendarSessions(CalendarFilter $filter, bool $members, array $ownKeys, bool $everySession): ?QueryBuilder
    {
        if ($filter->mine && $ownKeys === []) {
            return null;
        }
        $from = $filter->from === null ? null : $this->days->startOf($filter->from)->format(self::MOMENT);
        $until = $filter->until === null ? null : $this->days->startOf(SessionDays::daysAfter($filter->until, 1))->format(self::MOMENT);
        $now = CarbonImmutable::instance($this->days->now())->format(self::MOMENT);
        $audiences = $members || $everySession || ! self::filtersUnseen($filter) ? [ProgramAudience::Everyone->value, ProgramAudience::Members->value] : [ProgramAudience::Everyone->value];
        $inner = $this->connections->connection()->table('sessions')
            ->where(static function (QueryBuilder $forThem) use ($audiences): void {
                self::forAudiences($forThem, $audiences);
            });
        if ($from !== null) {
            $inner->where('sessions.starts_at', '>=', $from);
        }
        if ($until !== null) {
            $inner->where('sessions.starts_at', '<', $until);
        }
        self::inStates($inner, $filter->states, $everySession, $now);
        if ($filter->audience !== null) {
            $audience = $filter->audience->value;
            $inner->where(static function (QueryBuilder $forThem) use ($audience): void {
                self::forAudiences($forThem, [$audience]);
            });
        }
        if ($filter->categoryId !== null) {
            $category = $this->categories->find($filter->categoryId);
            if ($category === null) {
                return null;
            }
            self::naming($inner, $category->key);
        }
        if ($filter->programId !== null) {
            $program = $this->programs->find($filter->programId);
            if ($program === null) {
                return null;
            }
            $inner->where('sessions.program_id', $program->key);
        }
        if ($filter->areaId !== null) {
            $area = $this->areas->find($filter->areaId);
            if ($area === null) {
                return null;
            }
            // A session that books the area (EVT-25).
            $inner->where('sessions.place_type', SessionPlaceType::Area->value)->whereExists(static fn (QueryBuilder $named): QueryBuilder => $named->selectRaw('1')
                ->from('session_areas')
                ->whereColumn('session_areas.session_id', 'sessions.id')
                ->where('session_areas.area_id', $area->key));
        }
        if ($filter->instructorId !== null) {
            $instructor = $this->people->find($filter->instructorId);
            if ($instructor === null) {
                return null;
            }
            $inner->whereExists(static function (QueryBuilder $taught) use ($instructor): void {
                $taught->from('session_instructors')->whereColumn('session_instructors.session_id', 'sessions.id')->where('session_instructors.person_id', $instructor->id);
            });
        }
        if ($filter->firstOfRunId !== null && ! $this->ofRun($inner, $filter->firstOfRunId)) {
            return null;
        }
        if ($filter->type !== null) {
            $inner->whereIn('sessions.program_id', Program::query()->select('id')->where('type', $filter->type->value));
        }
        if ($filter->needsTeacher !== null) {
            $this->needs->narrowSessions($inner, $filter->needsTeacher);
        }
        if ($filter->registration !== null) {
            $inner->whereIn('sessions.program_id', static fn (QueryBuilder $programs): QueryBuilder => $programs->select('id')->from('programs')->where('registration', $filter->registration->value));
        }
        if ($filter->free !== null) {
            $filter->free ? self::free($inner) : self::notFree($inner);
        }
        if ($filter->mine) {
            $inner->whereIn('sessions.id', $ownKeys);
        }
        self::named($inner, $filter->words);
        if ($filter->comingOnly) {
            $inner->where('sessions.ends_at', '>', $now);
        }

        return $inner;
    }

    /**
     * Keep a query of sessions to the states asked for. None asked keeps the calendar's: the published sessions
     * that are not private, a canceled one until it is over. Each state asked is read as the admins' list
     * reads it, and a caller who does not read every session is kept to the published sessions that are not
     * private among them, so a draft and a private session are never listed to them.
     *
     * @param  QueryBuilder  $sessions  The query; changed in place.
     * @param  list<SessionState>  $states  The states asked for; none for the calendar's.
     * @param  bool  $everySession  Whether the caller reads every session.
     * @param  string  $now  The moment of the read, as a query takes it.
     */
    private static function inStates(QueryBuilder $sessions, array $states, bool $everySession, string $now): void
    {
        if ($states === [] || ! $everySession) {
            $sessions->whereNotNull('sessions.published_at')->where('sessions.private', false);
        }
        if ($states === []) {
            $sessions->where(static function (QueryBuilder $shown) use ($now): void {
                $shown->whereNull('sessions.canceled_at')->orWhere('sessions.ends_at', '>', $now);
            });

            return;
        }
        $sessions->where(static function (QueryBuilder $anyOf) use ($states): void {
            foreach ($states as $state) {
                $anyOf->orWhere(static function (QueryBuilder $in) use ($state): void {
                    self::inState($in, $state);
                });
            }
        });
    }

    /**
     * Keep a query of sessions to one state, as {@see Session::state()} works it out.
     *
     * @param  QueryBuilder  $sessions  The query, inside a group of its own; changed in place.
     * @param  SessionState  $state  The state.
     */
    private static function inState(QueryBuilder $sessions, SessionState $state): void
    {
        match ($state) {
            SessionState::Draft => $sessions->whereNull('sessions.published_at')->whereNull('sessions.canceled_at')->where('sessions.private', false),
            SessionState::Published => $sessions->whereNotNull('sessions.published_at')->whereNull('sessions.canceled_at'),
            SessionState::Private => $sessions->where('sessions.private', true)->whereNull('sessions.canceled_at'),
            SessionState::Canceled => $sessions->whereNotNull('sessions.canceled_at'),
        };
    }

    /**
     * Keep a query of sessions to one run: the sessions that name its first session, and that session.
     *
     * @param  QueryBuilder  $inner  The query; changed in place.
     * @param  string  $firstOfRunId  The public id of the run's first session.
     * @return bool False where no session has that id, so that nothing is kept.
     */
    private function ofRun(QueryBuilder $inner, string $firstOfRunId): bool
    {
        $first = $this->repository->find($firstOfRunId);
        if ($first === null) {
            return false;
        }
        $firstKey = $first->id;
        $inner->where(static function (QueryBuilder $run) use ($firstKey): void {
            $run->where('sessions.first_of_run_session_id', $firstKey)->orWhere(static function (QueryBuilder $own) use ($firstKey): void {
                $own->where('sessions.id', $firstKey)->whereNull('sessions.first_of_run_session_id');
            });
        });

        return true;
    }

    /**
     * A query of sessions as one row of each: `session_id`, and `starts`, its start.
     *
     * @param  QueryBuilder  $inner  The query; changed in place.
     */
    private function starts(QueryBuilder $inner): QueryBuilder
    {
        return $inner->select(['sessions.id as session_id', 'sessions.starts_at as starts']);
    }

    /**
     * One page of the sessions a query of `session_id` and `starts` names, by its start and then by
     * its key.
     *
     * @param  QueryBuilder  $inner  The query.
     * @param  PageRequest  $request  The page.
     * @return ListPage<Session>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    private function paged(QueryBuilder $inner, PageRequest $request): ListPage|Refusal
    {
        $page = $this->pager->page($this->ordered($inner), $request);
        if ($page instanceof Refusal) {
            return $page;
        }
        $keys = [];
        foreach ($page->items as $row) {
            /** @var object{session_id: int} $row */
            $keys[] = (int) $row->session_id;
        }

        return $page->withItems($this->repository->byKeys($keys));
    }

    /**
     * A query of `session_id` and `starts` as a list, by its start and then by its key.
     *
     * @param  QueryBuilder  $inner  The query.
     */
    private function ordered(QueryBuilder $inner): QueryBuilder
    {
        return $inner->newQuery()->fromSub($inner, 'listed')->orderBy('starts')->orderBy('session_id');
    }

    /**
     * Keep a query of sessions to those whose program names a category.
     *
     * @param  QueryBuilder  $sessions  The query; changed in place.
     * @param  int  $categoryKey  The category's row key.
     */
    private static function naming(QueryBuilder $sessions, int $categoryKey): void
    {
        $sessions->whereExists(static function (QueryBuilder $links) use ($categoryKey): void {
            $links->from('program_categories')->whereColumn('program_categories.program_id', 'sessions.program_id')->where('program_categories.category_id', $categoryKey);
        });
    }

    /**
     * Keep a query of sessions to those whose name holds every word, case ignored (EVT-2): a session that
     * keeps what it ran at, the title it keeps; a session that follows its program, its program's name,
     * which is its title.
     *
     * @param  QueryBuilder  $sessions  The query; changed in place.
     * @param  list<string>  $words  The words; none for any name.
     */
    private static function named(QueryBuilder $sessions, array $words): void
    {
        foreach ($words as $word) {
            $pattern = '%'.addcslashes($word, '\\%_').'%';
            $sessions->where(static function (QueryBuilder $named) use ($pattern): void {
                $named->where('sessions.title', 'ilike', $pattern)->orWhere(static function (QueryBuilder $ofProgram) use ($pattern): void {
                    $ofProgram->whereNull('sessions.title')->whereExists(static function (QueryBuilder $programs) use ($pattern): void {
                        $programs->from('programs')->whereColumn('programs.id', 'sessions.program_id')->where('programs.name', 'ilike', $pattern);
                    });
                });
            });
        }
    }

    /**
     * Keep a query of sessions to those for one of some audiences: a session that keeps what it ran at by
     * its own, a session that follows its program by its program's (R570).
     *
     * @param  QueryBuilder  $sessions  The query, inside a group of its own; changed in place.
     * @param  list<string>  $audiences  The audiences kept, as stored.
     */
    private static function forAudiences(QueryBuilder $sessions, array $audiences): void
    {
        $sessions->whereIn('sessions.audience', $audiences)->orWhereExists(static function (QueryBuilder $programs) use ($audiences): void {
            $programs->from('programs')->whereColumn('programs.id', 'sessions.program_id')->whereNull('sessions.recorded_at')->whereIn('programs.audience', $audiences);
        });
    }

    /**
     * Keep a query of sessions to those that are free: a person just comes, or every pricing level it offers
     * costs nothing, materials fee included (EVT-5, EVT-43). It is the rule {@see SessionRules} reads by, in
     * the query: its program's levels, or those it recorded once it was over, each with a member's price of zero,
     * no materials fee above zero, and a nonmember's price of zero or none, or none asked where the event is
     * for members, by its own audience or what a class ran at or its program's, or private.
     *
     * @param  QueryBuilder  $sessions  The query; changed in place.
     */
    private static function free(QueryBuilder $sessions): void
    {
        $sessions->where(static fn (QueryBuilder $free): QueryBuilder => self::freeOf($free));
    }

    /**
     * Keep a query of sessions to those that are not free: every session {@see free()} leaves out.
     *
     * @param  QueryBuilder  $sessions  The query; changed in place.
     */
    private static function notFree(QueryBuilder $sessions): void
    {
        $sessions->whereNot(static fn (QueryBuilder $free): QueryBuilder => self::freeOf($free));
    }

    /**
     * The condition of being free, written so that it is true or false for every session and never unknown,
     * so that its negation keeps every other session.
     *
     * @param  QueryBuilder  $free  A group of its own; changed in place.
     */
    private static function freeOf(QueryBuilder $free): QueryBuilder
    {
        $everyone = ProgramAudience::Everyone->value;

        return $free->where(static fn (QueryBuilder $either): QueryBuilder => $either
            ->whereIn('sessions.program_id', static fn (QueryBuilder $programs): QueryBuilder => $programs->select('id')->from('programs')->where('registration', SessionRegistration::None->value))
            ->orWhereNotExists(static fn (QueryBuilder $priced): QueryBuilder => $priced->from('pricing_levels')
                ->whereNull('pricing_levels.retired_at')
                ->where(static fn (QueryBuilder $owned): QueryBuilder => $owned
                    ->where(static fn (QueryBuilder $own): QueryBuilder => $own->whereNotNull('sessions.recorded_at')->whereColumn('pricing_levels.session_id', 'sessions.id'))
                    ->orWhere(static fn (QueryBuilder $program): QueryBuilder => $program->whereColumn('pricing_levels.program_id', 'sessions.program_id')
                        ->whereNotExists(static fn (QueryBuilder $recorded): QueryBuilder => $recorded->from('pricing_levels as recorded')->whereColumn('recorded.session_id', 'sessions.id')->whereNotNull('sessions.recorded_at'))))
                ->where(static fn (QueryBuilder $costs): QueryBuilder => $costs
                    ->whereRaw('COALESCE(pricing_levels.member_price_amount, -1) <> 0')
                    ->orWhereRaw('COALESCE(pricing_levels.materials_fee_amount, 0) <> 0')
                    ->orWhere(static fn (QueryBuilder $nonmember): QueryBuilder => $nonmember
                        ->whereRaw('COALESCE(pricing_levels.nonmember_price_amount, 0) <> 0')
                        ->where('sessions.private', false)
                        ->whereRaw('(CASE WHEN sessions.recorded_at IS NOT NULL THEN sessions.audience ELSE (SELECT programs.audience FROM programs WHERE programs.id = sessions.program_id) END) = ?', [$everyone])))));
    }

    /**
     * Whether a filter of the calendar asks about what the short form of a session for members leaves out:
     * its category, type or area, whether it is free, how a person comes, whether the caller holds a
     * registration for it, who teaches it, or whether it needs a teacher.
     *
     * @param  CalendarFilter  $filter  The span and the filters.
     */
    private static function filtersUnseen(CalendarFilter $filter): bool
    {
        return $filter->categoryId !== null || $filter->type !== null
            || $filter->registration !== null || $filter->free !== null || $filter->mine || $filter->instructorId !== null
            || $filter->needsTeacher !== null || $filter->areaId !== null;
    }
}
