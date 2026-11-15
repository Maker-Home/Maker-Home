<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\ServiceHoldings;

use App\Http\Resources\ServiceHoldings\ServiceUnitHolding;
use App\Models\Services\ServiceUnit;
use App\Services\Services\ServiceHoldingAnswers;

/**
 * Read a unit of an extra service with who holds it (docs/design.md SVC-12): the unit, the holding that
 * holds it, and whether it is paid, which answers "whose tote is this?". The holding, which names its
 * holder, is given only to a caller who may see that holder's account, and is null for any other, as it is
 * for a unit no holding holds (SEC-10, R129).
 */
final readonly class ReadServiceUnit
{
    /**
     * @param  ServiceHoldingAnswers  $answers  The answer.
     */
    public function __construct(private ServiceHoldingAnswers $answers) {}

    /**
     * The unit and who holds it.
     *
     * @param  ServiceUnit  $serviceUnitId  The unit the path names.
     */
    public function __invoke(ServiceUnit $serviceUnitId): ServiceUnitHolding
    {
        return $this->answers->unit($serviceUnitId);
    }
}
