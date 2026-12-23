<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\TeachingOffers;

use App\Http\Requests\TeachingOffers\ListTeachingOffersRequest;
use App\Http\Resources\TeachingOffers\TeachingOfferList;
use App\Services\TeachingOffers\TeachingOfferLists;
use App\Support\Refusal;

/**
 * List every offer to teach (EVT-18), newest first, filtered by program, session or status, for an admin
 * who runs events. A program or a session named by none on record lists nothing.
 */
final readonly class ListTeachingOffers
{
    /**
     * @param  TeachingOfferLists  $lists  The page.
     */
    public function __construct(private TeachingOfferLists $lists) {}

    /**
     * One page of the offers.
     *
     * @param  ListTeachingOffersRequest  $request  The filters and the page.
     * @return TeachingOfferList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(ListTeachingOffersRequest $request): TeachingOfferList|Refusal
    {
        return $this->lists->page(null, $request->programId(), $request->sessionId(), $request->status(), $request->page());
    }
}
