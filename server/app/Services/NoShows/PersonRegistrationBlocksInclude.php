<?php

declare(strict_types=1);

namespace App\Services\NoShows;

use App\Contracts\Includes\KeptByFilter;
use App\Contracts\Includes\RecordInclude;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\People\PersonInclude;
use App\Http\Resources\NoShows\RegistrationBlock;
use App\Models\People\Person;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Refusal;

/**
 * A person's registration blocks, as an include of their read (docs/design.md API-25, R577, EVT-21): the first page of
 * the list of blocks with the person as its filter, of every status, fifty to a page, which listRegistrationBlocks goes
 * on from with the same filter. The page is read as the list reads it, so a page and its cursor are the same
 * wherever they are read.
 */
final readonly class PersonRegistrationBlocksInclude implements KeptByFilter, RecordInclude
{
    /** How many blocks the include holds. */
    public const int SIZE = 50;

    /**
     * @param  RegistrationBlockRecords  $records  The blocks.
     * @param  RegistrationBlockResources  $resources  Each row.
     * @param  RegistrationBlockTerms  $terms  The moment the blocks' statuses are worked out at.
     */
    public function __construct(
        private RegistrationBlockRecords $records,
        private RegistrationBlockResources $resources,
        private RegistrationBlockTerms $terms,
    ) {}

    /**
     * Its name: registrationBlocks.
     */
    #[\Override]
    public function name(): PersonInclude
    {
        return PersonInclude::RegistrationBlocks;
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
     * None: the list names no private class of a person.
     */
    #[\Override]
    public function getVisibilityClass(): ?VisibilityClass
    {
        return null;
    }

    /**
     * The blocks the caller is given, and their people and no-shows. Two more count the list's total.
     */
    #[\Override]
    public function statements(): int
    {
        return 8;
    }

    /**
     * The list that goes on from its cursor.
     */
    #[\Override]
    public function getListOperationId(): string
    {
        return 'listRegistrationBlocks';
    }

    /**
     * Fifty, the list's own default page.
     */
    #[\Override]
    public function size(): int
    {
        return self::SIZE;
    }

    /**
     * The list's filter personId, the person read.
     *
     * @return non-empty-list<string>
     */
    #[\Override]
    public function getListFilters(): array
    {
        return ['personId'];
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
     * The first page of the person's blocks, with the list's total.
     *
     * @param  object  $record  The person, a {@see Person}.
     * @param  Caller  $caller  Who is calling.
     * @return Page<RegistrationBlock>|Refusal
     *
     * @throws \LogicException When the record is not a person.
     */
    #[\Override]
    public function resolve(object $record, Caller $caller): Page|Refusal
    {
        if (! $record instanceof Person) {
            throw new \LogicException('The registration blocks are an include of a person.');
        }
        $page = $this->records->page([], $record->public_id, $this->terms->now(), new PageRequest(null, self::SIZE, returnTotalSize: true), $caller);
        if ($page instanceof Refusal) {
            return $page;
        }

        return $page->withItems($this->resources->of($page->items));
    }
}
