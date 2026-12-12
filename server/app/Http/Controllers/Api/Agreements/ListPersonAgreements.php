<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Agreements;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Agreements\PersonAgreementList;
use App\Models\People\Person;
use App\Services\Agreements\PersonAgreementsInclude;
use App\Support\Refusal;

/**
 * List where a person stands in each agreement (docs/design.md AGR-2, AGR-3, AGR-8, POR-9, ADM-2): whether
 * they are current now, the version they would sign, and each of their signatures with the version it
 * signed, by the agreements' keys. The person, a guardian of a child, and an admin who may view agreements
 * read it; a person the caller may not see is not found. Its first page is also an include of the
 * person's read, `agreements`, whose cursor this list goes on from.
 */
final readonly class ListPersonAgreements
{
    /**
     * @param  PersonAgreementsInclude  $agreements  Builds a page, as the include of the person's read does.
     */
    public function __construct(private PersonAgreementsInclude $agreements) {}

    /**
     * One page of the person's agreements.
     *
     * @param  PagedListRequest  $request  The page.
     * @param  Person  $personId  The person the path names.
     * @return PersonAgreementList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request, Person $personId): PersonAgreementList|Refusal
    {
        return $this->agreements->page($personId, $request->page());
    }
}
