<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\NoShows\NoShows;
use App\Enums\Sessions\Attendance;
use App\Http\Resources\Registrations\RegistrationNoShow;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Services\NoShows\NoShowAppealStatusService;
use App\Support\NoShows\NoShow;
use App\Support\Registrations\RegistrationAttendance;

/**
 * Where each of some registrations that are no-shows stands, as the API gives it (docs/design.md EVT-21,
 * EVT-22): its place on its person's ladder and where it stands for an appeal, the ladders of all their
 * people read together and the appeals of all of them together, so the cost is the same for one or many.
 * A registration's own read and the calendar's `yours` both answer a no-show through it, and nothing is
 * read where none of them is a no-show.
 */
final readonly class RegistrationNoShows
{
    /**
     * @param  NoShows  $noShows  Where each no-show stands on the ladder.
     * @param  NoShowAppealStatusService  $appeals  Where each no-show stands for an appeal.
     */
    public function __construct(
        private NoShows $noShows,
        private NoShowAppealStatusService $appeals,
    ) {}

    /**
     * The no-shows among some registrations, as the API gives each.
     *
     * @param  list<Registration>  $registrations  The registrations.
     * @param  array<int, RegistrationAttendance>  $attended  Each one's attendance, by row key.
     * @param  array<int, Person>  $people  The people they name, by row key.
     * @return array<int, RegistrationNoShow> By the registration's row key; one that is no no-show is left out.
     */
    public function of(array $registrations, array $attended, array $people): array
    {
        $missed = array_values(array_filter($registrations, static fn (Registration $registration): bool => ($attended[$registration->id] ?? null)?->attendance === Attendance::NoShow));
        if ($missed === []) {
            return [];
        }
        $ladder = $this->ladderOf($missed, $people);
        $counts = [];
        $byKey = [];
        foreach ($missed as $registration) {
            $noShow = $ladder[$registration->id] ?? null;
            $counts[$registration->id] = $noShow !== null && $noShow->counts;
            $byKey[$registration->id] = $registration;
        }
        $appeals = $this->appeals->of($byKey, $counts);
        $answers = [];
        foreach ($missed as $registration) {
            $answers[$registration->id] = RegistrationNoShow::of($registration, $ladder[$registration->id] ?? null, $appeals[$registration->id] ?? null);
        }

        return $answers;
    }

    /**
     * Where each of some registrations that are no-shows stands on the ladder, its people's ladders read
     * together.
     *
     * @param  list<Registration>  $missed  The registrations, each a no-show.
     * @param  array<int, Person>  $people  The people they name, by row key.
     * @return array<int, NoShow> By the registration's row key; one on no ladder is left out.
     */
    private function ladderOf(array $missed, array $people): array
    {
        $whose = [];
        foreach ($missed as $registration) {
            $person = $people[$registration->person_id] ?? null;
            if ($person !== null) {
                $whose[$person->id] = $person;
            }
        }
        if ($whose === []) {
            return [];
        }
        $ladder = [];
        foreach ($this->noShows->getByPerson(array_values($whose)) as $noShows) {
            foreach ($noShows as $noShow) {
                $ladder[$noShow->registration->id] = $noShow;
            }
        }

        return $ladder;
    }
}
