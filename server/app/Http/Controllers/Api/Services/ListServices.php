<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Services;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Services\ServiceList;
use App\Services\Services\ServiceAnswers;
use App\Services\Services\Services;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * List the extra services (docs/design.md SVC-1, SVC-2, SVC-3): the services offered now, the oldest
 * first, each with the terms it is offered on and their prices, who may take it, and for a service that
 * hands out numbered units how many it has and how many are free. Anyone may read it, so a member can see
 * what there is before taking one. A caller who may manage services is given every service, those not
 * offered included, with every term it is or was offered on and the tax class its lines are set apart in.
 */
final readonly class ListServices
{
    /**
     * @param  Services  $services  The services.
     * @param  ServiceAnswers  $answers  The answer for each, and whether the caller is answered whole.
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
        $whole = $this->answers->wholeFor(Caller::of($request));
        $page = $this->services->page($request->page(), ! $whole);
        if ($page instanceof Refusal) {
            return $page;
        }

        return new ServiceList($this->answers->services($page->items, $whole), $page->nextCursor);
    }
}
