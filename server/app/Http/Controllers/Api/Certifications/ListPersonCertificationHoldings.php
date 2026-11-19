<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Certifications;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Certifications\CertificationHolding;
use App\Models\People\Person;
use App\Services\Certifications\PersonCertificationHoldingsInclude;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List a person's certifications (docs/design.md CERT-6, CERT-10, D142, PRM-5): every holding of theirs
 * the caller may see, revoked ones included, by the certification's name, each as it stands today with
 * its last grant. A person reads their own on the portal, an adult of a household those of its people, and
 * an admin reads them on the person's page. An area's steward is given only the holdings of the
 * certifications managed from their area, and an instructor for their own classes those their course
 * grants or refreshes. A person the caller may see nothing of here is answered as an id that names nobody.
 * Its first page is also an include of the person's read, `certificationHoldings`, whose cursor this list
 * goes on from.
 */
final readonly class ListPersonCertificationHoldings
{
    /**
     * @param  PersonCertificationHoldingsInclude  $holdings  Builds a page, as the include of the person's read does.
     */
    public function __construct(private PersonCertificationHoldingsInclude $holdings) {}

    /**
     * One page of the person's holdings.
     *
     * @param  PagedListRequest  $request  The page.
     * @param  Person  $personId  The person the path named.
     * @return Page<CertificationHolding>|Refusal A refusal with code `malformed` for a cursor this list did
     *                                            not give, or `notFound` for a person whose holdings the
     *                                            caller reaches none of.
     */
    public function __invoke(PagedListRequest $request, Person $personId): Page|Refusal
    {
        return $this->holdings->page($personId, $request->page(), Caller::of($request));
    }
}
