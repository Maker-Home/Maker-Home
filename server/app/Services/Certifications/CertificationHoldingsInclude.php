<?php

declare(strict_types=1);

namespace App\Services\Certifications;

use App\Contracts\Includes\GrantedToSome;
use App\Contracts\Includes\KeptByFilter;
use App\Contracts\Includes\RecordInclude;
use App\Contracts\Permissions\ListAuthorization;
use App\Contracts\Permissions\RecordAuthorization;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Certifications\CertificationInclude;
use App\Http\Resources\Certifications\CertificationHolding;
use App\Models\Certifications\Certification;
use App\Services\Permissions\RowsAuthorization;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Refusal;

/**
 * Who holds a certification, as an include of its read (docs/design.md API-25, R577, CERT-6): the first page of
 * the list of holdings with the certification as its filter, revoked ones included, by the holder's name, fifty to a
 * page, which listCertificationHoldings goes on from with the same filter. The page is read as the list reads it,
 * cut by the caller's limits in the list's own query, so a page and its cursor are the same wherever they are read. A
 * caller whose limits name no area and no program, and who does not hold the permission for every record, is not
 * given it, as the list refuses them.
 */
final readonly class CertificationHoldingsInclude implements GrantedToSome, KeptByFilter, RecordInclude
{
    /** How many holdings the include holds. */
    public const int SIZE = 50;

    /**
     * @param  CertificationHoldings  $holdings  The holdings.
     * @param  CertificationLimits  $limits  What a limited caller reaches.
     * @param  CertificationResources  $resources  Each row.
     * @param  ListAuthorization  $rows  The holdings the caller reaches, a program limit's students among them.
     * @param  RecordAuthorization  $permissions  Whether a caller whose limits name nothing holds the permission for every record, asked without stamping a role's use.
     */
    public function __construct(
        private CertificationHoldings $holdings,
        private CertificationLimits $limits,
        private CertificationResources $resources,
        private ListAuthorization $rows,
        private RecordAuthorization $permissions,
    ) {}

    /**
     * Whether the caller is given the holdings, by the list's own guard: a holder for every record, or one whose
     * limits name an area or a program.
     *
     * @param  object  $record  The certification.
     * @param  Caller  $caller  Who is calling.
     */
    #[\Override]
    public function isGrantedTo(object $record, Caller $caller): bool
    {
        $authorization = $this->limits->getAuthorization($caller, Permission::CertificationsCertificationHoldingView);

        return $authorization === null || $authorization->areaKeys !== [] || $authorization->programKeys !== []
            || $this->permissions->checkAllRecordsUnstamped($caller, Permission::CertificationsCertificationHoldingView) === true;
    }

    /**
     * Its name: holdings.
     */
    #[\Override]
    public function name(): CertificationInclude
    {
        return CertificationInclude::Holdings;
    }

    /**
     * The list's own permission.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::CertificationsCertificationHoldingView];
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
     * The caller's limits and the rows they reach; the holdings, then their people, certifications and last
     * grants, the people who granted and revoked them, the classes they came from with their titles, and the
     * refresher programs. Two more count the list's total.
     */
    #[\Override]
    public function statements(): int
    {
        return 18;
    }

    /**
     * The list that goes on from its cursor.
     */
    #[\Override]
    public function getListOperationId(): string
    {
        return 'listCertificationHoldings';
    }

    /**
     * Fifty, the list's own default page, which a certification's page shows.
     */
    #[\Override]
    public function size(): int
    {
        return self::SIZE;
    }

    /**
     * The list's filter certificationId, the certification read.
     *
     * @return non-empty-list<string>
     */
    #[\Override]
    public function getListFilters(): array
    {
        return ['certificationId'];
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
     * The first page of the certification's holdings the caller reaches, with the list's total.
     *
     * @param  object  $record  The certification, a {@see Certification}.
     * @param  Caller  $caller  Who is calling.
     * @return Page<CertificationHolding>|Refusal
     *
     * @throws \LogicException When the record is not a certification.
     */
    #[\Override]
    public function resolve(object $record, Caller $caller): Page|Refusal
    {
        if (! $record instanceof Certification) {
            throw new \LogicException('The holdings are an include of a certification.');
        }
        $authorization = $this->limits->getAuthorization($caller, Permission::CertificationsCertificationHoldingView);
        $rows = $authorization === null ? RowsAuthorization::every() : $this->rows->getRowsAuthorization($caller, Permission::CertificationsCertificationHoldingView);
        $page = $this->holdings->page(new PageRequest(null, self::SIZE, returnTotalSize: true), $authorization, $record, null, $rows, null);
        if ($page instanceof Refusal) {
            return $page;
        }

        return $page->withItems($this->resources->getHoldingResources($page->items, $caller));
    }
}
