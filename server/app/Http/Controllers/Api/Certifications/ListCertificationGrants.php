<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Certifications;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Certifications\CertificationGrant;
use App\Models\Certifications\CertificationHolding as HoldingRecord;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Certifications\CertificationResources;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List the grants of a holding (docs/design.md CERT-13): each grant of the certification to its holder,
 * the newest first, with how it was made, by whom, its note and the period it gave. A holding's page reads
 * it when its history is opened.
 */
final readonly class ListCertificationGrants
{
    /**
     * @param  CertificationHoldings  $holdings  The grants.
     * @param  CertificationResources  $resources  Each row.
     */
    public function __construct(
        private CertificationHoldings $holdings,
        private CertificationResources $resources,
    ) {}

    /**
     * One page of the grants.
     *
     * @param  PagedListRequest  $request  The page.
     * @param  HoldingRecord  $certificationHoldingId  The holding the path named.
     * @return Page<CertificationGrant>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request, HoldingRecord $certificationHoldingId): Page|Refusal
    {
        $page = $this->holdings->grantsPage($certificationHoldingId, $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return $page->withItems($this->resources->grants($page->items, $certificationHoldingId, Caller::of($request)));
    }
}
