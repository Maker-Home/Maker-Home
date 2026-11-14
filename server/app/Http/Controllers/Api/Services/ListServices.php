<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Services;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Services\ServiceList;
use App\Services\Services\ServiceAnswers;
use App\Services\Services\Services;
use App\Support\Refusal;

/**
 * List the extra services (docs/design.md SVC-1, SVC-2, SVC-3): every service, those not offered
 * included, the oldest first, each with its terms and their prices, who may take it, and for a service
 * that hands out numbered units how many it has and how many are free. Anyone may read it, so a member
 * can see what there is before taking one.
 */
final readonly class ListServices
{
    /**
     * @param  Services  $services  The services.
     * @param  ServiceAnswers  $answers  The answer for each.
     */
    public function __construct(
        private Services $services,
        private ServiceAnswers $answers,
    ) {}

    /**
     * One page of the services.
     *
     * @param  PagedListRequest  $request  The page.
     * @return ServiceList|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request): ServiceList|Refusal
    {
        $page = $this->services->page($request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new ServiceList($this->answers->services($page->items), $page->nextCursor);
    }
}
