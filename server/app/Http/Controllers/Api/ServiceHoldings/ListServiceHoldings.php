<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\ServiceHoldings;

use App\Enums\Catalogue\RefusalCode;
use App\Http\Requests\ServiceHoldings\ListServiceHoldingsRequest;
use App\Http\Resources\ServiceHoldings\ServiceHoldingList;
use App\Services\Services\ServiceHoldingAnswers;
use App\Services\Services\ServiceHoldingReader;
use App\Services\Services\Services;
use App\Support\Refusal;
use App\Support\Services\ServiceHoldingFilter;

/**
 * List the holdings of extra services (docs/design.md SVC-7, SVC-12): every holding, the oldest first, by
 * the state it stands at today, by service and by a last paid day before a day, each with its holder and
 * its unit. A holding whose holder the caller may not be given is left out (SEC-10).
 */
final readonly class ListServiceHoldings
{
    /**
     * @param  ServiceHoldingReader  $reader  The holdings.
     * @param  Services  $services  The service to keep to.
     * @param  ServiceHoldingAnswers  $answers  The answer for each.
     */
    public function __construct(
        private ServiceHoldingReader $reader,
        private Services $services,
        private ServiceHoldingAnswers $answers,
    ) {}

    /**
     * One page of the holdings.
     *
     * @param  ListServiceHoldingsRequest  $request  The filters and the page.
     * @return ServiceHoldingList|Refusal A refusal: `unknownReference` naming `serviceId` for a service not
     *                                    on file; `malformed` for a cursor this list did not give.
     */
    public function __invoke(ListServiceHoldingsRequest $request): ServiceHoldingList|Refusal
    {
        $serviceKey = null;
        if ($request->serviceId() !== null) {
            $service = $this->services->find($request->serviceId());
            if ($service === null) {
                return new Refusal(RefusalCode::UnknownReference, 'That service is not on file.', 'serviceId names no service.', ['serviceId' => 'No such service.']);
            }
            $serviceKey = $service->id;
        }
        $page = $this->reader->page(new ServiceHoldingFilter(serviceKey: $serviceKey, state: $request->state(), expiringBefore: $request->expiringBefore()), $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new ServiceHoldingList($this->answers->holdings($page->items), $page->nextCursor);
    }
}
