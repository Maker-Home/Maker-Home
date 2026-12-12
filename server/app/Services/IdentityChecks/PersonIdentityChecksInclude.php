<?php

declare(strict_types=1);

namespace App\Services\IdentityChecks;

use App\Contracts\Includes\RecordInclude;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\People\PersonInclude;
use App\Http\Resources\IdentityChecks\IdentityCheck;
use App\Models\IdentityChecks\IdentityCheck as IdentityCheckRecord;
use App\Models\People\Person;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Refusal;

/**
 * A person's identity checks as an include of their read (docs/design.md API-25, R577, MEM-18): the first
 * page of the list of their checks, newest first, at the list's own default size, which
 * listIdentityChecks goes on from. Both build their page here, so a page and its cursor are the same
 * wherever they are read.
 */
final readonly class PersonIdentityChecksInclude implements RecordInclude
{
    /**
     * @param  IdentityChecks  $checks  The checks.
     * @param  IntegrationKeyService  $keys  The integration keys that recorded checks.
     */
    public function __construct(
        private IdentityChecks $checks,
        private IntegrationKeyService $keys,
    ) {}

    /**
     * One page of the person's checks, newest first, each with who made it: an admin, or an integration key.
     *
     * @param  Person  $person  The person.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<IdentityCheck>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(Person $person, PageRequest $page): Page|Refusal
    {
        $found = $this->checks->page($person, $page);
        if ($found instanceof Refusal) {
            return $found;
        }
        $checkers = $this->checks->checkersOf($found->items);
        $keys = $this->keys->referencesOf(array_map(static fn (IdentityCheckRecord $check): ?int => $check->checked_by_integration_key_id, $found->items));

        return $found->withItems(array_map(static fn (IdentityCheckRecord $check): IdentityCheck => IdentityCheck::of(
            $check,
            $person,
            $check->checked_by_person_id === null ? null : ($checkers[$check->checked_by_person_id] ?? null),
            $check->checked_by_integration_key_id === null ? null : ($keys[$check->checked_by_integration_key_id] ?? null),
        ), $found->items));
    }

    /**
     * Its name: identityChecks.
     */
    #[\Override]
    public function name(): PersonInclude
    {
        return PersonInclude::IdentityChecks;
    }

    /**
     * The list's own permission.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::MembersIdentityCheckView, Permission::MembersIdentityCheckMineView];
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
     * The statements that read the page, which do not grow with the number of checks: the checks and the
     * people who made them. Two more count the list's total.
     */
    #[\Override]
    public function statements(): int
    {
        return 4;
    }

    /**
     * The list that goes on from its cursor.
     */
    #[\Override]
    public function getListOperationId(): string
    {
        return 'listIdentityChecks';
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
     * The first page of the person's checks, with the list's total.
     *
     * @param  object  $record  The person, a {@see Person}.
     * @param  Caller  $caller  Who is calling.
     * @return Page<IdentityCheck>|Refusal
     *
     * @throws \LogicException When the record is not a person.
     */
    #[\Override]
    public function resolve(object $record, Caller $caller): Page|Refusal
    {
        if (! $record instanceof Person) {
            throw new \LogicException('The identity checks are an include of a person.');
        }

        return $this->page($record, new PageRequest(null, PageRequest::DEFAULT_LIMIT, returnTotalSize: true));
    }
}
