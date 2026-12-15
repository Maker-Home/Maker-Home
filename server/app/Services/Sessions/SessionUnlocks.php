<?php

declare(strict_types=1);

namespace App\Services\Sessions;

use App\Contracts\Access\AccessUnlocks;
use App\Http\Resources\Reference;
use App\Models\Sessions\Session;
use App\Services\Access\AccessDecision;
use App\Support\Access\UnlockCandidate;
use App\Support\Api\Caller;
use App\Support\Sessions\HeldParts;
use App\Support\Sessions\SessionAccess;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\JoinClause;

/**
 * The sessions as the access part reads them for a door or a tool kept unlocked by itself (docs/design.md
 * EVT-39, EVT-34, EVT-25, HW-7, P5, P6): for some areas and tools and a moment, or for a window, every
 * session, or part of one, whose window, opened `access_starts_before_seconds` before its start, runs for
 * the time a session's access stores for the area past the moment. A session held in areas holds the place
 * for the part of each row whose area is in the place's chain, one candidate for each, and for the whole
 * session where no row does, by the rule of {@see HeldParts} that the decider reads too, with the
 * session's state facts as they stand, read in one statement; and the sessions an access record's entries name,
 * each to a caller who may read it. It filters no state and decides nothing, which {@see AccessDecision}
 * does, and writes nothing.
 */
