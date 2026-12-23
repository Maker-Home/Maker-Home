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
 * List a person's certifications (CERT-6, PRM-15, PRM-5): every holding of theirs the caller
 * may see, revoked ones included, by the certification's name, each as it stands today with its last grant.
 *
 * A person reads their own, and an adult of a household those of its people (PRM-15). A caller limited to
 * some areas is given only the holdings of those areas' certifications, and one limited to a program those
 * the program grants or refreshes. A person the caller may see nothing of here is answered as an id that
 * names nobody. Its first page is also the include `certificationHoldings` of the person's read, whose
 * cursor this list goes on from.
 */
final readonly class ListPersonCertificationHoldings
{
    /** The one builder of a page of a person's holdings, which the include of the person's read shares. */
    public function __construct(private PersonCertificationHoldingsInclude $holdings) {}

    /**
     * One page of the person's holdings.
     *
     * @return Page<CertificationHolding>|Refusal A refusal with code `invalidArgument` for a cursor this list did
     *                                            not give, or `notFound` for a person whose holdings the
     *                                            caller reaches none of.
     */
    public function __invoke(PagedListRequest $request, Person $personId): Page|Refusal
    {
        return $this->holdings->page($personId, $request->page(), Caller::of($request));
    }
}
