<?php

declare(strict_types=1);

namespace App\Services\Events;

use App\Contracts\Access\AccessUnlocks;
use App\Http\Resources\Events\EventSummary;
use App\Models\Events\Event;
use App\Services\Access\AccessDecision;
use App\Support\Access\UnlockCandidate;
use App\Support\Api\Caller;
use App\Support\EventGround\EventAccess;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * The events as the access part reads them for a door kept unlocked by itself (docs/design.md EVT-39,
 * EVT-34, P5, P6): for some areas and a moment, every meeting whose window, opened `access_starts_before_seconds`
 * before its start, runs for the time an event's access stores for the area past the moment, with the
 * event's state facts as they stand, read in one statement; and the events an access record's entries name,
 * each to a caller who may read it. It filters no state and decides nothing, which {@see AccessDecision}
 * does, and writes nothing.
 */
final readonly class EventUnlocks implements AccessUnlocks
{
    /** How a moment is written to the database. */
    private const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /** The moment a meeting's window opens, as SQL over the meeting and its event. */
    private const string OPENS_SQL = '(event_meetings.starts_at - make_interval(secs => events.access_starts_before_seconds))';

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
     * Every candidate span at some areas for a moment, in one statement.
     *
     * @param  list<int>  $areaKeys  The areas, by row key.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return list<UnlockCandidate> In the order of the areas' row keys, then the windows' openings, then the events' row keys.
     *
     * @throws \LogicException When a meeting's start is not read as text, which the column never gives.
     */
    #[\Override]
    public function candidatesAt(array $areaKeys, \DateTimeImmutable $at): array
    {
        $areaKeys = array_values(array_unique($areaKeys));
        if ($areaKeys === []) {
            return [];
        }
        $utc = $at->setTimezone(new \DateTimeZone('UTC'));
        $moment = $utc->format(self::MOMENT_FORMAT);
        $horizon = $utc->modify('+'.self::MERGE_HORIZON_SECONDS.' seconds')->format(self::MOMENT_FORMAT);
        $rows = $this->connections->connection()->table('event_access_areas')
            ->join('events', 'events.id', '=', 'event_access_areas.event_id')
            ->join('event_meetings', 'event_meetings.event_id', '=', 'events.id')
            ->whereIn('event_access_areas.area_id', $areaKeys)
            ->whereNotNull('event_access_areas.unlock_seconds')
            // Bounds the meetings by their start alone, so the index on it is used: no window opens more than its most before a start.
            ->where('event_meetings.starts_at', '<=', $utc->modify('+'.(self::MERGE_HORIZON_SECONDS + EventAccess::MOST_WINDOW_SECONDS).' seconds')->format(self::MOMENT_FORMAT))
            ->whereRaw(self::OPENS_SQL.' <= ?::timestamptz', [$horizon])
            ->whereRaw(self::OPENS_SQL.' + make_interval(secs => event_access_areas.unlock_seconds) > ?::timestamptz', [$moment])
            ->orderBy('event_access_areas.area_id')
            ->orderBy('event_meetings.starts_at')
            ->orderBy('events.id')
            ->get([
                'event_access_areas.area_id as area_key',
                'events.id as event_key',
                'events.published_at',
                'events.private',
                'events.canceled_at',
                'event_meetings.starts_at',
                'events.access_starts_before_seconds',
                'event_access_areas.unlock_seconds',
            ]);
        $candidates = [];
        foreach ($rows as $row) {
            [$areaKey, $eventKey, $before, $seconds, $startsAt] = [$row->area_key, $row->event_key, $row->access_starts_before_seconds, $row->unlock_seconds, $row->starts_at];
            $candidates[] = new UnlockCandidate(
                is_numeric($areaKey) ? (int) $areaKey : 0,
                is_numeric($eventKey) ? (int) $eventKey : 0,
                $row->published_at !== null,
                (bool) $row->private,
                $row->canceled_at !== null,
                (new \DateTimeImmutable(is_string($startsAt) ? $startsAt : throw new \LogicException('A meeting\'s start is read as text.')))->modify('-'.(is_numeric($before) ? (int) $before : 0).' seconds'),
                is_numeric($seconds) ? (int) $seconds : 0,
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
     * @return array<int, EventSummary> By the event's row key; one the caller may not read, or not on file, is left out.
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
            $summaries[$event->id] = new EventSummary($event->publicId(), $rules[$event->id]->title);
        }

        return $summaries;
    }
}
