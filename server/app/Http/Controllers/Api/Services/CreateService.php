<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Services;

use App\Http\Requests\Services\CreateServiceRequest;
use App\Http\Resources\Services\Service;
use App\Services\Services\ServiceAnswers;
use App\Services\Services\Services;
use App\Support\Refusal;

/**
 * Make an extra service (docs/design.md SVC-1, SVC-3): its name, the terms it is offered on with the price
 * of each, whether it hands out numbered units, who may take it, and its grace. Its lines are in the tax
 * class of their kind until the tax table sets the service apart (setServiceTaxClass). A service that hands
 * out numbered units has none until they are added.
 */
final readonly class CreateService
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
     * Make it.
     *
     * @param  CreateServiceRequest  $request  The service's facts.
     * @return Service|Refusal A refusal with code `currencyRefused` naming `terms` for a price in another
     *                         currency than the organization's.
     */
    public function __invoke(CreateServiceRequest $request): Service|Refusal
    {
        $service = $this->services->create($request->service());

        return $service instanceof Refusal ? $service : $this->answers->service($service, true);
    }
}
