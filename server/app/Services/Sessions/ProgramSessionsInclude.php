<?php

declare(strict_types=1);

namespace App\Services\Sessions;

use App\Contracts\Includes\RecordInclude;
use App\Contracts\People\PersonRepository;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Programs\ProgramInclude;
use App\Enums\Sessions\SessionState;
use App\Http\Resources\Calendar\SessionList;
use App\Models\Programs\Program;
use App\Services\Memberships\MembershipDays;
use App\Support\Api\Caller;
use App\Support\Api\PageRequest;
use App\Support\Refusal;
use App\Support\Sessions\CalendarFilter;

/**
 * A program's coming classes as an include of its read (docs/design.md API-25, R577, EVT-1): the first page of its
 * events from today on, in every state, the soonest first, twenty to a page, which listProgramSessions goes on from.
 * Both build their page here, so a page and its cursor are the same wherever they are read. Each class is
 * answered as the calendar answers it to a caller who reads every session.
 */
final readonly class ProgramSessionsInclude implements RecordInclude
{
    /** How many classes the include holds, as the program's page shows its coming sessiones. */
    public const int SIZE = 20;

    /** The most statements a page is read in, its total included. */
    private const int STATEMENTS = 130;

    /**
     * @param  SessionLists  $lists  The calendar.
     * @param  SessionResources  $resources  The answer for each.
     * @param  ProgramAudiences  $audiences  Who the caller is to the calendar, and the stamp of a use where a draft or a private session is given.
     * @param  PersonRepository  $people  The person signed in.
     * @param  MembershipDays  $days  Today, in the organization's time zone.
     */
    public function __construct(
        private SessionLists $lists,
        private SessionResources $resources,
        private ProgramAudiences $audiences,
        private PersonRepository $people,
        private MembershipDays $days,
    ) {}

    /**
     * One page of the program's classes from today on, the soonest first.
     *
     * @param  Program  $program  The program.
     * @param  PageRequest  $page  The page asked for.
     * @param  Caller  $caller  Who is calling, who reads every session.
     * @param  bool  $stamped  Whether the use of what gives a draft or a private session is stamped (PRM-8), as the list does; the include reads and never writes.
     * @return SessionList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(Program $program, PageRequest $page, Caller $caller, bool $stamped = false): SessionList|Refusal
    {
        $everySession = $this->audiences->readsEverySession($caller);
        $filter = new CalendarFilter(from: $this->days->today(), until: null, programId: $program->publicId()->value, states: $everySession ? SessionState::cases() : []);
        $viewer = $this->audiences->viewerOf($caller);
        $found = $this->lists->calendar($filter, $viewer->isMember(), $page, [], $everySession);
        if ($found instanceof Refusal) {
            return $found;
        }
        if ($everySession && $stamped) {
            $this->audiences->stampWhereHidden($caller, $found->items);
        }
        $personId = $caller->signedInPersonId();
        $person = $personId === null ? null : $this->people->find($personId->value);

        return new SessionList($this->resources->calendar($found->items, $viewer, $person, asking: $caller, everySession: $everySession), $found->nextCursor, $found->previousCursor, $found->totalSize, $found->totalSizeIsMore);
    }

    /**
     * Its name: sessions.
     */
    #[\Override]
    public function name(): ProgramInclude
    {
        return ProgramInclude::Sessions;
    }

    /**
     * The list's own permission: reading every session.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::EventsSessionView];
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
     * None: the list names no private class of a person.
     */
    #[\Override]
    public function getVisibilityClass(): ?VisibilityClass
    {
        return null;
    }

    /**
     * The page, and each fact its sessions name (their areas, program, categories, prices, instructors and seats), read once for the page at each step that names it, however many sessions it holds. Two more count the list's total.
     */
    #[\Override]
    public function statements(): int
    {
        return self::STATEMENTS;
    }

    /**
     * The list that goes on from its cursor.
     */
    #[\Override]
    public function getListOperationId(): string
    {
        return 'listProgramSessions';
    }

    /**
     * 20, as the page that draws them shows a page of them.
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
     * The first page, with the list's total.
     *
     * @param  object  $record  The program, a {@see Program}.
     * @param  Caller  $caller  Who is calling.
     *
     * @throws \LogicException When the record is not a program.
     */
    #[\Override]
    public function resolve(object $record, Caller $caller): SessionList|Refusal
    {
        if (! $record instanceof Program) {
            throw new \LogicException('The events are an include of a program.');
        }

        return $this->page($record, new PageRequest(null, self::SIZE, returnTotalSize: true), $caller);
    }
}
