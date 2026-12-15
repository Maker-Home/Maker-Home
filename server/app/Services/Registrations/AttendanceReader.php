<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\Sessions\RosterCounts;
use App\Enums\Sessions\Attendance;
use App\Models\Registrations\CheckIn;
use App\Models\Registrations\NoShow;
use App\Models\Registrations\Registration;
use App\Models\Sessions\Session;
use App\Support\Registrations\RegistrationAttendance;
use App\Support\Sessions\RosterCount;

/**
 * Attendance as it is worked out, never stored (docs/design.md EVT-9, EVT-10, P6): for each registration,
 * attended once it is checked in; a no-show once its session's attendance is submitted, where
 * it is not checked in and was not canceled before the cancellation deadline, the end of the full
 * refund that held for it (EVT-8), and was confirmed before the submission: one never confirmed, still
 * awaiting its payment or canceled because its charge failed, and one a walk-in's payment confirmed late,
 * were on no roster while attendance was taken (EVT-40), and one an import brought to a session passed over
 * for attendance, whose person was never on a roster here (MIG-23); nothing otherwise. A row that waits to sign
 * is no check-in, and a no-show mark changes nothing of it. For the events part, how many are registered, how many are checked in and marked
 * no-shows, and the guests among those registered and checked in ({@see RosterCounts}).
 * Each read takes a fixed number of statements.
 */
final readonly class AttendanceReader implements RosterCounts
{
    /**
     * @param  RegistrationTermsReader  $terms  Each registration's cancellation deadline.
     * @param  CheckInGuestsPresentColumn  $guestsPresent  Whether a check-in keeps how many guests came yet.
     */
    public function __construct(
        private RegistrationTermsReader $terms,
        private CheckInGuestsPresentColumn $guestsPresent,
    ) {}

    /**
     * How each of some registrations stands for attendance.
     *
     * @param  list<Registration>  $registrations  The registrations.
     * @return array<int, RegistrationAttendance> By the registrations' row keys.
     */
    public function of(array $registrations): array
    {
        if ($registrations === []) {
            return [];
        }
        $keys = array_map(static fn (Registration $registration): int => $registration->id, $registrations);
        /** @var array<int, Session> $sessions */
        $sessions = Session::query()->whereKey(array_values(array_unique(array_map(static fn (Registration $registration): int => $registration->session_id, $registrations))))->get()->keyBy('id')->all();
        $terms = $this->terms->of($registrations, $sessions);
        $passedOver = AttendanceDueAnnouncements::passedOverOf(array_keys($sessions));
        $submitted = [];
        foreach ($sessions as $session) {
            $submitted[$session->id] = $session->attendance_submitted_at;
        }
        $latest = [];
        foreach (CheckIn::query()->whereIn('registration_id', $keys)->whereNotNull('checked_in_at')->get()->all() as $checkIn) {
            $at = $checkIn->checked_in_at?->toDateTimeImmutable();
            $known = $latest[$checkIn->registration_id] ?? null;
            if ($at !== null && ($known === null || $at > $known)) {
                $latest[$checkIn->registration_id] = $at;
            }
        }
        $noShows = array_flip(array_map(intval(...), NoShow::query()->whereIn('registration_id', $keys)->pluck('registration_id')->all()));
        $resources = [];
        foreach ($registrations as $registration) {
            $checkedInAt = $latest[$registration->id] ?? null;
            $submittedAt = $submitted[$registration->session_id] ?? null;
            $isSubmitted = $submittedAt !== null;
            $deadline = $terms[$registration->id]->fullRefundUntil;
            $excused = ($registration->canceled_at !== null && $registration->canceled_at <= $deadline)
                || $registration->confirmed_at === null
                || ($submittedAt !== null && $registration->confirmed_at > $submittedAt)
                || (isset($passedOver[$registration->session_id]) && Registrations::wasBrought($registration));
            $resources[$registration->id] = new RegistrationAttendance(
                match (true) {
                    $checkedInAt !== null => Attendance::Attended,
                    $isSubmitted && ! $excused => Attendance::NoShow,
                    default => null,
                },
                $checkedInAt,
                isset($noShows[$registration->id]),
                $isSubmitted,
            );
        }

        return $resources;
    }

    /**
     * How many are registered for each of some sessions, how many are checked in and marked no-shows,
     * with the guests among those registered and those checked in. A check-in counts the guests it keeps,
     * never more than its registration now brings, and every guest while its column's migration is pending.
     *
     * @param  list<Session>  $sessions  The sessions.
     * @return array<int, RosterCount> By the sessions' row keys, every session given among them.
     */
    #[\Override]
    public function getCountsBySession(array $sessions): array
    {
        if ($sessions === []) {
            return [];
        }
        $sessionKeys = array_map(static fn (Session $session): int => $session->id, $sessions);
        $registered = [];
        $registeredGuests = [];
        foreach (Registration::query()->whereIn('session_id', $sessionKeys)->whereNull('canceled_at')
            ->selectRaw('session_id, count(*) as taken, sum(guest_count) as guests')->groupBy('session_id')->toBase()->get()->all() as $row) {
            $registered[(int) $row->session_id] = (int) $row->taken;
            $registeredGuests[(int) $row->session_id] = (int) $row->guests;
        }
        $completed = Registration::query()->whereIn('session_id', $sessionKeys)->whereNull('canceled_at')->whereNotNull('completed_at')
            ->selectRaw('session_id, count(*) as taken')->groupBy('session_id')->pluck('taken', 'session_id')->all();
        $guests = $this->guestsPresent->isThere() ? 'least(check_ins.guests_present, registrations.guest_count)' : 'registrations.guest_count';
        $checkedIn = [];
        $guestsCheckedIn = [];
        foreach (CheckIn::query()
            ->join('registrations', 'registrations.id', '=', 'check_ins.registration_id')
            ->whereIn('registrations.session_id', $sessionKeys)->whereNotNull('check_ins.checked_in_at')
            ->selectRaw('registrations.session_id as session, count(*) as taken, sum('.$guests.') as guests')->groupBy('registrations.session_id')->toBase()->get()->all() as $row) {
            $checkedIn[(int) $row->session] = (int) $row->taken;
            $guestsCheckedIn[(int) $row->session] = (int) $row->guests;
        }
        $noShows = NoShow::query()->join('registrations', 'registrations.id', '=', 'no_shows.registration_id')
            ->whereIn('registrations.session_id', $sessionKeys)
            ->selectRaw('registrations.session_id as session, count(*) as taken')->groupBy('registrations.session_id')->pluck('taken', 'session')->all();
        $counts = [];
        foreach ($sessions as $session) {
            $counts[$session->id] = new RosterCount(
                $registered[$session->id] ?? 0,
                $checkedIn[$session->id] ?? 0,
                (int) ($noShows[$session->id] ?? 0),
                $registeredGuests[$session->id] ?? 0,
                $guestsCheckedIn[$session->id] ?? 0,
                (int) ($completed[$session->id] ?? 0),
            );
        }

        return $counts;
    }
}
