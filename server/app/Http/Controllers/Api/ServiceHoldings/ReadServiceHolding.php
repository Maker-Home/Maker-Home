<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\ServiceHoldings;

use App\Http\Resources\ServiceHoldings\ServiceHolding;
use App\Models\Services\ServiceHolding as ServiceHoldingRecord;
use App\Services\Services\ServiceHoldingAnswers;

/**
 * Read a holding of an extra service (docs/design.md SVC-4, SVC-8, SVC-12): who holds it and who pays for
 * it, its unit, where it stands today, its last paid day and the next it falls due. It is its holder's
 * account: a holding the caller may not reach is answered not found, as an id that names nothing (SEC-10).
 */
final readonly class ReadServiceHolding
{
    /**
     * @param  ServiceHoldingAnswers  $answers  The answer.
     */
    public function __construct(private ServiceHoldingAnswers $answers) {}

    /**
     * The holding.
     *
     * @param  ServiceHoldingRecord  $serviceHoldingId  The holding the path names.
     */
    public function __invoke(ServiceHoldingRecord $serviceHoldingId): ServiceHolding
    {
        return $this->answers->holding($serviceHoldingId);
    }
}
