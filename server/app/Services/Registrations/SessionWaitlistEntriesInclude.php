<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\Includes\RecordInclude;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Sessions\SessionInclude;
use App\Http\Resources\Registrations\WaitlistEntryList;
use App\Models\Sessions\Session;
use App\Support\Api\Caller;
use App\Support\Api\PageRequest;
use App\Support\Refusal;

/**
 * The places on a session's waitlist, as an include of its read (docs/design.md API-25, R577, EVT-31): the first page
 * of listSessionWaitlistEntries, by joining, in every state, a hundred to a page, which the list goes on from.
 */
final readonly class SessionWaitlistEntriesInclude implements RecordInclude
{
    /** How many places the include holds. */
    public const int SIZE = 100;

    /**
     * @param  WaitlistReader  $reader  The places.
     * @param  WaitlistResources  $resources  Each row.
     * @param  RegistrationChecks  $checks  Whether the session still takes registrations.
     */
    public function __construct(
        private WaitlistReader $reader,
        private WaitlistResources $resources,
        private RegistrationChecks $checks,
    ) {}

    /**
     * Its name: waitlistEntries.
     */
    #[\Override]
    public function name(): SessionInclude
    {
        return SessionInclude::WaitlistEntries;
    }

    /**
     * The list's own permission, which no relationship gives.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::EventsSessionWaitlistEntryView];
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
     * Whether the session takes registrations; the places, their people, their seats asked and their offers. Two more count the list's total.
     */
    #[\Override]
    public function statements(): int
    {
        return 12;
    }

    /**
     * The list that goes on from its cursor.
     */
    #[\Override]
    public function getListOperationId(): string
    {
        return 'listSessionWaitlistEntries';
    }

    /**
     * A hundred, the page a session's page shows.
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
     * The first page of the session's waitlist, with the list's total.
     *
     * @param  object  $record  The session, a {@see Session}.
     * @param  Caller  $caller  Who is calling.
     *
     * @throws \LogicException When the record is not a session.
     */
    #[\Override]
    public function resolve(object $record, Caller $caller): WaitlistEntryList|Refusal
    {
        if (! $record instanceof Session) {
            throw new \LogicException('The waitlist entries are an include of a session.');
        }
        $page = $this->reader->page($record, null, null, $this->checks->openRefusal($record) === null ? [] : [$record->id], new PageRequest(null, self::SIZE, returnTotalSize: true));
        if ($page instanceof Refusal) {
            return $page;
        }

        return new WaitlistEntryList($this->resources->of($page->items, true, true), $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }
}
