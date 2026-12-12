<?php

declare(strict_types=1);

namespace App\Services\NoShows;

use App\Contracts\Includes\RecordInclude;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\People\PersonInclude;
use App\Http\Resources\NoShows\PersonNoShow;
use App\Models\People\Person;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Refusal;

/**
 * A person's history of no-shows as an include of their read (docs/design.md API-25, R577, EVT-21): the first
 * page of the list of every no-show they have, the newest class first, at the list's own default size, which
 * listPersonNoShows goes on from. Both read their page here, so a page and its cursor are the same wherever
 * they are read.
 */
final readonly class PersonNoShowsInclude implements RecordInclude
{
    /**
     * @param  PersonNoShowHistory  $history  The person's no-shows.
     */
    public function __construct(
        private PersonNoShowHistory $history,
    ) {}

    /**
     * One page of the person's no-shows.
     *
     * @param  Person  $person  The person.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<PersonNoShow>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(Person $person, PageRequest $page): Page|Refusal
    {
        return $this->history->page($person, $page);
    }

    /**
     * Its name: noShows.
     */
    #[\Override]
    public function name(): PersonInclude
    {
        return PersonInclude::NoShows;
    }

    /**
     * The list's own permission, which no relationship gives.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::EventsRegistrationBlockView];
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
     * Twenty-six: the person's ladder of no-shows, read whole, and each fact the page's rows name, read once for the
     * page.
     */
    #[\Override]
    public function statements(): int
    {
        return 26;
    }

    /**
     * The list that goes on from its cursor.
     */
    #[\Override]
    public function getListOperationId(): string
    {
        return 'listPersonNoShows';
    }

    /**
     * Fifty, the list's own default page.
     */
    #[\Override]
    public function size(): int
    {
        return PageRequest::DEFAULT_LIMIT;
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
     * The first page of the person's no-shows, with the list's total.
     *
     * @param  object  $record  The person, a {@see Person}.
     * @param  Caller  $caller  Who is calling.
     * @return Page<PersonNoShow>|Refusal
     *
     * @throws \LogicException When the record is not a person.
     */
    #[\Override]
    public function resolve(object $record, Caller $caller): Page|Refusal
    {
        if (! $record instanceof Person) {
            throw new \LogicException('The no-shows are an include of a person.');
        }

        return $this->page($record, new PageRequest(null, PageRequest::DEFAULT_LIMIT, returnTotalSize: true));
    }
}
