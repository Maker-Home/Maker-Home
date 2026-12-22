<?php

declare(strict_types=1);

namespace App\Services\TimeEntries;

use App\Contracts\Includes\RecordInclude;
use App\Contracts\Sessions\TimedSessions;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Sessions\SessionInclude;
use App\Http\Resources\TimeEntries\TimeEntryList;
use App\Models\Sessions\Session;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Refusal;

/**
 * When each instructor of a session was to start and end it, and when they did, as an include of its read
 * (docs/design.md API-25, R577, INS-1, INS-2, POR-12): the first page of its entries, by name, ten to a page,
 * which listSessionTimeEntries goes on from. Both build their page here, so a page and its cursor are the same
 * wherever they are read. An instructor who reaches the session only through teaching it is given their own
 * entry alone (INS-7), and a session that is not timed gives none.
 */
final readonly class SessionTimeEntriesInclude implements RecordInclude
{
    /** How many entries the include holds: a session's instructors fit on one page. */
    public const int SIZE = 10;

    /**
     * @param  TimeEntryResources  $resources  The entries, and whose the caller is given.
     * @param  TimedSessions  $timed  Whether the session is timed.
     */
    public function __construct(
        private TimeEntryResources $resources,
        private TimedSessions $timed,
    ) {}

    /**
     * One page of the session's entries, none for a session that is not timed.
     *
     * @param  Session  $session  The session.
     * @param  PageRequest  $page  The page asked for.
     * @param  Caller  $caller  Who is calling, whose own entry alone an instructor is given.
     * @return TimeEntryList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(Session $session, PageRequest $page, Caller $caller): TimeEntryList|Refusal
    {
        if (! $this->timed->isTimed($session)) {
            $none = Page::empty($page);

            return new TimeEntryList([], null, null, $none->totalSize, $none->totalSizeIsMore);
        }
        $found = $this->resources->page($session, $page, $this->resources->onlyPersonOf($caller, $session));
        if ($found instanceof Refusal) {
            return $found;
        }

        return new TimeEntryList($found->items, $found->nextCursor, $found->previousCursor, $found->totalSize, $found->totalSizeIsMore);
    }

    /**
     * Its name: timeEntries.
     */
    #[\Override]
    public function name(): SessionInclude
    {
        return SessionInclude::TimeEntries;
    }

    /**
     * The list's own permission, and its mine twin, which an instructor of the session holds.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::EventsTimeEntryView, Permission::EventsTimeEntryMineView];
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
     * Whether the session is timed; whose entries the caller is given, by the relationship and by a role; the
     * session's instructors, its stored entries, the people they name who no longer teach it and those who
     * corrected one; and the integration keys that corrected one. Two more count the list's total.
     */
    #[\Override]
    public function statements(): int
    {
        return 14;
    }

    /**
     * The list that goes on from its cursor.
     */
    #[\Override]
    public function getListOperationId(): string
    {
        return 'listSessionTimeEntries';
    }

    /**
     * Ten, as a session's instructors fit on one page.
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
     * The first page of the session's entries, with the list's total.
     *
     * @param  object  $record  The session, a {@see Session}.
     * @param  Caller  $caller  Who is calling.
     *
     * @throws \LogicException When the record is not a session.
     */
    #[\Override]
    public function resolve(object $record, Caller $caller): TimeEntryList|Refusal
    {
        if (! $record instanceof Session) {
            throw new \LogicException('The time entries are an include of a session.');
        }

        return $this->page($record, new PageRequest(null, self::SIZE, returnTotalSize: true), $caller);
    }
}
