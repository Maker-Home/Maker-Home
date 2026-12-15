<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\Events\EventAttendance;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder;

/**
 * Which events hold attendance (docs/design.md EVT-9): a check-in, one waiting to sign among them, or a
 * no-show mark, answered to the events part in one statement however many events are asked.
 */
final readonly class EventAttendanceReader implements EventAttendance
{
    /**
     * @param  ConnectionResolverInterface  $connections  The database. Its default connection is asked at each call.
     */
    public function __construct(private ConnectionResolverInterface $connections) {}

    /**
     * Of some events, those that hold attendance.
     *
     * @param  list<int>  $eventKeys  The events' row keys.
     * @return list<int>
     */
    #[\Override]
    public function listWithAttendance(array $eventKeys): array
    {
        if ($eventKeys === []) {
            return [];
        }
        $connection = $this->connections->connection();
        $held = array_map(intval(...), $connection->table('event_registrations')
            ->whereIn('event_registrations.event_id', $eventKeys)
            ->where(static function (Builder $query) use ($connection): void {
                $query->whereExists($connection->table('event_check_ins')->whereColumn('event_check_ins.event_registration_id', 'event_registrations.id'))
                    ->orWhereExists($connection->table('event_no_shows')->whereColumn('event_no_shows.event_registration_id', 'event_registrations.id'));
            })
            ->distinct()
            ->pluck('event_registrations.event_id')
            ->all());

        return array_values(array_filter($eventKeys, static fn (int $key): bool => in_array($key, $held, true)));
    }
}
