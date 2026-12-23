<?php

declare(strict_types=1);

namespace App\Services\Hardware;

use App\Enums\Catalogue\HardwareType;
use App\Models\Hardware\Hardware;
use App\Models\Sessions\Session;
use App\Services\IntegrationKeys\KeyColumns;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Psr\Clock\ClockInterface;

/**
 * The session each piece of hardware reaches now (HW-11, EVT-35): the one place it is worked out, at each
 * read and never stored (P6).
 *
 * A piece reaches the session it is pointed at while it is of a type that is pointed at a session, is not
 * retired, and the session is not canceled and its window has not closed: up to, and not including, its end
 * and the time after it that access lasts, the numbers a pass reads. So a move of the session moves the
 * window, a cancel ends it at once, and nothing is ended by hand. A piece that reaches none is idle. While
 * the database does not keep the pointing, no piece reaches anything and its columns are not read.
 */
final readonly class PointedSessions
{
    /** The column the pointing keeps the session in, as `table.column`. */
    private const string COLUMN = 'hardware.pointed_session_id';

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
     * The session each of some pieces reaches now, by the piece's row key; a piece that reaches none is left
     * out. Pieces pointed at nothing cost no statement, so a list of readers reads nothing more.
     *
     * @param  list<Hardware>  $hardware
     * @return array<int, Session> By the piece's row key.
     */
    public function reachedBy(array $hardware): array
    {
        $pointed = array_values(array_filter($hardware, static fn (Hardware $piece): bool => $piece->pointed_session_id !== null && $piece->retired_at === null && $piece->typeOf()->isPointedAtSession()));
        if ($pointed === []) {
            return [];
        }
        $reached = $this->reaching(array_map(static fn (Hardware $piece): int => $piece->id, $pointed));
        if ($reached === []) {
            return [];
        }
        $sessions = Session::query()->whereKey(array_values(array_unique($reached)))->get()->keyBy('id')->all();
        $answers = [];
        foreach ($reached as $hardwareKey => $sessionKey) {
            if (isset($sessions[$sessionKey])) {
                $answers[$hardwareKey] = $sessions[$sessionKey];
            }
        }

        return $answers;
    }

    /**
     * The row key of the session one piece reaches now; null where it reaches none, as for a piece not of a
     * type pointed at a session.
     */
    public function sessionKeyReachedBy(int $hardwareKey): ?int
    {
        return $this->columns->isThere(self::COLUMN) ? ($this->reaching([$hardwareKey])[$hardwareKey] ?? null) : null;
    }

    /**
     * The row key of the session each of some pieces reaches now, read in one statement however many; a piece
     * that reaches none is left out.
     *
     * @param  list<int>  $hardwareKeys  The pieces' row keys.
     * @return array<int, int> The session's row key, by the piece's.
     */
    public function sessionKeysReachedBy(array $hardwareKeys): array
    {
        return $hardwareKeys !== [] && $this->columns->isThere(self::COLUMN) ? $this->reaching($hardwareKeys) : [];
    }

    /**
     * The row key of the session a piece reaches now, read inside the caller's transaction; null where it
     * reaches none.
     */
    public function sessionKeyOf(Hardware $hardware): ?int
    {
        return $hardware->pointed_session_id === null ? null : $this->sessionKeyReachedBy($hardware->id);
    }

    /**
     * Whether a session's window is open now, as a piece pointed at it would reach it: the moment is before
     * its end and the time after it that access lasts. Whether it is canceled is asked apart.
     */
    public function windowOpen(Session $session): bool
    {
        return CarbonImmutable::instance($this->clock->now()) < $session->ends_at->addSeconds($session->access_ends_after_seconds);
    }

    /**
     * @param  list<int>  $hardwareKeys  The pieces' row keys.
     * @return array<int, int> The session's row key, by the piece's.
     */
    private function reaching(array $hardwareKeys): array
    {
        $types = array_values(array_map(static fn (HardwareType $type): string => $type->value, array_filter(HardwareType::cases(), static fn (HardwareType $type): bool => $type->isPointedAtSession())));
        $now = CarbonImmutable::instance($this->clock->now())->utc()->format('Y-m-d H:i:s.uP');
        $reached = [];
        $rows = $this->connections->connection()->table('hardware')
            ->join('sessions', 'sessions.id', '=', 'hardware.pointed_session_id')
            ->whereIn('hardware.id', $hardwareKeys)
            ->whereIn('hardware.type', $types)
            ->whereNull('hardware.retired_at')
            ->whereNull('sessions.canceled_at')
            ->whereRaw('?::timestamptz < sessions.ends_at + make_interval(secs => sessions.access_ends_after_seconds)', [$now])
            ->get(['hardware.id as hardware_id', 'sessions.id as session_id']);
        foreach ($rows as $row) {
            $reached[(int) $row->hardware_id] = (int) $row->session_id;
        }

        return $reached;
    }
}
