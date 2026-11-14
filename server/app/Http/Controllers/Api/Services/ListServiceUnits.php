<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Services;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Services\ServiceUnitList;
use App\Models\Services\Service;
use App\Services\Services\ServiceAnswers;
use App\Services\Services\ServiceUnits;
use App\Support\Refusal;

/**
 * List the units of an extra service (docs/design.md SVC-1, SVC-12): every unit, retired ones included,
 * the oldest first, each with its number, where it is and whether it is held. A unit is free while it is
 * neither held nor retired.
 */
final readonly class ListServiceUnits
{
    /**
     * @param  ServiceUnits  $units  The units.
     * @param  ServiceAnswers  $answers  The answer for each.
     */
    public function __construct(
        private ServiceUnits $units,
        private ServiceAnswers $answers,
    ) {}

    /**
     * One page of the units.
     *
     * @param  PagedListRequest  $request  The page.
     * @param  Service  $serviceId  The service the path names.
     * @return ServiceUnitList|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request, Service $serviceId): ServiceUnitList|Refusal
    {
        $page = $this->units->page($serviceId, $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new ServiceUnitList($this->answers->units($serviceId, $page->items), $page->nextCursor);
    }
}
