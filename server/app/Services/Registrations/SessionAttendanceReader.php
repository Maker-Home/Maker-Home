<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\Sessions\SessionAttendance;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder;

/**
 * Which sessions hold attendance (docs/design.md EVT-9): a check-in, one waiting to sign among them, or a
 * no-show mark, answered to the events part in one statement however many sessions are asked.
 */
final readonly class SessionAttendanceReader implements SessionAttendance
{
    /**
     * @param  ConnectionResolverInterface  $connections  The database. Its default connection is asked at each call.
     */
    public function __construct(private ConnectionResolverInterface $connections) {}

    /**
     * Of some sessions, those that hold attendance.
     *
     * @param  list<int>  $sessionKeys  The sessions' row keys.
     * @return list<int>
     */
    #[\Override]
    public function listWithAttendance(array $sessionKeys): array
    {
        if ($sessionKeys === []) {
            return [];
        }
        $connection = $this->connections->connection();
        $held = array_map(intval(...), $connection->table('registrations')
            ->whereIn('registrations.session_id', $sessionKeys)
            ->where(static function (Builder $query) use ($connection): void {
                $query->whereExists($connection->table('check_ins')->whereColumn('check_ins.registration_id', 'registrations.id'))
                    ->orWhereExists($connection->table('no_shows')->whereColumn('no_shows.registration_id', 'registrations.id'));
            })
            ->distinct()
            ->pluck('registrations.session_id')
            ->all());

        return array_values(array_filter($sessionKeys, static fn (int $key): bool => in_array($key, $held, true)));
    }
}
