<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Services;

use App\Http\Requests\Services\ChangeServiceRequest;
use App\Http\Resources\Services\Service;
use App\Models\Services\Service as ServiceRecord;
use App\Services\Services\ServiceAnswers;
use App\Services\Services\Services;
use App\Support\Refusal;

/**
 * Change an extra service (docs/design.md SVC-1, SVC-3): its name, its terms and their prices, who may
 * take it, its grace, or whether it is offered; its tax class is the tax table's (setServiceTaxClass). The terms sent are set whole: a
 * length left out is taken off and kept. A price changed is what the next term is priced at; a holding
 * already made is neither ended nor charged by this.
 */
final readonly class ChangeService
{
    /**
     * @param  Services  $services  The services.
     * @param  ServiceAnswers  $answers  The answer.
     */
    public function __construct(
        private Services $services,
        private ServiceAnswers $answers,
    ) {}

    /**
     * Change it.
     *
     * @param  ChangeServiceRequest  $request  What changes.
     * @param  ServiceRecord  $serviceId  The service the path names.
     * @return Service|Refusal A refusal with code `currencyRefused` naming `terms` for a price in another
     *                         currency than the organization's.
     */
    public function __invoke(ChangeServiceRequest $request, ServiceRecord $serviceId): Service|Refusal
    {
        $service = $this->services->change($serviceId, $request->change());

        return $service instanceof Refusal ? $service : $this->answers->service($service, true);
    }
}
