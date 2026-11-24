<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Certifications;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\Certifications\ListCertificationHoldingsRequest;
use App\Http\Resources\Certifications\CertificationHolding;
use App\Services\Certifications\CertificationAnswers;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Certifications\CertificationLimits;
use App\Services\Certifications\Certifications;
use App\Services\Certifications\CertificationSources;
use App\Services\People\PersonViews;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List who holds certifications (docs/design.md CERT-6, CERT-13, PRM-5): every holding the caller may see,
 * revoked ones included, by the holder's name, each as it stands today with its last grant. A
 * certification's page reads it, filtered to that certification, to show its holders, and an admin
 * filters it by state to find those due for renewal or expired. An area's steward is given the holdings of
 * the certifications managed from their area alone, and an instructor for their own classes those their
 * course grants or refreshes. An admin keeps it to the holdings of certifications that carry permissions,
 * each with what it carries and its last use, for the report of every admin's sources (PRM-8). A holding of a person whose name the caller may not see is left out, before
 * the page is cut, so neither a count nor an empty page tells of them (R129).
 */
final readonly class ListCertificationHoldings
{
    /**
     * @param  CertificationHoldings  $holdings  The holdings.
     * @param  Certifications  $certifications  The certification a filter names.
     * @param  CertificationLimits  $limits  What a limited caller reaches.
     * @param  PermissionAnswer  $permissions  Whether a caller with no limit holds the permission for every record.
     * @param  CertificationAnswers  $answers  Each row.
     * @param  PersonViews  $views  Whose names the caller may see.
     * @param  CertificationSources  $sources  Which certifications carry permissions.
     */
    public function __construct(
        private CertificationHoldings $holdings,
        private Certifications $certifications,
        private CertificationLimits $limits,
        private PermissionAnswer $permissions,
        private CertificationAnswers $answers,
        private PersonViews $views,
        private CertificationSources $sources,
    ) {}

    /**
     * One page of the holdings.
     *
     * @param  ListCertificationHoldingsRequest  $request  The filters and the page.
     * @return Page<CertificationHolding>|Refusal A refusal with code `malformed` for a cursor this list did
     *                                            not give, or `permissionMissing` for a caller who reaches
     *                                            only their own holdings or their household's, which a
     *                                            person's own list gives, or who asks for those that carry
     *                                            permissions without seeing the roles of every person.
     */
    public function __invoke(ListCertificationHoldingsRequest $request): Page|Refusal
    {
        $caller = Caller::of($request);
        $reach = $this->limits->reach($caller, Permission::CertificationsCertificationHoldingView);
        if ($reach !== null && $reach->areaKeys === [] && $reach->courseKeys === []) {
            $every = $this->permissions->holdsForEveryRecord($caller, Permission::CertificationsCertificationHoldingView);
            if ($every instanceof Refusal) {
                return $every;
            }
        }
        // Which holdings carry permissions is told only to a caller who sees the roles of every person (PRM-8, SEC-10).
        $carries = null;
        $carrying = $request->carriesPermissions();
        if ($carrying !== null) {
            $roles = $this->permissions->holdsForEveryRecord($caller, Permission::SystemRoleView);
            if ($roles !== true) {
                return $roles;
            }
            $carries = ($carrying ? '' : 'NOT ').$this->sources->carriesCondition();
        }
        $certification = $request->certificationId() === null ? null : $this->certifications->record($request->certificationId());
        if ($request->certificationId() !== null && $certification === null) {
            return new Page([], null);
        }
        $page = $this->holdings->page($request->page(), $reach, $certification, $request->state(), fn (array $people): array => $this->views->nameable($people, $caller), $carries);
        if ($page instanceof Refusal) {
            return $page;
        }

        return new Page($this->answers->holdingAnswers($page->items, $caller), $page->nextCursor);
    }
}
