<?php

declare(strict_types=1);

namespace App\Services\People;

use App\Contracts\Includes\RecordInclude;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\People\PersonInclude;
use App\Http\Resources\People\Proof;
use App\Models\People\Person;
use App\Models\People\Proof as ProofRecord;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Refusal;

/**
 * A person's proofs for a lower price as an include of their read (docs/design.md API-25, MEM-23): the
 * first page of the list of their proofs, ended ones included, newest first, at the list's own default
 * size, which listPersonProofs goes on from. Both build their page here, so a page and its cursor are the
 * same wherever they are read.
 */
final readonly class PersonProofsInclude implements RecordInclude
{
    /**
     * @param  Proofs  $proofs  The proofs.
     * @param  ProofTypes  $types  Their types.
     * @param  IntegrationKeyService  $keys  The integration keys that recorded or ended proofs.
     */
    public function __construct(
        private Proofs $proofs,
        private ProofTypes $types,
        private IntegrationKeyService $keys,
    ) {}

    /**
     * One page of the person's proofs, newest first, each with its type and who recorded and ended it.
     *
     * @param  Person  $person  The person.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<Proof>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(Person $person, PageRequest $page): Page|Refusal
    {
        $found = $this->proofs->page($person, $page);
        if ($found instanceof Refusal) {
            return $found;
        }

        return $found->withItems($this->answers($person, $found->items));
    }

    /**
     * The answers for some proofs of one person, read together.
     *
     * @param  Person  $person  Who showed them.
     * @param  list<ProofRecord>  $proofs  The proofs.
     * @return list<Proof>
     */
    public function answers(Person $person, array $proofs): array
    {
        $today = $this->proofs->today();
        $types = $this->types->byKeys(array_map(static fn (ProofRecord $proof): int => $proof->proof_type_id, $proofs));
        $people = $this->proofs->actorsOf($proofs);
        $keyIds = [];
        foreach ($proofs as $proof) {
            $keyIds[] = $proof->recorded_by_integration_key_id;
            $keyIds[] = $proof->ended_by_integration_key_id;
        }
        $keys = $this->keys->referencesOf($keyIds);

        return array_map(static fn (ProofRecord $proof): Proof => Proof::of(
            $proof,
            $person,
            $types[$proof->proof_type_id] ?? throw new \LogicException('A proof names a type on file.'),
            $today,
            $proof->recorded_by_person_id === null ? null : ($people[$proof->recorded_by_person_id] ?? null),
            $proof->recorded_by_integration_key_id === null ? null : ($keys[$proof->recorded_by_integration_key_id] ?? null),
            $proof->ended_by_person_id === null ? null : ($people[$proof->ended_by_person_id] ?? null),
            $proof->ended_by_integration_key_id === null ? null : ($keys[$proof->ended_by_integration_key_id] ?? null),
        ), $proofs);
    }

    /**
     * The answer for one proof, as the list gives it; null where its person is no longer on file.
     *
     * @param  ProofRecord  $proof  The proof.
     */
    public function answerOf(ProofRecord $proof): ?Proof
    {
        $person = Person::query()->whereKey($proof->person_id)->first();

        return $person === null ? null : $this->answers($person, [$proof])[0];
    }

    /**
     * Its name: proofs.
     */
    #[\Override]
    public function name(): PersonInclude
    {
        return PersonInclude::Proofs;
    }

    /**
     * The list's own permissions.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::MembersProofView, Permission::MembersProofMineView];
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
    public function namesClass(): ?VisibilityClass
    {
        return null;
    }

    /**
     * The statements that read the page, which do not grow with the number of proofs: the proofs, their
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
    public function continuedBy(): string
    {
        return 'listPersonProofs';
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
     * The first page of the person's proofs, with the list's total.
     *
     * @param  object  $record  The person, a {@see Person}.
     * @param  Caller  $caller  Who is calling.
     * @return Page<Proof>|Refusal
     *
     * @throws \LogicException When the record is not a person.
     */
    #[\Override]
    public function give(object $record, Caller $caller): Page|Refusal
    {
        if (! $record instanceof Person) {
            throw new \LogicException('The proofs are an include of a person.');
        }

        return $this->page($record, new PageRequest(null, PageRequest::DEFAULT_LIMIT, returnTotalSize: true));
    }
}
