<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\TeachingOffers;

use App\Http\Requests\TeachingOffers\ListTeachingOffersRequest;
use App\Http\Resources\TeachingOffers\TeachingOfferList;
use App\Models\People\Person;
use App\Services\TeachingOffers\TeachingOfferLists;
use App\Support\Refusal;

/**
 * List a person's offers to teach (docs/design.md EVT-18), newest first: the member's list of their own
 * offers, and a person's page for an admin who runs events.
 */
final readonly class ListPersonTeachingOffers
{
    /**
     * @param  TeachingOfferLists  $lists  The page.
     */
    public function __construct(private TeachingOfferLists $lists) {}

    /**
     * One page of the person's offers.
     *
     * @param  ListTeachingOffersRequest  $request  The filters and the page.
     * @param  Person  $personId  The person the path names.
     * @return TeachingOfferList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(ListTeachingOffersRequest $request, Person $personId): TeachingOfferList|Refusal
    {
        return $this->lists->page($personId, $request->programId(), $request->sessionId(), $request->status(), $request->page());
    }
}
