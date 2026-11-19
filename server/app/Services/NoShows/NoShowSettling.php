<?php

declare(strict_types=1);

namespace App\Services\NoShows;

use App\Contracts\HookAnnouncer;
use App\Enums\Catalogue\HookName;
use App\Enums\EventGround\Attendance;
use App\Jobs\NoShows\SendNoShowNotice;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Services\Registrations\AttendanceReader;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionInterface;

/**
 * Settling the ladder of the people a class's no-shows changed for (docs/design.md EVT-21), as the job
 * pushed when its attendance is submitted, or when a check-in of one registration changes after that,
 * asks. Each person is settled in a transaction of their own ({@see NoShowLadder::settle()}), and where
 * their registration is a no-show that counts, the same transaction announces `noShow.recorded`, with the
 * registration's, the event's and the person's ids and the step, and pushes its notice
 * ({@see SendNoShowNotice}). Nothing is done while the migration of the no-shows' records is pending.
 */
final readonly class NoShowSettling
{
    /**
     * @param  ConnectionInterface  $database  The transaction of each person.
     * @param  NoShowLadder  $ladder  Settles them, and says which no-shows count at which step.
     * @param  AttendanceReader  $attendance  Which registrations of the class are no-shows.
     * @param  HookAnnouncer  $hooks  Announces each no-show that counts.
     * @param  Dispatcher  $jobs  Pushes each notice.
     * @param  NoShowsTable  $table  Whether the no-shows' records are there yet.
     */
    public function __construct(
        private ConnectionInterface $database,
        private NoShowLadder $ladder,
        private AttendanceReader $attendance,
        private HookAnnouncer $hooks,
        private Dispatcher $jobs,
        private NoShowsTable $table,
    ) {}

    /**
     * Settle the person of one registration of a class, or of each of its no-shows.
     *
     * @param  string  $eventId  The public id of the class.
     * @param  ?string  $registrationId  The public id of the one registration; null for each no-show of the class.
     */
    public function settle(string $eventId, ?string $registrationId): void
    {
        $event = Event::query()->where('public_id', $eventId)->first();
        if ($event === null || ! $this->table->isThere()) {
            return;
        }
        $query = Registration::query()->where('event_id', $event->id)->orderBy('id');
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
            $this->database->transaction(function () use ($personKey, $theirs, $event): void {
                $person = Person::query()->whereKey($personKey)->first();
                if ($person === null) {
                    return;
                }
                $this->ladder->settle($person);
                $steps = [];
                foreach ($this->ladder->of([$person])[$person->id] as $noShow) {
                    $steps[$noShow->registration->id] = $noShow->step;
                }
                foreach ($theirs as $registration) {
                    $step = $steps[$registration->id] ?? null;
                    if ($step === null) {
                        continue;
                    }
                    $this->hooks->announce(HookName::NoShowRecorded, [
                        'eventRegistrationId' => $registration->public_id,
                        'eventId' => $event->public_id,
                        'personId' => $person->public_id,
                        'step' => $step,
                    ]);
                    $this->jobs->dispatch(new SendNoShowNotice($registration->public_id));
                }
            });
        }
    }
}
