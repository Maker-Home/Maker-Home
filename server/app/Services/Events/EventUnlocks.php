<?php

declare(strict_types=1);

namespace App\Services\Events;

use App\Contracts\Access\AccessUnlocks;
use App\Http\Resources\Reference;
use App\Models\Events\Event;
use App\Services\Access\AccessDecision;
use App\Support\Access\UnlockCandidate;
use App\Support\Api\Caller;
use App\Support\EventGround\EventAccess;
use App\Support\EventGround\HeldParts;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\JoinClause;

/**
 * The events as the access part reads them for a door or a tool kept unlocked by itself (docs/design.md
 * EVT-39, EVT-34, EVT-25, HW-7, P5, P6): for some areas and tools and a moment, or for a window, every
 * meeting, or part of one, whose window, opened `access_starts_before_seconds` before its start, runs for
 * the time an event's access stores for the area past the moment. A meeting held in areas holds the place
 * for the part of each row whose area is in the place's chain, one candidate for each, and for the whole
 * meeting where no row does, by the rule of {@see HeldParts} that the decider reads too, with the
 * event's state facts as they stand, read in one statement; and the events an access record's entries name,
 * each to a caller who may read it. It filters no state and decides nothing, which {@see AccessDecision}
 * does, and writes nothing.
 */
final readonly class EventUnlocks implements AccessUnlocks
{
    /** How a moment is written to the database. */
    private const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /** The moment the window of a meeting, or of the part of it a row holds, opens, as SQL over the meeting, the row and the event. */
    private const string OPENS_SQL = '(COALESCE(event_meeting_areas.starts_at, event_meetings.starts_at) - make_interval(secs => events.access_starts_before_seconds))';

    /**
     * @param  ConnectionResolverInterface  $connections  Reads the spans. Its default connection is asked at each call.
     * @param  EventAudiences  $audiences  Whether the caller reads every event, and the stamp of a use where a draft or a private event is given.
     * @param  EventRules  $rules  The title of each event as people read it.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private EventAudiences $audiences,
        private EventRules $rules,
    ) {}

    /**
     * Every candidate span at some areas and tools for a moment, in one statement for each type of place.
     *
     * @param  list<int>  $areaKeys  The areas, by row key.
     * @param  \DateTimeImmutable  $at  The moment.
     * @param  list<int>  $toolKeys  The tools, by row key.
     * @return list<UnlockCandidate> The areas' first, then the tools', each in the order of the places' row keys, then the windows' openings, then the events' row keys.
     *
     * @throws \LogicException When a meeting's start is not read as text, which the column never gives.
     */
    #[\Override]
    public function candidatesAt(array $areaKeys, \DateTimeImmutable $at, array $toolKeys = []): array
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
     * @throws \LogicException When a meeting's start is not read as text, which the column never gives.
     */
    #[\Override]
    public function candidatesBetween(\DateTimeImmutable $from, \DateTimeImmutable $to): array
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
     * @throws \LogicException When a meeting's start is not read as text, which the column never gives.
     */
    private function spans(string $type, ?array $keys, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $table = "event_access_{$type}s";
        $column = "{$table}.{$type}_id";
        $placeArea = $type === 'area' ? 'event_access_areas.area_id' : '(SELECT tools.area_id FROM tools WHERE tools.id = event_access_tools.tool_id)';
        $moment = $from->format(self::MOMENT_FORMAT);
        $horizon = $to->modify('+'.self::MERGE_HORIZON_SECONDS.' seconds')->format(self::MOMENT_FORMAT);
        $query = $this->connections->connection()->table($table)
            ->join('events', 'events.id', '=', "{$table}.event_id")
            ->join('event_meetings', 'event_meetings.event_id', '=', 'events.id')
            // A row of the meeting's areas that holds the place gives its part; none, the whole meeting.
            ->leftJoin('event_meeting_areas', static fn (JoinClause $join): JoinClause => $join->on('event_meeting_areas.event_meeting_id', '=', 'event_meetings.id')
                ->whereRaw(HeldParts::holdsSql('event_meeting_areas.area_id', $placeArea)))
            ->whereNotNull("{$table}.unlock_seconds")
            // Bounds the meetings by their start alone, so the index on it is used: no window opens more than its most before a start.
            ->where('event_meetings.starts_at', '<=', $to->modify('+'.(self::MERGE_HORIZON_SECONDS + EventAccess::MOST_WINDOW_SECONDS).' seconds')->format(self::MOMENT_FORMAT))
            ->whereRaw(self::OPENS_SQL.' <= ?::timestamptz', [$horizon])
            ->whereRaw(self::OPENS_SQL." + make_interval(secs => {$table}.unlock_seconds) > ?::timestamptz", [$moment]);
        if ($keys !== null) {
            $query->whereIn($column, $keys);
        }
        $rows = $query->orderBy($column)
            ->orderByRaw('COALESCE(event_meeting_areas.starts_at, event_meetings.starts_at)')
            ->orderBy('events.id')
            ->orderBy('event_meeting_areas.id')
            ->selectRaw("{$column} AS place_key, events.id AS event_key, events.published_at, events.private, events.canceled_at, COALESCE(event_meeting_areas.starts_at, event_meetings.starts_at) AS starts_at, events.access_starts_before_seconds, {$table}.unlock_seconds")
            ->get();
        $candidates = [];
        foreach ($rows as $row) {
            [$placeKey, $eventKey, $before, $seconds, $startsAt] = [$row->place_key, $row->event_key, $row->access_starts_before_seconds, $row->unlock_seconds, $row->starts_at];
            $candidates[] = new UnlockCandidate(
                is_numeric($placeKey) ? (int) $placeKey : 0,
                is_numeric($eventKey) ? (int) $eventKey : 0,
                $row->published_at !== null,
                (bool) $row->private,
                $row->canceled_at !== null,
                (new \DateTimeImmutable(is_string($startsAt) ? $startsAt : throw new \LogicException('A meeting\'s start is read as text.')))->modify('-'.(is_numeric($before) ? (int) $before : 0).' seconds'),
                is_numeric($seconds) ? (int) $seconds : 0,
                $type === 'tool',
            );
        }

        return $candidates;
    }

    /**
     * The summary of each of some events that the caller may read, in a fixed number of statements: a
     * published event that is not private to anyone, and a draft or a private one only to a caller who
     * reads every event, whose use of that is then stamped, as the read of an event stamps it.
     *
     * @param  list<int>  $eventKeys  The events, by row key.
     * @param  Caller  $caller  Who is asking.
     * @return array<int, Reference> By the event's row key; one the caller may not read, or not on file, is left out.
     */
    #[\Override]
    public function summariesFor(array $eventKeys, Caller $caller): array
    {
        $eventKeys = array_values(array_unique($eventKeys));
        if ($eventKeys === []) {
            return [];
        }
        $events = array_values(Event::query()->whereKey($eventKeys)->orderBy('id')->get()->all());
        $everyEvent = null;
        $shown = [];
        foreach ($events as $event) {
            if ($event->published_at === null || $event->private) {
                $everyEvent ??= $this->audiences->readsEveryEvent($caller);
                if (! $everyEvent) {
                    continue;
                }
            }
            $shown[] = $event;
        }
        if ($everyEvent === true) {
            $this->audiences->stampWhereHidden($caller, $shown);
        }
        $rules = $this->rules->of($shown);
        $summaries = [];
        foreach ($shown as $event) {
            $summaries[$event->id] = Reference::byId($event->publicId(), $rules[$event->id]->title);
        }

        return $summaries;
    }
}
