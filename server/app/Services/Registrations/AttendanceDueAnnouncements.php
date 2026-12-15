<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\HookAnnouncer;
use App\Enums\Catalogue\HookName;
use App\Enums\WorkingTable;
use App\Models\Sessions\Session;
use App\Services\Audit\WorkingStore;
use App\Services\Sessions\SessionDays;
use App\Support\Registrations\SessionSeat;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Tells of each session whose attendance came due, once (docs/design.md EVT-24): `session.attendanceDue` is
 * announced for it, and the notifications part tells each of its instructors by that hook
 * ({@see InstructorsOfAttendanceDue}). A session nobody teaches announces the hook and tells nobody.
 *
 * Which sessions were announced is working state, kept in `attendance_due_announcements`: the claim names
 * the session and is written in the transaction that announces the hook, so a run tried again, two runs at
 * once and a run by hand announce each session once. A run reads the sessions due now that have no claim, so
 * one after days of not running announces every session that came due meanwhile, and none twice. Whether
 * attendance is due is never read from the claims: the task list works it out each time ({@see AttendanceDue}).
 */
final readonly class AttendanceDueAnnouncements
{
    /** How many sessions a run reads at once. */
    private const int CHUNK = 200;

    /** How a moment is given to the database. */
    private const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction each session is announced in. Its default connection is asked at each call.
     * @param  AttendanceDue  $due  The sessions whose attendance is due.
     * @param  WorkingStore  $store  The claims.
     * @param  HookAnnouncer  $hooks  Announces each session.
     * @param  SessionDays  $days  The moment now.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private AttendanceDue $due,
        private WorkingStore $store,
        private HookAnnouncer $hooks,
        private SessionDays $days,
    ) {}

    /**
     * Announce every session whose attendance is due and that was not announced before.
     *
     * @return int How many were announced in this run.
     */
    public function announce(): int
    {
        $announced = 0;
        $this->due->events()
            ->whereNotExists(static function (QueryBuilder $claims): void {
                $claims->selectRaw('1')->from(WorkingTable::AttendanceDueAnnouncements->value)
                    ->whereColumn('attendance_due_announcements.session_id', 'sessions.id');
            })
            ->reorder()
            ->chunkById(self::CHUNK, function (Collection $chunk) use (&$announced): void {
                foreach ($chunk->all() as $session) {
                    if ($this->announceOnce($session)) {
                        $announced++;
                    }
                }
            }, 'sessions.id', 'id');

        return $announced;
    }

    /**
     * Pass over a session, so its attendance is never due, told of or on the list, as the sessions that had
     * ended when attendance was first chased were passed over: for a session an import brought that had ended
     * before the run that first brought it (MIG-23), whose attendance nobody here took. It is written in the
     * caller's transaction and announces nothing. A session with a claim already, passed over or told of,
     * keeps it, so a second call writes nothing.
     *
     * @param  Session  $session  The session.
     * @return bool Whether it was passed over now; false where it had a claim already.
     */
    public function passOver(Session $session): bool
    {
        return $this->store->statement(
            WorkingTable::AttendanceDueAnnouncements,
            'INSERT INTO attendance_due_announcements (session_id, announced_at, passed_over) VALUES (?, ?::timestamptz, true) ON CONFLICT DO NOTHING',
            [$session->id, CarbonImmutable::instance($this->days->now())->utc()->format(self::MOMENT_FORMAT)],
        ) === 1;
    }

    /**
     * Which of some sessions were passed over for attendance, in one statement: what a seat in one gives
     * ({@see SessionSeat}), and whether a registration an import brought to one can be a no-show
     * ({@see AttendanceReader}).
     *
     * @param  list<int>  $sessionKeys  The sessions' row keys.
     * @return array<int, true> The row keys of those passed over.
     */
    public static function passedOverOf(array $sessionKeys): array
    {
        if ($sessionKeys === []) {
            return [];
        }
        $keys = Session::query()->whereKey($sessionKeys)
            ->whereExists(static function (QueryBuilder $claims): void {
                $claims->selectRaw('1')->from(WorkingTable::AttendanceDueAnnouncements->value)
                    ->whereColumn('attendance_due_announcements.session_id', 'sessions.id')
                    ->where('attendance_due_announcements.passed_over', true);
            })
            ->pluck('id')->all();

        return array_fill_keys(array_map(intval(...), $keys), true);
    }

    /**
     * Claim one session and announce it, once.
     *
     * @param  Session  $session  The session.
     * @return bool Whether it was announced now; false where it was before.
     */
    private function announceOnce(Session $session): bool
    {
        return $this->connections->connection()->transaction(function () use ($session): bool {
            $claimed = $this->store->statement(
                WorkingTable::AttendanceDueAnnouncements,
                'INSERT INTO attendance_due_announcements (session_id, announced_at, passed_over) VALUES (?, ?::timestamptz, false) ON CONFLICT DO NOTHING',
                [$session->id, CarbonImmutable::instance($this->days->now())->utc()->format(self::MOMENT_FORMAT)],
            );
            if ($claimed !== 1) {
                return false;
            }
            $this->hooks->announce(HookName::SessionAttendanceDue, ['sessionId' => $session->public_id]);

            return true;
        });
    }
}
