<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Demand;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\ApiClient\SessionRequest;
use App\ApiClient\SessionRequestStatus;
use App\ApiClient\TeachingOffer;
use App\ApiClient\TeachingOfferStatus;

/**
 * One open suggestion or one open offer to teach, found by its id in the admins' lists
 * (`listSessionRequests`, `listTeachingOffers`, docs/design.md EVT-17, EVT-18), since the API reads
 * neither by itself. The lists are read page by page, as large as a page gives, until it is found.
 */
final readonly class OpenRecords
{
    /** The largest page the API gives. */
    public const int PAGE = 200;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     */
    public function __construct(private ApiPool $pool) {}

    /**
     * An open suggestion.
     *
     * @param  string  $sessionRequestId  Its id.
     * @return SessionRequest|Refusal|null Null where no open suggestion has it.
     */
    public function suggestion(string $sessionRequestId): SessionRequest|Refusal|null
    {
        $cursor = null;
        do {
            $page = $this->pool->listSessionRequests(status: SessionRequestStatus::Open, suggestion: true, cursor: $cursor, limit: self::PAGE)->answer();
            if ($page instanceof Refusal) {
                return $page;
            }
            foreach ($page->items as $request) {
                if ($request->id === $sessionRequestId) {
                    return $request;
                }
            }
            $cursor = $page->nextCursor;
        } while ($cursor !== null);

        return null;
    }

    /**
     * An open offer.
     *
     * @param  string  $teachingOfferId  Its id.
     * @return TeachingOffer|Refusal|null Null where no open offer has it.
     */
    public function offer(string $teachingOfferId): TeachingOffer|Refusal|null
    {
        $cursor = null;
        do {
            $page = $this->pool->listTeachingOffers(status: TeachingOfferStatus::Open, cursor: $cursor, limit: self::PAGE)->answer();
            if ($page instanceof Refusal) {
                return $page;
            }
            foreach ($page->items as $offer) {
                if ($offer->id === $teachingOfferId) {
                    return $offer;
                }
            }
            $cursor = $page->nextCursor;
        } while ($cursor !== null);

        return null;
    }
}
