<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Certifications;

use App\Http\Requests\Certifications\ListCertificationsRequest;
use App\Http\Resources\Certifications\Certification;
use App\Services\Certifications\CertificationList;
use App\Services\Certifications\CertificationResources;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List the certifications (docs/design.md CERT-1, PRM-5): every one the caller may see, deleted ones
 * included, by name, each with its figures, its programs and the area it belongs to. The
 * Certifications page reads it, and so does the form that grants one. An area's steward is given those
 * of their own area and every area inside it alone, and an instructor for their own classes
 * those their program grants or refreshes. It keeps, if asked, to those whose name holds every word
 * searched for, to those required to enter, as the onboarding tool asks to name what its last step grants,
 * and to those that carry any permission or none, each within that same reach (ADM-1). What it gives a caller is {@see CertificationList}'s, which a
 * certification's place in it reads too.
 */
final readonly class ListCertifications
{
    /**
     * @param  CertificationList  $list  The list as the caller is given it.
     * @param  CertificationResources  $resources  Each row.
     */
    public function __construct(
        private CertificationList $list,
        private CertificationResources $resources,
    ) {}

    /**
     * One page of the certifications.
     *
     * @param  ListCertificationsRequest  $request  The search, the filters and the page.
     * @return Page<Certification>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(ListCertificationsRequest $request): Page|Refusal
    {
        $page = $this->list->page($request->page(), $request->listFilters(), Caller::of($request));
        if ($page instanceof Refusal) {
            return $page;
        }

        return $page->withItems($this->resources->certifications($page->items, Caller::of($request)));
    }
}
