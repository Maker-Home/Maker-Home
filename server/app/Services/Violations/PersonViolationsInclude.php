<?php

declare(strict_types=1);

namespace App\Services\Violations;

use App\Contracts\Authorizer;
use App\Contracts\Includes\GrantedToSome;
use App\Contracts\Includes\RecordInclude;
use App\Contracts\Permissions\RecordAuthorization;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\People\PersonInclude;
use App\Http\Resources\Violations\Violation;
use App\Models\People\Person;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * A person's violations, as an include of their read (docs/design.md API-25, R577, VIO-7, VIO-9): the first page of
 * the list of them, the newest that happened first, twenty-five to a page, which listPersonViolations goes on from. Both
 * build their page here, so a page and its cursor are the same wherever they are read: a steward limited to an area
 * is given those whose place is under it, and the person and a guardian only those whose type told the person. A
 * steward whose limits name no area is not given it, as the list refuses them.
 */
final readonly class PersonViolationsInclude implements GrantedToSome, RecordInclude
{
    /** How many violations the include holds. */
    public const int SIZE = 25;

    /**
     * @param  Violations  $violations  The violations.
     * @param  ViolationAuthorization  $authorization  The areas a limited caller reaches.
     * @param  Authorizer  $permissions  Whether the caller reaches the person by a relationship.
     * @param  ViolationResources  $resources  Each row.
     * @param  RecordAuthorization  $records  Whether the caller reaches the person by a relationship, asked without stamping a role's use.
     */
    public function __construct(
        private Violations $violations,
        private ViolationAuthorization $authorization,
        private Authorizer $permissions,
        private ViolationResources $resources,
        private RecordAuthorization $records,
    ) {}

    /**
     * One page of the person's violations the caller is given.
     *
     * @param  Person  $person  The person.
     * @param  PageRequest  $page  The page asked for.
     * @param  Caller  $caller  Who is calling.
     * @return Page<Violation>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give, or
     *                                 `permissionMissing` for a caller limited to areas who reaches none.
     */
    public function page(Person $person, PageRequest $page, Caller $caller): Page|Refusal
    {
        $areaKeys = $this->authorization->areaKeys($caller, Permission::MembersViolationView);
        $toldOnly = false;
        if ($areaKeys !== null && $this->permissions->checkRecord($caller, Permission::MembersViolationMineView, $person) === true) {
            [$areaKeys, $toldOnly] = [null, true];
        }
        if ($areaKeys === []) {
            return StandardRefusals::recordRefused(Permission::MembersViolationView);
        }
        $found = $this->violations->pageOfPerson($person, $page, $toldOnly, $areaKeys);
        if ($found instanceof Refusal) {
            return $found;
        }

        return $found->withItems($this->resources->of($found->items));
    }

    /**
     * Whether the caller is given the person's violations: a steward limited to areas only where their limits name
     * one, as the list refuses them otherwise; a caller of every record, the person and a guardian always.
     *
     * @param  object  $record  The person, a {@see Person}.
     * @param  Caller  $caller  Who is calling.
     */
    #[\Override]
    public function isGrantedTo(object $record, Caller $caller): bool
    {
        return $record instanceof Person && ($this->authorization->areaKeys($caller, Permission::MembersViolationView) !== []
            || $this->records->checkRecordUnstamped($caller, Permission::MembersViolationMineView, $record) === true);
    }

    /**
     * Its name: violations.
     */
    #[\Override]
    public function name(): PersonInclude
    {
        return PersonInclude::Violations;
    }

    /**
     * The list's own permission, and its mine twin, which the person and a guardian hold.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::MembersViolationView, Permission::MembersViolationMineView];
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
     * The caller's areas and their relationship to the person; the violations, their types, places and the people who recorded them. Two more count the list's total.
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
        return 'listPersonViolations';
    }

    /**
     * Twenty-five, the page a person's page shows.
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
     * The first page of the person's violations, with the list's total.
     *
     * @param  object  $record  The person, a {@see Person}.
     * @param  Caller  $caller  Who is calling.
     * @return Page<Violation>|Refusal
     *
     * @throws \LogicException When the record is not a person.
     */
    #[\Override]
    public function resolve(object $record, Caller $caller): Page|Refusal
    {
        if (! $record instanceof Person) {
            throw new \LogicException('The violations are an include of a person.');
        }

        return $this->page($record, new PageRequest(null, self::SIZE, returnTotalSize: true), $caller);
    }
}
