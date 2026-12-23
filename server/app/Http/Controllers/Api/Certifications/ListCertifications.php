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
 * List the certifications (CERT-1, PRM-5): every one the caller may see, deleted ones included, by
 * name, each with its figures, its programs and the area it belongs to.
 *
 * A caller limited to some areas is given those of their areas and every area inside them alone, and one
 * limited to a program those the program grants or refreshes. It keeps, if asked, to those whose name holds
 * every word searched for, to those required to enter, and to those that carry any permission or none, each
 * within that same reach (ADM-1).
 */
final readonly class ListCertifications
{
    /** The list as a caller is given it, and its rows' answers. */
    public function __construct(
        private CertificationList $list,
        private CertificationResources $resources,
    ) {}

    /**
     * One page of the certifications.
     *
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
