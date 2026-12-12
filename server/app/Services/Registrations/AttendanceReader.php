<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\Events\RosterCounts;
use App\Enums\Events\Attendance;
use App\Models\Events\Event;
use App\Models\Registrations\EventCheckIn;
use App\Models\Registrations\EventNoShow;
use App\Models\Registrations\Registration;
use App\Services\Events\EventRepository;
use App\Support\Events\RosterCount;
use App\Support\Registrations\RegistrationAttendance;

/**
 * Attendance as it is worked out, never stored (docs/design.md EVT-9, EVT-10, P6): for each registration,
 * attended once it is checked in at any meeting; a no-show once its event's attendance is submitted, where
 * it is checked in at none and was not canceled before the cancellation deadline, the end of the full
 * refund that held for it (EVT-8), and was confirmed before the submission: one never confirmed, still
 * awaiting its payment or canceled because its charge failed, and one a walk-in's payment confirmed late,
 * were on no roster while attendance was taken (EVT-40), and one an import brought to an event passed over
 * for attendance, whose person was never on a roster here (MIG-23); nothing otherwise. A row that waits to sign
 * is no check-in, and a no-show mark changes nothing of it. For the events part, how many are registered and, at each meeting, how many are checked
 * in and marked no-shows, and the guests among those registered and checked in ({@see RosterCounts}).
 * Each read takes a fixed number of statements.
 */
final readonly class AttendanceReader implements RosterCounts
{
    /**
     * @param  EventRepository  $events  Each event's meetings.
     * @param  RegistrationTermsReader  $terms  Each registration's cancellation deadline.
     * @param  CheckInGuestsPresentColumn  $guestsPresent  Whether a check-in keeps how many guests came yet.
     */
    public function __construct(
        private EventRepository $events,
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
        /** @var array<int, Event> $events */
        $events = Event::query()->whereKey(array_values(array_unique(array_map(static fn (Registration $registration): int => $registration->event_id, $registrations))))->get()->keyBy('id')->all();
        $terms = $this->terms->of($registrations, $events, $this->events->meetingsOf(array_values($events)));
        $passedOver = AttendanceDueAnnouncements::passedOverOf(array_keys($events));
        $submitted = [];
        foreach ($events as $event) {
            $submitted[$event->id] = $event->attendance_submitted_at;
        }
        $latest = [];
        foreach (EventCheckIn::query()->whereIn('event_registration_id', $keys)->whereNotNull('checked_in_at')->get()->all() as $checkIn) {
            $at = $checkIn->checked_in_at?->toDateTimeImmutable();
            $known = $latest[$checkIn->event_registration_id] ?? null;
            if ($at !== null && ($known === null || $at > $known)) {
                $latest[$checkIn->event_registration_id] = $at;
            }
        }
        $noShows = [];
        foreach (EventNoShow::query()->whereIn('event_registration_id', $keys)->orderBy('event_meeting_id')->get()->all() as $noShow) {
            $noShows[$noShow->event_registration_id][] = $noShow->event_meeting_id;
        }
        $resources = [];
        foreach ($registrations as $registration) {
            $checkedInAt = $latest[$registration->id] ?? null;
            $submittedAt = $submitted[$registration->event_id] ?? null;
            $isSubmitted = $submittedAt !== null;
            $deadline = $terms[$registration->id]->fullRefundUntil;
            $excused = ($registration->canceled_at !== null && ($deadline === null || $registration->canceled_at <= $deadline))
                || $registration->confirmed_at === null
                || ($submittedAt !== null && $registration->confirmed_at > $submittedAt)
                || (isset($passedOver[$registration->event_id]) && Registrations::wasBrought($registration));
            $resources[$registration->id] = new RegistrationAttendance(
                match (true) {
                    $checkedInAt !== null => Attendance::Attended,
                    $isSubmitted && ! $excused => Attendance::NoShow,
                    default => null,
                },
                $checkedInAt,
                $noShows[$registration->id] ?? [],
                $isSubmitted,
            );
        }

        return $resources;
    }

    /**
     * How many are registered for each of some events, and checked in and marked no-shows at each meeting,
     * with the guests among those registered and those checked in. A check-in counts the guests it keeps,
     * never more than its registration now brings, and every guest while its column's migration is pending.
     *
     * @param  list<Event>  $events  The events.
     * @return array<int, RosterCount> By the events' row keys, every event given among them.
     */
    #[\Override]
    public function getCountsByEvent(array $events): array
    {
        if ($events === []) {
            return [];
        }
        $eventKeys = array_map(static fn (Event $event): int => $event->id, $events);
        $registered = [];
        $registeredGuests = [];
        foreach (Registration::query()->whereIn('event_id', $eventKeys)->whereNull('canceled_at')
            ->selectRaw('event_id, count(*) as taken, sum(guest_count) as guests')->groupBy('event_id')->toBase()->get()->all() as $row) {
            $registered[(int) $row->event_id] = (int) $row->taken;
            $registeredGuests[(int) $row->event_id] = (int) $row->guests;
        }
        $guests = $this->guestsPresent->isThere() ? 'least(event_check_ins.guests_present, event_registrations.guest_count)' : 'event_registrations.guest_count';
        $checkedIn = [];
        $guestsCheckedIn = [];
        foreach (EventCheckIn::query()->join('event_meetings', 'event_meetings.id', '=', 'event_check_ins.event_meeting_id')
            ->join('event_registrations', 'event_registrations.id', '=', 'event_check_ins.event_registration_id')
            ->whereIn('event_meetings.event_id', $eventKeys)->whereNotNull('event_check_ins.checked_in_at')
            ->selectRaw('event_check_ins.event_meeting_id as meeting, count(*) as taken, sum('.$guests.') as guests')->groupBy('event_check_ins.event_meeting_id')->toBase()->get()->all() as $row) {
            $checkedIn[(int) $row->meeting] = (int) $row->taken;
            $guestsCheckedIn[(int) $row->meeting] = (int) $row->guests;
        }
        $noShows = EventNoShow::query()->join('event_meetings', 'event_meetings.id', '=', 'event_no_shows.event_meeting_id')
            ->whereIn('event_meetings.event_id', $eventKeys)
            ->selectRaw('event_no_shows.event_meeting_id as meeting, count(*) as taken')->groupBy('event_no_shows.event_meeting_id')->pluck('taken', 'meeting')->all();
        $counts = [];
        foreach ($events as $event) {
            $counts[$event->id] = new RosterCount(
                $registered[$event->id] ?? 0,
                $checkedIn,
                array_map(intval(...), $noShows),
                $registeredGuests[$event->id] ?? 0,
                $guestsCheckedIn,
            );
        }

        return $counts;
    }
}
