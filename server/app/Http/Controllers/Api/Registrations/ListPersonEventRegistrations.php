<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Registrations;

use App\Contracts\NoShows\NoShows;
use App\Enums\EventGround\Attendance;
use App\Http\Requests\Registrations\ListPersonEventRegistrationsRequest;
use App\Http\Resources\Registrations\RegistrationList;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Services\Registrations\AttendanceReader;
use App\Services\Registrations\RegistrationAnswers;
use App\Services\Registrations\RegistrationReader;
use App\Support\Api\Caller;
use App\Support\NoShows\NoShow;
use App\Support\Refusal;
use App\Support\Registrations\RegistrationFilter;

/**
 * List a person's registrations for events (docs/design.md POR-8, ADM-2): every one, canceled ones included,
 * by when each was made, the oldest first or, asked, the newest first, with where each stands and when its
 * event starts; or those with one attendance (EVT-21): the person's no-shows, as the no-show policy's
 * ladder names them, or those checked in at a meeting, kept before the page is cut. A person reads their
 * own, a guardian their child's, and an adult on a family account those of everyone on it (PRM-15, D142); a person the caller may not be given is
 * refused exactly as an id that names nobody is refused them (SEC-10, R129). A registration for a class presents the documents its
 * course carries that the caller may read (CNT-7).
 */
final readonly class ListPersonEventRegistrations
{
    /**
     * @param  RegistrationReader  $reader  The registrations.
     * @param  RegistrationAnswers  $answers  The answer for each.
     * @param  AttendanceReader  $attendance  Which were checked in at a meeting.
     * @param  NoShows  $noShows  Which are the person's no-shows.
     */
    public function __construct(
        private RegistrationReader $reader,
        private RegistrationAnswers $answers,
        private AttendanceReader $attendance,
        private NoShows $noShows,
    ) {}

    /**
     * One page of the person's registrations.
     *
     * @param  ListPersonEventRegistrationsRequest  $request  The attendance and the order asked for, and the page.
     * @param  Person  $personId  The person the path named.
     * @return RegistrationList|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(ListPersonEventRegistrationsRequest $request, Person $personId): RegistrationList|Refusal
    {
        $attendance = $request->attendance();
        $shown = $attendance === null ? null : fn (array $registrations): array => $this->withAttendance($attendance, $personId, array_values($registrations));
        $page = $this->reader->page(new RegistrationFilter(personKey: $personId->id, sort: $request->sort()), $request->page(), $shown);
        if ($page instanceof Refusal) {
            return $page;
        }

        return new RegistrationList($this->answers->registrations($page->items, presentedTo: Caller::of($request)), $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }

    /**
     * Of a person's registrations, those with an attendance: their no-shows, as the ladder names them, or
     * those checked in at a meeting.
     *
     * @param  Attendance  $attendance  The attendance asked for.
     * @param  Person  $person  The person.
     * @param  list<Registration>  $registrations  Their registrations.
     * @return list<Registration> In the order given.
     */
    private function withAttendance(Attendance $attendance, Person $person, array $registrations): array
    {
        if ($attendance === Attendance::NoShow) {
            $missed = array_map(static fn (NoShow $noShow): int => $noShow->registration->id, $this->noShows->of([$person])[$person->id] ?? []);

            return array_values(array_filter($registrations, static fn (Registration $registration): bool => in_array($registration->id, $missed, true)));
        }
        $attended = $this->attendance->of($registrations);

        return array_values(array_filter($registrations, static fn (Registration $registration): bool => $attended[$registration->id]->attendance === Attendance::Attended));
    }
}