final readonly class SessionUnlocks implements AccessUnlocks
{
    /** How a moment is written to the database. */
    private const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /** The moment the window of a session, or of the part of it a row holds, opens, as SQL over the row and the session. */
    private const string OPENS_SQL = '(COALESCE(session_areas.starts_at, sessions.starts_at) - make_interval(secs => sessions.access_starts_before_seconds))';

    /**
     * @param  ConnectionResolverInterface  $connections  Reads the spans. Its default connection is asked at each call.
     * @param  ProgramAudiences  $audiences  Whether the caller reads every session, and the stamp of a use where a draft or a private session is given.
     * @param  SessionRules  $rules  The title of each session as people read it.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private ProgramAudiences $audiences,
        private SessionRules $rules,
    ) {}

    /**
     * Every candidate span at some areas and tools for a moment, in one statement for each type of place.
     *
     * @param  list<int>  $areaKeys  The areas, by row key.
     * @param  \DateTimeImmutable  $at  The moment.
     * @param  list<int>  $toolKeys  The tools, by row key.
     * @return list<UnlockCandidate> The areas' first, then the tools', each in the order of the places' row keys, then the windows' openings, then the sessions' row keys.
     *
     * @throws \LogicException When a session's start is not read as text, which the column never gives.
     */
    #[\Override]
    public function listCandidatesAt(array $areaKeys, \DateTimeImmutable $at, array $toolKeys = []): array
    {
        $utc = $at->setTimezone(new \DateTimeZone('UTC'));
        $candidates = [];
        foreach (['area' => array_values(array_unique($areaKeys)), 'tool' => array_values(array_unique($toolKeys))] as $type => $keys) {
            if ($keys !== []) {
                $candidates = [...$candidates, ...$this->spans($type, $keys, $utc, $utc)];
            }
        }

        return $candidates;
    }

    /**
     * Every candidate span at any area or tool that might begin, end or join another inside a window.
     *
     * @param  \DateTimeImmutable  $from  The window's start, included.
     * @param  \DateTimeImmutable  $to  Its end, not included.
     * @return list<UnlockCandidate>
     *
     * @throws \LogicException When a session's start is not read as text, which the column never gives.
     */
    #[\Override]
    public function listCandidatesBetween(\DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $utc = new \DateTimeZone('UTC');

        return [...$this->spans('area', null, $from->setTimezone($utc), $to->setTimezone($utc)), ...$this->spans('tool', null, $from->setTimezone($utc), $to->setTimezone($utc))];
    }

    /**
     * The candidate spans at one type of place, in one statement: whose window opens no later than the
     * horizon after the end asked about, and whose opening plus the time stored is after the start.
     *
     * @param  'area'|'tool'  $type  Which type of place.
     * @param  ?list<int>  $keys  The places, by row key; null for every place of the type.
     * @param  \DateTimeImmutable  $from  The moment, or the window's start, in UTC.
     * @param  \DateTimeImmutable  $to  The moment, or the window's end, in UTC.
     * @return list<UnlockCandidate>
     *
     * @throws \LogicException When a session's start is not read as text, which the column never gives.
     */
    private function spans(string $type, ?array $keys, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $table = "session_access_{$type}s";
        $column = "{$table}.{$type}_id";
        $placeArea = $type === 'area' ? 'session_access_areas.area_id' : '(SELECT tools.area_id FROM tools WHERE tools.id = session_access_tools.tool_id)';
        $moment = $from->format(self::MOMENT_FORMAT);
        $horizon = $to->modify('+'.self::MERGE_HORIZON_SECONDS.' seconds')->format(self::MOMENT_FORMAT);
        $query = $this->connections->connection()->table($table)
            ->join('sessions', 'sessions.id', '=', "{$table}.session_id")
            // A row of the session's areas that holds the place gives its part; none, the whole session.
            ->leftJoin('session_areas', static fn (JoinClause $join): JoinClause => $join->on('session_areas.session_id', '=', 'sessions.id')
                ->whereRaw(HeldParts::holdsSql('session_areas.area_id', $placeArea)))
            ->whereNotNull("{$table}.unlock_seconds")
            // Bounds the sessions by their start alone, so the index on it is used: no window opens more than its most before a start.
            ->where('sessions.starts_at', '<=', $to->modify('+'.(self::MERGE_HORIZON_SECONDS + SessionAccess::MOST_WINDOW_SECONDS).' seconds')->format(self::MOMENT_FORMAT))
            ->whereRaw(self::OPENS_SQL.' <= ?::timestamptz', [$horizon])
            ->whereRaw(self::OPENS_SQL." + make_interval(secs => {$table}.unlock_seconds) > ?::timestamptz", [$moment]);
        if ($keys !== null) {
            $query->whereIn($column, $keys);
        }
        $rows = $query->orderBy($column)
            ->orderByRaw('COALESCE(session_areas.starts_at, sessions.starts_at)')
            ->orderBy('sessions.id')
            ->orderBy('session_areas.id')
            ->selectRaw("{$column} AS place_key, sessions.id AS session_key, sessions.published_at, sessions.private, sessions.canceled_at, COALESCE(session_areas.starts_at, sessions.starts_at) AS starts_at, sessions.access_starts_before_seconds, {$table}.unlock_seconds")
            ->get();
        $candidates = [];
        foreach ($rows as $row) {
            [$placeKey, $sessionKey, $before, $seconds, $startsAt] = [$row->place_key, $row->session_key, $row->access_starts_before_seconds, $row->unlock_seconds, $row->starts_at];
            $candidates[] = new UnlockCandidate(
                is_numeric($placeKey) ? (int) $placeKey : 0,
                is_numeric($sessionKey) ? (int) $sessionKey : 0,
                $row->published_at !== null,
                (bool) $row->private,
                $row->canceled_at !== null,
                (new \DateTimeImmutable(is_string($startsAt) ? $startsAt : throw new \LogicException('An event\'s start is read as text.')))->modify('-'.(is_numeric($before) ? (int) $before : 0).' seconds'),
                is_numeric($seconds) ? (int) $seconds : 0,
                $type === 'tool',
            );
        }

        return $candidates;
    }

    /**
     * The summary of each of some sessions that the caller may read, in a fixed number of statements: a
     * published session that is not private to anyone, and a draft or a private one only to a caller who
     * reads every session, whose use of that is then stamped, as the read of a session stamps it.
     *
     * @param  list<int>  $sessionKeys  The sessions, by row key.
     * @param  Caller  $caller  Who is asking.
     * @return array<int, Reference> By the session's row key; one the caller may not read, or not on file, is left out.
     */
    #[\Override]
    public function listSummaries(array $sessionKeys, Caller $caller): array
    {
        $sessionKeys = array_values(array_unique($sessionKeys));
        if ($sessionKeys === []) {
            return [];
        }
        $sessions = array_values(Session::query()->whereKey($sessionKeys)->orderBy('id')->get()->all());
        $everySession = null;
        $shown = [];
        foreach ($sessions as $session) {
            if ($session->published_at === null || $session->private) {
                $everySession ??= $this->audiences->readsEverySession($caller);
                if (! $everySession) {
                    continue;
                }
            }
            $shown[] = $session;
        }
        if ($everySession === true) {
            $this->audiences->stampWhereHidden($caller, $shown);
        }
        $rules = $this->rules->of($shown);
        $summaries = [];
        foreach ($shown as $session) {
            $summaries[$session->id] = Reference::byId($session->publicId(), $rules[$session->id]->title);
        }

        return $summaries;
    }
}
