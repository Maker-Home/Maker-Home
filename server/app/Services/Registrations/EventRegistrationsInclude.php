<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\Includes\RecordInclude;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Events\EventInclude;
use App\Http\Resources\Registrations\RegistrantList;
use App\Models\Events\Event;
use App\Support\Api\Caller;
use App\Support\Api\PageRequest;
use App\Support\Refusal;
use App\Support\Registrations\RegistrationFilter;

/**
 * Who is registered for an event as an include of its read (docs/design.md API-25, R577, EVT-9, EVT-12): the
 * first page of its roster, the first registered first, canceled ones included, fifty to a page, which
 * listEventRegistrations goes on from. Both build their page here, so a page and its cursor are the same wherever
 * they are read. An instructor of the class is given every person, and only what taking attendance needs.
 */
final readonly class EventRegistrationsInclude implements RecordInclude
{
    /** How many registrations the include holds, as the event's page shows a page of its roster. */
    public const int SIZE = 50;

    /** The most statements a page is read in, its total included. */
    private const int STATEMENTS = 66;

    /**
     * @param  RegistrationReader  $reader  The registrations.
     * @param  RegistrationResources  $resources  The answer for each.
     * @param  RosterAuthorization  $authorization  Whom the caller is given, and how much of each.
     */
    public function __construct(
        private RegistrationReader $reader,
        private RegistrationResources $resources,
        private RosterAuthorization $authorization,
    ) {}

    /**
     * One page of who is registered for the event.
     *
     * @param  Event  $event  The event.
     * @param  PageRequest  $page  The page asked for.
     * @param  Caller  $caller  Who is calling.
     * @return RegistrantList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(Event $event, PageRequest $page, Caller $caller): RegistrantList|Refusal
    {
        $found = $this->reader->page(new RegistrationFilter(eventKey: $event->id), $page, fn (array $registrations): array => $this->authorization->shown($caller, $event, $registrations));
        if ($found instanceof Refusal) {
            return $found;
        }

        return new RegistrantList($this->resources->registrants($event, $found->items, $this->authorization->whole($caller), $caller), $found->nextCursor, $found->previousCursor, $found->totalSize, $found->totalSizeIsMore);
    }

    /**
     * Its name: registrations.
     */
    #[\Override]
    public function name(): EventInclude
    {
        return EventInclude::Registrations;
    }

    /**
     * The list's own permission, and its mine twin, which an instructor of the class holds.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::EventsEventRosterView, Permission::EventsEventRosterMineView];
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
     * The page, and each fact its rows name (their people, what they have signed, their attendance, no-shows and
     * money), read once for the page at each step that names it, however many rows it holds. Two more count the
     * list's total.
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
        return 'listEventRegistrations';
    }

    /**
     * Fifty, as the event's page shows its roster.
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
     * The first page of who is registered, with the list's total.
     *
     * @param  object  $record  The event, an {@see Event}.
     * @param  Caller  $caller  Who is calling.
     *
     * @throws \LogicException When the record is not an event.
     */
    #[\Override]
    public function resolve(object $record, Caller $caller): RegistrantList|Refusal
    {
        if (! $record instanceof Event) {
            throw new \LogicException('The registrations are an include of an event.');
        }

        return $this->page($record, new PageRequest(null, self::SIZE, returnTotalSize: true), $caller);
    }
}
