<?php

declare(strict_types=1);

namespace App\Services\Certifications;

use App\Contracts\Authorizer;
use App\Contracts\Includes\RecordInclude;
use App\Contracts\Permissions\ListAuthorization;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\People\PersonInclude;
use App\Http\Resources\Certifications\CertificationHolding;
use App\Models\People\Person;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Refusal;

/**
 * A person's certifications as an include of their read (docs/design.md API-25, R577, CERT-6, MEM-22): the
 * first page of the list of their holdings the caller may see, revoked ones included, by the
 * certification's name, at the list's own default size, which listPersonCertificationHoldings goes on
 * from. Both build their page here, so a page and its cursor are the same wherever they are read, and a
 * caller whose limits reach some certifications alone is given those alone in either.
 */
final readonly class PersonCertificationHoldingsInclude implements RecordInclude
{
    /**
     * @param  CertificationHoldings  $holdings  The holdings.
     * @param  Authorizer  $permissions  Whether the caller reaches every holding of the person.
     * @param  CertificationLimits  $limits  What a limited caller reaches.
     * @param  CertificationResources  $resources  Each row.
     * @param  ListAuthorization  $rows  The rows the list's permission gives the caller.
     */
    public function __construct(
        private CertificationHoldings $holdings,
        private Authorizer $permissions,
        private CertificationLimits $limits,
        private CertificationResources $resources,
        private ListAuthorization $rows,
    ) {}

    /**
     * One page of the person's holdings the caller may see.
     *
     * @param  Person  $person  The person.
     * @param  PageRequest  $page  The page asked for.
     * @param  Caller  $caller  Who is calling.
     * @return Page<CertificationHolding>|Refusal A refusal with code `invalidArgument` for a cursor this list did
     *                                            not give, or `notFound` for a person whose holdings the
     *                                            caller reaches none of.
     */
    public function page(Person $person, PageRequest $page, Caller $caller): Page|Refusal
    {
        $whole = $this->permissions->checkRecord($caller, [Permission::CertificationsCertificationHoldingView, Permission::CertificationsCertificationHoldingMineView], $person);
        $rows = $this->rows->getRowsAuthorization($caller, Permission::CertificationsCertificationHoldingView);
        $authorization = null;
        // Every holding of the person to a caller who reaches every row or the person by a relationship; to one
        // who reaches them by a limit, the holdings the list of holdings gives, as each is read by its id (PRM-5).
        if (! $rows->every && $this->permissions->checkRecord($caller, Permission::CertificationsCertificationHoldingMineView, $person) !== true) {
            $authorization = $this->limits->ofPerson($rows, $person);
            if ($whole instanceof Refusal && $authorization->areaKeys === [] && $authorization->programKeys === []) {
                return $whole;
            }
        }
        $found = $this->holdings->pageOfPerson($person, $page, $authorization);
        if ($found instanceof Refusal) {
            return $found;
        }

        return $found->withItems($this->resources->getHoldingResources($found->items, $caller));
    }

    /**
     * Its name: certificationHoldings.
     */
    #[\Override]
    public function name(): PersonInclude
    {
        return PersonInclude::CertificationHoldings;
    }

    /**
     * The list's own permission.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::CertificationsCertificationHoldingView, Permission::CertificationsCertificationHoldingMineView];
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
     * The list's own scopes: a person reads their own with a personal token too.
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
     * The most statements of the page: the holdings, then their people, certifications and last grants, the
     * people who granted and revoked them, the classes they came from with
     * their titles, and the refresher programs. Two more count the list's total.
     */
    #[\Override]
    public function statements(): int
    {
        return 14;
    }

    /**
     * The list that goes on from its cursor.
     */
    #[\Override]
    public function getListOperationId(): string
    {
        return 'listPersonCertificationHoldings';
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
     * The first page of the person's holdings, with the list's total.
     *
     * @param  object  $record  The person, a {@see Person}.
     * @param  Caller  $caller  Who is calling.
     * @return Page<CertificationHolding>|Refusal
     *
     * @throws \LogicException When the record is not a person.
     */
    #[\Override]
    public function resolve(object $record, Caller $caller): Page|Refusal
    {
        if (! $record instanceof Person) {
            throw new \LogicException('The certification holdings are an include of a person.');
        }

        return $this->page($record, new PageRequest(null, PageRequest::DEFAULT_LIMIT, returnTotalSize: true), $caller);
    }
}
