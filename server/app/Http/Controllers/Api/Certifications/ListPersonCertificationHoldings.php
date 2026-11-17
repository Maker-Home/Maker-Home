<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Certifications;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Certifications\CertificationHolding;
use App\Models\People\Person;
use App\Services\Certifications\CertificationAnswers;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Certifications\CertificationLimits;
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
 */
final readonly class ListPersonCertificationHoldings
{
    /**
     * @param  CertificationHoldings  $holdings  The holdings.
     * @param  PermissionAnswer  $permissions  Whether the caller reaches every holding of the person.
     * @param  CertificationLimits  $limits  What a limited caller reaches.
     * @param  CertificationAnswers  $answers  Each row.
     */
    public function __construct(
        private CertificationHoldings $holdings,
        private PermissionAnswer $permissions,
        private CertificationLimits $limits,
        private CertificationAnswers $answers,
    ) {}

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
        $caller = Caller::of($request);
        $whole = $this->permissions->forRecord($caller, Permission::CertificationsHoldingView, $personId);
        $reach = $whole === true ? null : $this->limits->reach($caller, Permission::CertificationsHoldingView);
        if ($whole instanceof Refusal && ($reach === null || ($reach->areaKeys === [] && $reach->courseKeys === []))) {
            return $whole;
        }
        $page = $this->holdings->pageOfPerson($personId, $request->page(), $reach);
        if ($page instanceof Refusal) {
            return $page;
        }

        return new Page($this->answers->holdingAnswers($page->items, $caller), $page->nextCursor);
    }
}
