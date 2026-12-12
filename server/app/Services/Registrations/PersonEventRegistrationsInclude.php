<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\Includes\RecordInclude;
use App\Contracts\NoShows\NoShows;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Events\Attendance;
use App\Enums\People\PersonInclude;
use App\Enums\Registrations\RegistrationSort;
use App\Http\Resources\Registrations\RegistrationList;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Services\Agreements\PersonAgreementsInclude;
use App\Support\Api\Caller;
use App\Support\Api\PageRequest;
use App\Support\NoShows\NoShow;
use App\Support\Refusal;
use App\Support\Registrations\RegistrationFilter;

/**
 * A person's registrations for events as an include of their read (docs/design.md API-25, R577, POR-8, ADM-2):
 * the first page of the list of every one, canceled ones included, the newest first, ten to a page, which
 * listPersonEventRegistrations goes on from. Both build their page here, so a page and its cursor are the same
 * wherever they are read; the list alone takes an order and an attendance besides.
 */
final readonly class PersonEventRegistrationsInclude implements RecordInclude
{
    /** How many registrations the include holds. */
    private const int SIZE = 10;

    /**
     * @param  RegistrationReader  $reader  The registrations.
     * @param  RegistrationResources  $resources  The answer for each.
     * @param  AttendanceReader  $attendance  Which were checked in at a meeting.
     * @param  NoShows  $noShows  Which are the person's no-shows.
     */
    public function __construct(
        private RegistrationReader $reader,
        private RegistrationResources $resources,
        private AttendanceReader $attendance,
        private NoShows $noShows,
    ) {}

    /**
     * One page of the person's registrations, in the order asked; or of those with one attendance (EVT-21):
     * the person's no-shows, as the no-show policy's ladder names them, or those checked in at a meeting, kept
     * before the page is cut. A registration for a class presents the documents its course carries that the
     * caller may read (CNT-7).
     *
     * @param  Person  $person  The person.
     * @param  PageRequest  $page  The page asked for.
     * @param  Caller  $caller  Who is calling.
     * @param  RegistrationSort  $sort  The order.
     * @param  ?Attendance  $attendance  The attendance asked for; null for every registration.
     * @return RegistrationList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(Person $person, PageRequest $page, Caller $caller, RegistrationSort $sort = RegistrationSort::CreatedAtDescending, ?Attendance $attendance = null): RegistrationList|Refusal
    {
        $shown = $attendance === null ? null : fn (array $registrations): array => $this->withAttendance($attendance, $person, array_values($registrations));
        $found = $this->reader->page(new RegistrationFilter(personKey: $person->id, sort: $sort), $page, $shown);
        if ($found instanceof Refusal) {
            return $found;
        }

        return new RegistrationList($this->resources->registrations($found->items, presentedTo: $caller), $found->nextCursor, $found->previousCursor, $found->totalSize, $found->totalSizeIsMore);
    }

    /**
     * Its name: eventRegistrations.
     */
    #[\Override]
    public function name(): PersonInclude
    {
        return PersonInclude::EventRegistrations;
    }

    /**
     * The list's own permission, and its mine twin.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::EventsEventRegistrationView, Permission::EventsEventRegistrationMineView];
    }

    /**
     * It asks no reauthentication, as the list asks none.
     */
    #[\Override]
    public function reauthentication(): Reauthentication
    {
        return Reauthentication::None;
    }

    /**
     * The list's own scopes.
     *
     * @return non-empty-list<TokenScope>
     */
    #[\Override]
    public function scopes(): array
    {
        return [TokenScope::Everything];
    }

    /**
     * None: the list names no private class of the person.
     */
    #[\Override]
    public function getVisibilityClass(): ?VisibilityClass
    {
        return null;
    }

    /**
     * The page, and each fact its rows name (their events, the meetings, courses and prices of those, the
     * check-ins, the no-shows and the documents presented) read once for the page at each step that names it,
     * however many rows it holds, sixty-six; and whom each document asked is for, read once for each set the
     * documents are for however many records the sets name (AGR-4), at most twenty-nine more, as the person's
     * agreements measure it with a document for every set ({@see PersonAgreementsInclude::statements()}). Two
     * more count the list's total.
     */
    #[\Override]
    public function statements(): int
    {
        return 95;
    }

    /**
     * The list that goes on from its cursor.
     */
    #[\Override]
    public function getListOperationId(): string
    {
        return 'listPersonEventRegistrations';
    }

    /**
     * Ten, as the person's page shows the latest.
     */
    #[\Override]
    public function size(): int
    {
        return self::SIZE;
    }

    /**
     * None: it is a list.
     */
    #[\Override]
    public function resource(): ?string
    {
        return null;
    }

    /**
     * The first page of the person's registrations, the newest first, with the list's total.
     *
     * @param  object  $record  The person, a {@see Person}.
     * @param  Caller  $caller  Who is calling.
     *
     * @throws \LogicException When the record is not a person.
     */
    #[\Override]
    public function resolve(object $record, Caller $caller): RegistrationList|Refusal
    {
        if (! $record instanceof Person) {
            throw new \LogicException('The registrations are an include of a person.');
        }

        return $this->page($record, new PageRequest(null, self::SIZE, returnTotalSize: true), $caller);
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
            $missed = array_map(static fn (NoShow $noShow): int => $noShow->registration->id, $this->noShows->getByPerson([$person])[$person->id] ?? []);

            return array_values(array_filter($registrations, static fn (Registration $registration): bool => in_array($registration->id, $missed, true)));
        }
        $attended = $this->attendance->of($registrations);

        return array_values(array_filter($registrations, static fn (Registration $registration): bool => $attended[$registration->id]->attendance === Attendance::Attended));
    }
}
