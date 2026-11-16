<?php

declare(strict_types=1);

namespace App\Services\People;

use App\Contracts\Includes\RecordInclude;
use App\Enums\Catalogue\FreshProof;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\People\PersonInclude;
use App\Http\Resources\Roles\PersonSummary;
use App\Models\People\Person;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\People\PossibleDuplicate;
use App\Support\Refusal;

/**
 * The people a person looks like, as an include of their read (docs/design.md API-25, R577, MEM-14,
 * R602): the first page of the list of their likely duplicates, by name, ten to a page, which
 * listPossibleDuplicates goes on from. A candidate whose name the caller may not see is in no page.
 * Both build their page here, so a page and its cursor are the same wherever they are read.
 */
final readonly class PersonPossibleDuplicatesInclude implements RecordInclude
{
    /** How many candidates the include holds. */
    private const int SIZE = 10;

    /**
     * @param  PersonListing  $listing  Pages the candidates.
     * @param  PersonViews  $views  Whose names the caller may see.
     */
    public function __construct(
        private PersonListing $listing,
        private PersonViews $views,
    ) {}

    /**
     * One page of the people a person looks like, of those whose name the caller may see.
     *
     * @param  Person  $person  The person.
     * @param  Caller  $caller  Who is calling.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<PersonSummary>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(Person $person, Caller $caller, PageRequest $page): Page|Refusal
    {
        $candidates = $this->listing->duplicates($person, $page, fn (array $people): array => $this->views->nameable($people, $caller));
        if ($candidates instanceof Refusal) {
            return $candidates;
        }

        return new Page(array_map(static fn (PossibleDuplicate $duplicate): PersonSummary => PersonSummary::of($duplicate->person), $candidates->items), $candidates->nextCursor);
    }

    /**
     * Its name: possibleDuplicates.
     */
    #[\Override]
    public function name(): PersonInclude
    {
        return PersonInclude::PossibleDuplicates;
    }

    /**
     * The list's own permission.
     */
    #[\Override]
    public function permission(): Permission
    {
        return Permission::MembersPersonList;
    }

    /**
     * It asks no proof.
     */
    #[\Override]
    public function proof(): FreshProof
    {
        return FreshProof::None;
    }

    /**
     * The list's own scope.
     *
     * @return non-empty-list<TokenScope>
     */
    #[\Override]
    public function scopes(): array
    {
        return [TokenScope::Everything];
    }

    /**
     * The statements that read the page, which do not grow with the person's contact points or the
     * candidates: those that find the candidates, and those that ask once whose names the caller may see.
     */
    #[\Override]
    public function statements(): int
    {
        return 11;
    }

    /**
     * The list that goes on from its cursor.
     */
    #[\Override]
    public function continuedBy(): string
    {
        return 'listPossibleDuplicates';
    }

    /**
     * Ten, as an admin's page of a person shows them.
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
     * The first page of the people the person looks like.
     *
     * @param  object  $record  The person, a {@see Person}.
     * @param  Caller  $caller  Who is calling.
     * @return Page<PersonSummary>|Refusal
     *
     * @throws \LogicException When the record is not a person.
     */
    #[\Override]
    public function give(object $record, Caller $caller): Page|Refusal
    {
        if (! $record instanceof Person) {
            throw new \LogicException('The possible duplicates are an include of a person.');
        }

        return $this->page($record, $caller, new PageRequest(null, self::SIZE));
    }
}
