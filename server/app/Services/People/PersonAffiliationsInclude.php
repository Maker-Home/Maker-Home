<?php

declare(strict_types=1);

namespace App\Services\People;

use App\Contracts\Includes\RecordInclude;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\People\PersonInclude;
use App\Http\Resources\People\Affiliation;
use App\Models\People\Affiliation as AffiliationRecord;
use App\Models\People\Person;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Refusal;

/**
 * A person's affiliations for a lower price as an include of their read (docs/design.md API-25, MEM-23): the
 * first page of the list of their affiliations, ended ones included, newest first, at the list's own default
 * size, which listPersonAffiliations goes on from. Both build their page here, so a page and its cursor are the
 * same wherever they are read.
 */
final readonly class PersonAffiliationsInclude implements RecordInclude
{
    /**
     * @param  Affiliations  $affiliations  The affiliations.
     * @param  AffiliationTypes  $types  Their types.
     * @param  IntegrationKeyService  $keys  The integration keys that recorded or ended affiliations.
     */
    public function __construct(
        private Affiliations $affiliations,
        private AffiliationTypes $types,
        private IntegrationKeyService $keys,
    ) {}

    /**
     * One page of the person's affiliations, newest first, each with its type and who recorded and ended it.
     *
     * @param  Person  $person  The person.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<Affiliation>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(Person $person, PageRequest $page): Page|Refusal
    {
        $found = $this->affiliations->page($person, $page);
        if ($found instanceof Refusal) {
            return $found;
        }

        return $found->withItems($this->getResources($person, $found->items));
    }

    /**
     * The answers for some affiliations of one person, read together.
     *
     * @param  Person  $person  Who holds them.
     * @param  list<AffiliationRecord>  $affiliations  The affiliations.
     * @return list<Affiliation>
     */
    public function getResources(Person $person, array $affiliations): array
    {
        $today = $this->affiliations->today();
        $types = $this->types->byKeys(array_map(static fn (AffiliationRecord $affiliation): int => $affiliation->affiliation_type_id, $affiliations));
        $people = $this->affiliations->actorsOf($affiliations);
        $keyIds = [];
        foreach ($affiliations as $affiliation) {
            $keyIds[] = $affiliation->recorded_by_integration_key_id;
            $keyIds[] = $affiliation->ended_by_integration_key_id;
        }
        $keys = $this->keys->referencesOf($keyIds);

        return array_map(static fn (AffiliationRecord $affiliation): Affiliation => Affiliation::of(
            $affiliation,
            $person,
            $types[$affiliation->affiliation_type_id] ?? throw new \LogicException('An affiliation names a type on file.'),
            $today,
            $affiliation->recorded_by_person_id === null ? null : ($people[$affiliation->recorded_by_person_id] ?? null),
            $affiliation->recorded_by_integration_key_id === null ? null : ($keys[$affiliation->recorded_by_integration_key_id] ?? null),
            $affiliation->ended_by_person_id === null ? null : ($people[$affiliation->ended_by_person_id] ?? null),
            $affiliation->ended_by_integration_key_id === null ? null : ($keys[$affiliation->ended_by_integration_key_id] ?? null),
        ), $affiliations);
    }

    /**
     * The answer for one affiliation, as the list gives it; null where its person is no longer on file.
     *
     * @param  AffiliationRecord  $affiliation  The affiliation.
     */
    public function getResource(AffiliationRecord $affiliation): ?Affiliation
    {
        $person = Person::query()->whereKey($affiliation->person_id)->first();

        return $person === null ? null : $this->getResources($person, [$affiliation])[0];
    }

    /**
     * Its name: affiliations.
     */
    #[\Override]
    public function name(): PersonInclude
    {
        return PersonInclude::Affiliations;
    }

    /**
     * The list's own permissions.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::MembersAffiliationView, Permission::MembersAffiliationMineView];
    }

    /**
     * It asks no reauthentication.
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
     * None: its list names no private class of the person.
     */
    #[\Override]
    public function getVisibilityClass(): ?VisibilityClass
    {
        return null;
    }

    /**
     * The statements that read the page, which do not grow with the number of affiliations: the affiliations, their
     * types, the people and the keys who recorded and ended them. Two more count the list's total.
     */
    #[\Override]
    public function statements(): int
    {
        return 6;
    }

    /**
     * The list that goes on from its cursor.
     */
    #[\Override]
    public function getListOperationId(): string
    {
        return 'listPersonAffiliations';
    }

    /**
     * The list's own default page.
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
     * The first page of the person's affiliations, with the list's total.
     *
     * @param  object  $record  The person, a {@see Person}.
     * @param  Caller  $caller  Who is calling.
     * @return Page<Affiliation>|Refusal
     *
     * @throws \LogicException When the record is not a person.
     */
    #[\Override]
    public function resolve(object $record, Caller $caller): Page|Refusal
    {
        if (! $record instanceof Person) {
            throw new \LogicException('The affiliations are an include of a person.');
        }

        return $this->page($record, new PageRequest(null, PageRequest::DEFAULT_LIMIT, returnTotalSize: true));
    }
}
