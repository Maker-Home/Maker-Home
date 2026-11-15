<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\ServiceHoldings;

use App\Http\Resources\ServiceHoldings\ServiceHolding;
use App\Models\Services\ServiceHolding as ServiceHoldingRecord;
use App\Services\Services\ServiceHoldingAnswers;
use App\Services\Services\ServiceHoldings;

/**
 * End a holding of an extra service (docs/design.md SVC-8): it renews no more and runs to the end of what
 * is paid, with nothing given back; its unit stays held until an admin finds it empty. A member ends their
 * own, and the person who pays for them theirs. A holding asked to end already, or ended, is answered as it
 * is, so a second press changes nothing.
 */
final readonly class EndServiceHolding
{
    /**
     * @param  ServiceHoldings  $holdings  Asks to end it.
     * @param  ServiceHoldingAnswers  $answers  The answer.
     */
    public function __construct(
        private ServiceHoldings $holdings,
        private ServiceHoldingAnswers $answers,
    ) {}

    /**
     * Ask to end it.
     *
     * @param  ServiceHoldingRecord  $serviceHoldingId  The holding the path names.
     */
    public function __invoke(ServiceHoldingRecord $serviceHoldingId): ServiceHolding
    {
        return $this->answers->holding($this->holdings->end($serviceHoldingId));
    }
}
