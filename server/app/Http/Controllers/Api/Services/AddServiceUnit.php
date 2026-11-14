<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Services;

use App\Http\Requests\Services\AddServiceUnitRequest;
use App\Http\Resources\Services\ServiceUnit;
use App\Models\Services\Service;
use App\Services\Services\ServiceAnswers;
use App\Services\Services\ServiceUnits;
use App\Support\Refusal;

/**
 * Add a numbered unit to an extra service (docs/design.md SVC-1): its number, its own within the service
 * among the units not retired, and where it is. It is free from then on.
 */
final readonly class AddServiceUnit
{
    /**
     * @param  ServiceUnits  $units  The units.
     * @param  ServiceAnswers  $answers  The answer.
     */
    public function __construct(
        private ServiceUnits $units,
        private ServiceAnswers $answers,
    ) {}

    /**
     * Add it.
     *
     * @param  AddServiceUnitRequest  $request  Its number and where it is.
     * @param  Service  $serviceId  The service the path names.
     * @return ServiceUnit|Refusal A refusal: `serviceNotNumbered` for a service that hands out no numbered
     *                             units; `unitNumberTaken` naming `number` for a number another unit of the
     *                             service not retired has.
     */
    public function __invoke(AddServiceUnitRequest $request, Service $serviceId): ServiceUnit|Refusal
    {
        $unit = $this->units->add($serviceId, $request->number(), $request->location());

        return $unit instanceof Refusal ? $unit : $this->answers->units($serviceId, [$unit])[0];
    }
}
