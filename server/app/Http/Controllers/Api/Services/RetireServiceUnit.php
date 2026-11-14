<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Services;

use App\Http\Resources\Services\ServiceUnit;
use App\Models\Services\ServiceUnit as ServiceUnitRecord;
use App\Services\Services\ServiceAnswers;
use App\Services\Services\ServiceUnits;
use App\Support\Refusal;

/**
 * Retire a unit of an extra service (docs/design.md SVC-1, SVC-12): it is never free again, and its
 * number may be given to another unit. It is kept, so a holding that named it still names it. A held unit
 * is not retired: its holding ends and it is found empty first. A unit retired already is answered as it
 * is.
 */
final readonly class RetireServiceUnit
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
     * Retire it.
     *
     * @param  ServiceUnitRecord  $serviceUnitId  The unit the path names.
     * @return ServiceUnit|Refusal A refusal with code `unitHeld` for a unit that is held.
     */
    public function __invoke(ServiceUnitRecord $serviceUnitId): ServiceUnit|Refusal
    {
        $unit = $this->units->retire($serviceUnitId);

        return $unit instanceof Refusal ? $unit : $this->answers->unit($unit);
    }
}
