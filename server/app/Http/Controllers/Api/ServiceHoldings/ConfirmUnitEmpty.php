<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\ServiceHoldings;

use App\Contracts\People\PersonRecords;
use App\Http\Resources\ServiceHoldings\ServiceUnitHolding;
use App\Models\Services\ServiceUnit;
use App\Services\Services\ServiceHoldingAnswers;
use App\Services\Services\ServiceHoldings;
use App\Support\Api\Caller;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Confirm a unit of an extra service found empty (docs/design.md SVC-8, SVC-6): its holding has ended or
 * expired and whatever was in it was cleared, so the unit is free from now on, and the holding stands
 * ended. Recorded under the admin who confirms it. It takes an `Idempotency-Key`, and is refused without
 * one, so a second press is answered as the first.
 */
final readonly class ConfirmUnitEmpty
{
    /**
     * @param  ServiceHoldings  $holdings  Records the confirming.
     * @param  ServiceHoldingAnswers  $answers  The answer.
     * @param  PersonRecords  $people  The admin.
     */
    public function __construct(
        private ServiceHoldings $holdings,
        private ServiceHoldingAnswers $answers,
        private PersonRecords $people,
    ) {}

    /**
     * Confirm it.
     *
     * @param  Request  $request  The call, which takes no input.
     * @param  ServiceUnit  $serviceUnitId  The unit the path names.
     * @return ServiceUnitHolding|Refusal A refusal: `unitNotHeld` for a unit no holding holds;
     *                                    `holdingStillRuns` for a unit whose holding is active or in grace.
     */
    public function __invoke(Request $request, ServiceUnit $serviceUnitId): ServiceUnitHolding|Refusal
    {
        $callerId = Caller::of($request)->personId;
        $by = $callerId === null ? null : $this->people->find($callerId->value);
        $release = $this->holdings->confirmEmpty($serviceUnitId, $by);

        return $release instanceof Refusal ? $release : $this->answers->unit($serviceUnitId);
    }
}
