<?php

declare(strict_types=1);

namespace App\Services\Hardware;

use App\Enums\Catalogue\HardwareType;
use App\Models\Events\Event;
use App\Models\Hardware\Hardware;
use App\Services\IntegrationKeys\KeyColumns;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder;
use Psr\Clock\ClockInterface;

/**
 * The event each piece of hardware reaches now (docs/design.md HW-11, EVT-35): the one place it is worked
 * out, at each read and never stored. A piece reaches the event it is pointed at while it is of a type that
 * is pointed at an event ({@see HardwareType::isPointedAtEvent()}), is not retired, and the event is not
 * canceled and its window has not closed: up to, and not including, the end of its last meeting and its
 * `access_ends_after_seconds` after, the numbers a pass reads. So a move of the class moves the window, a
 * cancel ends it at once, and nothing is ended by hand. A piece that reaches none is idle.
 *
 * While the migration that adds the pointing is pending, no piece reaches anything, and nothing reads the
 * columns it adds.
 */
final readonly class PointedEvents
{
    /** The column the pointing keeps the event in, as `table.column`. */
    private const string COLUMN = 'hardware.pointed_event_id';

    /**
     * @param  ConnectionResolverInterface  $connections  The database read. Its default connection is asked at each call.
     * @param  ClockInterface  $clock  The moment asked about.
     * @param  KeyColumns  $columns  Whether the pointing's columns are there yet.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private ClockInterface $clock,
        private KeyColumns $columns,
    ) {}

    /**
     * The event each of some pieces reaches now, by the piece's row key; a piece that reaches none is left
     * out. Pieces that are pointed at nothing cost no statement, so a list of readers reads nothing more.
     *
     * @param  list<Hardware>  $hardware  The pieces, as read.
     * @return array<int, Event> By the piece's row key.
     */
    public function reachedBy(array $hardware): array
    {
        $pointed = array_values(array_filter($hardware, static fn (Hardware $piece): bool => $piece->pointed_event_id !== null && $piece->retired_at === null && $piece->typeOf()->isPointedAtEvent()));
        if ($pointed === []) {
            return [];
        }
        $reached = $this->reaching(array_map(static fn (Hardware $piece): int => $piece->id, $pointed));
        if ($reached === []) {
            return [];
        }
        $events = Event::query()->whereKey(array_values(array_unique($reached)))->get()->keyBy('id')->all();
        $answers = [];
        foreach ($reached as $hardwareKey => $eventKey) {
            if (isset($events[$eventKey])) {
                $answers[$hardwareKey] = $events[$eventKey];
            }
        }

        return $answers;
    }

    /**
     * The row key of the event one piece reaches now; null where it reaches none, as for a piece that is
     * not of a type pointed at an event.
     *
     * @param  int  $hardwareKey  The piece's row key.
     */
    public function eventKeyReachedBy(int $hardwareKey): ?int
    {
        return $this->columns->isThere(self::COLUMN) ? ($this->reaching([$hardwareKey])[$hardwareKey] ?? null) : null;
    }

    /**
     * The row key of the event each of some pieces reaches now, read in one statement however many; a piece
     * that reaches none is left out, as one not of a type pointed at an event.
     *
     * @param  list<int>  $hardwareKeys  The pieces' row keys.
     * @return array<int, int> The event's row key, by the piece's.
     */
    public function eventKeysReachedBy(array $hardwareKeys): array
    {
        return $hardwareKeys !== [] && $this->columns->isThere(self::COLUMN) ? $this->reaching($hardwareKeys) : [];
    }

    /**
     * Whether a piece reaches an event now, read from the database inside the caller's transaction, the
     * row locked by the caller where it acts on it.
     *
     * @param  Hardware  $hardware  The piece.
     */
    public function eventKeyOf(Hardware $hardware): ?int
    {
        return $hardware->pointed_event_id === null ? null : $this->eventKeyReachedBy($hardware->id);
    }

    /**
     * Whether an event's window is open now, as a piece pointed at it would reach it: it has a meeting, and
     * the moment is before the end of its last meeting and its `access_ends_after_seconds` after. Whether
     * it is canceled is asked apart.
     *
     * @param  Event  $event  The event.
     */
    public function windowOpen(Event $event): bool
    {
        $last = $this->connections->connection()->table('event_meetings')->where('event_id', $event->id)->max('ends_at');
        if (! is_string($last)) {
            return false;
        }

        return CarbonImmutable::instance($this->clock->now()) < CarbonImmutable::parse($last)->addSeconds($event->access_ends_after_seconds);
    }

    /**
     * The event each piece reaches now, read in one statement.
     *
     * @param  list<int>  $hardwareKeys  The pieces' row keys.
     * @return array<int, int> The event's row key, by the piece's.
     */
    private function reaching(array $hardwareKeys): array
    {
        $types = array_values(array_map(static fn (HardwareType $type): string => $type->value, array_filter(HardwareType::cases(), static fn (HardwareType $type): bool => $type->isPointedAtEvent())));
        $now = CarbonImmutable::instance($this->clock->now())->utc()->format('Y-m-d H:i:s.uP');
        $reached = [];
        $rows = $this->connections->connection()->table('hardware')
            ->join('events', 'events.id', '=', 'hardware.pointed_event_id')
            ->whereIn('hardware.id', $hardwareKeys)
            ->whereIn('hardware.type', $types)
            ->whereNull('hardware.retired_at')
            ->whereNull('events.canceled_at')
            ->whereExists(static function (Builder $meetings) use ($now): void {
                $meetings->selectRaw('1')->from('event_meetings')->whereColumn('event_meetings.event_id', 'events.id')
                    ->havingRaw('?::timestamptz < max(event_meetings.ends_at) + make_interval(secs => events.access_ends_after_seconds)', [$now]);
            })
            ->get(['hardware.id as hardware_id', 'events.id as event_id']);
        foreach ($rows as $row) {
            $reached[(int) $row->hardware_id] = (int) $row->event_id;
        }

        return $reached;
    }
}
