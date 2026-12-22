<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\Access\AccessRegistrations;
use App\Contracts\Includes\RecordInclude;
use App\Enums\Access\AccessAction;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Sessions\SessionInclude;
use App\Http\Resources\Access\AccessRecordList;
use App\Models\Sessions\Session;
use App\Services\Access\AccessRecordFilters;
use App\Services\Access\AccessRecords;
use App\Support\Api\Caller;
use App\Support\Api\PageRequest;
use App\Support\Refusal;

/**
 * A session's access record, as an include of its read (docs/design.md API-25, R577, EVT-37, ACC-13): the first page
 * of listSessionAccessRecords, every check made with start of a pass of the session and every unlock of it, newest
 * first, twenty-five to a page, which the list goes on from. It asks a recent reauthentication, as the list does.
 */
final readonly class SessionAccessRecordsInclude implements RecordInclude
{
    /** How many checks the include holds. */
    public const int SIZE = 25;

    /**
     * @param  AccessRecords  $records  The checks.
     * @param  AccessRegistrations  $registrations  The session's passes.
     */
    public function __construct(
        private AccessRecords $records,
        private AccessRegistrations $registrations,
    ) {}

    /**
     * Its name: accessRecords.
     */
    #[\Override]
    public function name(): SessionInclude
    {
        return SessionInclude::AccessRecords;
    }

    /**
     * The list's own permission, which no relationship gives.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::EventsRegistrationView];
    }

    /**
     * A recent reauthentication, as the list asks one.
     */
    #[\Override]
    public function reauthentication(): Reauthentication
    {
        return Reauthentication::Recent;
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
     * The session's passes; the checks, and their people, places and hardware. Two more count the list's total.
     */
    #[\Override]
    public function statements(): int
    {
        return 10;
    }

    /**
     * The list that goes on from its cursor.
     */
    #[\Override]
    public function getListOperationId(): string
    {
        return 'listSessionAccessRecords';
    }

    /**
     * Twenty-five, the page a session's page shows.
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
     * The first page of the session's checks, with the list's total.
     *
     * @param  object  $record  The session, a {@see Session}.
     * @param  Caller  $caller  Who is calling.
     *
     * @throws \LogicException When the record is not a session.
     */
    #[\Override]
    public function resolve(object $record, Caller $caller): AccessRecordList|Refusal
    {
        if (! $record instanceof Session) {
            throw new \LogicException('The access records are an include of a session.');
        }
        $page = $this->records->page(new PageRequest(null, self::SIZE, returnTotalSize: true), new AccessRecordFilters(
            within: null,
            allowed: null,
            sessionPasses: $this->registrations->listSessionPassKeys($record->id),
            action: AccessAction::Start,
            unlocksOfSession: $record->id,
        ));
        if ($page instanceof Refusal) {
            return $page;
        }

        return new AccessRecordList($this->records->getResources($page->items, $caller), $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }
}
