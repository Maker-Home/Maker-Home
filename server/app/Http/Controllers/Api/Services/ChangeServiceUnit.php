<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Services;

use App\Http\Requests\Services\ChangeServiceUnitRequest;
use App\Http\Resources\Services\ServiceUnit;
use App\Models\Services\ServiceUnit as ServiceUnitRecord;
use App\Services\Services\ServiceAnswers;
use App\Services\Services\ServiceUnits;
use App\Support\Refusal;

/**
 * Change a unit of an extra service (docs/design.md SVC-1, SVC-12): its number, or where it is, as when
 * a tote is relabeled or moved. Who holds it does not change.
 */
final readonly class ChangeServiceUnit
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
     * Change it.
     *
     * @param  ChangeServiceUnitRequest  $request  What changes.
     * @param  ServiceUnitRecord  $serviceUnitId  The unit the path names.
     * @return ServiceUnit|Refusal A refusal with code `unitNumberTaken` naming `number` for a number another
     *                             unit of the service not retired has.
     */
    public function __invoke(ChangeServiceUnitRequest $request, ServiceUnitRecord $serviceUnitId): ServiceUnit|Refusal
    {
        $unit = $this->units->change($serviceUnitId, $request->number(), $request->location());

        return $unit instanceof Refusal ? $unit : $this->answers->unit($unit);
    }
}
