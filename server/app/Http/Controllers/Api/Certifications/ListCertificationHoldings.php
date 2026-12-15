<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Certifications;

use App\Contracts\Authorizer;
use App\Contracts\Permissions\ListAuthorization;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\Certifications\ListCertificationHoldingsRequest;
use App\Http\Resources\Certifications\CertificationHolding;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Certifications\CertificationLimits;
use App\Services\Certifications\CertificationResources;
use App\Services\Certifications\Certifications;
use App\Services\Certifications\CertificationSources;
use App\Services\Permissions\RowsAuthorization;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List who holds certifications (docs/design.md CERT-6, CERT-13, PRM-5): every holding the caller may see,
 * revoked ones included, by the holder's name, each as it stands today with its last grant. A
 * certification's page reads it, filtered to that certification, to show its holders, and an admin
 * filters it by state to find those due for renewal or expired. An area's steward is given the holdings of
 * the certifications of their area alone, and an instructor for their own classes those their
 * program grants or refreshes. An admin keeps it to the holdings of certifications that carry permissions,
 * each with what it carries and its last use, for the report of every admin's sources (PRM-8). Its rows are the holdings the caller reaches, cut in the list's own query by
 * the caller's limits: under a program limit, only the holdings of that program's students (PRM-5).
 */
final readonly class ListCertificationHoldings
{
    /**
     * @param  CertificationHoldings  $holdings  The holdings.
     * @param  Certifications  $certifications  The certification a filter names.
     * @param  CertificationLimits  $limits  What a limited caller reaches.
     * @param  Authorizer  $permissions  Whether a caller with no limit holds the permission for every record.
     * @param  CertificationResources  $resources  Each row.
     * @param  ListAuthorization  $rows  The holdings the caller reaches, a program limit's students among them.
     * @param  CertificationSources  $sources  Which certifications carry permissions.
     */
    public function __construct(
        private CertificationHoldings $holdings,
        private Certifications $certifications,
        private CertificationLimits $limits,
        private Authorizer $permissions,
        private CertificationResources $resources,
        private ListAuthorization $rows,
        private CertificationSources $sources,
    ) {}

    /**
     * One page of the holdings.
     *
     * @param  ListCertificationHoldingsRequest  $request  The filters and the page.
     * @return Page<CertificationHolding>|Refusal A refusal with code `invalidArgument` for a cursor this list did
     *                                            not give, or `permissionMissing` for a caller who reaches
     *                                            only their own holdings or their household's, which a
     *                                            person's own list gives, or who asks for those that carry
     *                                            permissions without seeing the roles of every person.
     */
    public function __invoke(ListCertificationHoldingsRequest $request): Page|Refusal
    {
        $caller = Caller::of($request);
        $authorization = $this->limits->getAuthorization($caller, Permission::CertificationsCertificationHoldingView);
        if ($authorization !== null && $authorization->areaKeys === [] && $authorization->programKeys === []) {
            $every = $this->permissions->checkAllRecords($caller, Permission::CertificationsCertificationHoldingView);
            if ($every instanceof Refusal) {
                return $every;
            }
        }
        // Which holdings carry permissions is told only to a caller who sees the roles of every person (PRM-8, SEC-10).
        $carries = null;
        $carrying = $request->carriesPermissions();
        if ($carrying !== null) {
            $roles = $this->permissions->checkAllRecords($caller, Permission::SystemRoleView);
            if ($roles !== true) {
                return $roles;
            }
            $carries = ($carrying ? '' : 'NOT ').$this->sources->carriesCondition();
        }
        $certification = $request->certificationId() === null ? null : $this->certifications->record($request->certificationId());
        if ($request->certificationId() !== null && $certification === null) {
            return Page::empty($request->page());
        }
        $page = $this->holdings->page($request->page(), $authorization, $certification, $request->state(), $authorization === null ? RowsAuthorization::every() : $this->rows->getRowsAuthorization($caller, Permission::CertificationsCertificationHoldingView), $carries);
        if ($page instanceof Refusal) {
            return $page;
        }

        return $page->withItems($this->resources->getHoldingResources($page->items, $caller));
    }
}
