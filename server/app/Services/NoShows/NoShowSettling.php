<?php

declare(strict_types=1);

namespace App\Services\NoShows;

use App\Contracts\HookAnnouncer;
use App\Enums\Catalogue\HookName;
use App\Enums\Sessions\Attendance;
use App\Enums\WorkingTable;
use App\Jobs\NoShows\SendNoShowNotice;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Models\Sessions\Session;
use App\Services\Audit\WorkingStore;
use App\Services\Registrations\AttendanceReader;
use App\Services\Sessions\SessionDays;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * Settling the ladder of the people a session's no-shows changed for (docs/design.md EVT-21), as the job
 * pushed when its attendance is submitted, or when a check-in of one registration changes after that,
 * asks. Each person is settled in a transaction of their own ({@see NoShowLadder::settle()}), and where
 * their registration is a no-show that counts, the same transaction announces `noShow.recorded`, with the
 * registration's, the session's and the person's ids and the step, and pushes its notice
 * ({@see SendNoShowNotice}), once for a registration: the same transaction claims it in
 * `no_show_announcements` first, so a run tried again after it failed part way, a check-in changed again
 * and a repeat settling announce nothing more. Nothing is done while the migration of the no-shows'
 * records is pending, and while only the claims' migration is, each is announced as it was before there
 * were claims.
 */
final readonly class NoShowSettling
{
    /** How a moment is given to the database. */
    private const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction of each person. Its default connection is asked at each call.
     * @param  NoShowLadder  $ladder  Settles them, and says which no-shows count at which step.
     * @param  AttendanceReader  $attendance  Which registrations of the class are no-shows.
     * @param  HookAnnouncer  $hooks  Announces each no-show that counts.
     * @param  Dispatcher  $jobs  Pushes each notice.
     * @param  NoShowsTable  $table  Whether the no-shows' records are there yet.
     * @param  WorkingStore  $store  The claims of the no-shows announced.
     * @param  NoShowAnnouncementsTable  $claims  Whether the claims are there yet.
     * @param  SessionDays  $days  The moment a claim is written.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private NoShowLadder $ladder,
        private AttendanceReader $attendance,
        private HookAnnouncer $hooks,
        private Dispatcher $jobs,
        private NoShowsTable $table,
        private WorkingStore $store,
        private NoShowAnnouncementsTable $claims,
        private SessionDays $days,
    ) {}

    /**
     * Settle the person of one registration of a class, or of each of its no-shows.
     *
     * @param  string  $sessionId  The public id of the class.
     * @param  ?string  $registrationId  The public id of the one registration; null for each no-show of the class.
     */
    public function settle(string $sessionId, ?string $registrationId): void
    {
        $session = Session::query()->where('public_id', $sessionId)->first();
        if ($session === null || ! $this->table->isThere()) {
            return;
        }
        $query = Registration::query()->where('session_id', $session->id)->orderBy('id');
        if ($registrationId !== null) {
            $query->where('public_id', $registrationId);
        }
        $registrations = $query->get()->all();
        if ($registrationId === null) {
            $answers = $this->attendance->of(array_values($registrations));
            $registrations = array_filter($registrations, static fn (Registration $registration): bool => ($answers[$registration->id] ?? null)?->attendance === Attendance::NoShow);
        }
        $byPerson = [];
        foreach ($registrations as $registration) {
            $byPerson[$registration->person_id][] = $registration;
        }
        ksort($byPerson);
        foreach ($byPerson as $personKey => $theirs) {
            $this->connections->connection()->transaction(function () use ($personKey, $theirs, $session): void {
                $person = Person::query()->whereKey($personKey)->first();
                if ($person === null) {
                    return;
                }
                $this->ladder->settle($person);
                $steps = [];
                foreach ($this->ladder->getByPerson([$person])[$person->id] as $noShow) {
                    $steps[$noShow->registration->id] = $noShow->step;
                }
                foreach ($theirs as $registration) {
                    $step = $steps[$registration->id] ?? null;
                    if ($step === null || ! $this->claim($registration)) {
                        continue;
                    }
                    $this->hooks->announce(HookName::NoShowRecorded, [
                        'registrationId' => $registration->public_id,
                        'sessionId' => $session->public_id,
                        'personId' => $person->public_id,
                        'step' => $step,
                    ]);
                    $this->jobs->dispatch(new SendNoShowNotice($registration->public_id));
                }
            });
        }
    }

    /**
     * Claim a registration's announcement, inside the transaction that announces it.
     *
     * @param  Registration  $registration  The registration, a no-show that counts.
     * @return bool Whether it is to be announced now: false where it was before.
     */
    private function claim(Registration $registration): bool
    {
        if (! $this->claims->isThere()) {
            return true;
        }

        return $this->store->statement(
            WorkingTable::NoShowAnnouncements,
            'INSERT INTO no_show_announcements (registration_id, announced_at) VALUES (?, ?::timestamptz) ON CONFLICT DO NOTHING',
            [$registration->id, CarbonImmutable::instance($this->days->now())->utc()->format(self::MOMENT_FORMAT)],
        ) === 1;
    }
}
