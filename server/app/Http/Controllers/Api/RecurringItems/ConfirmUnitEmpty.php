<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\RecurringItems;

use App\Contracts\People\PersonRecords;
use App\Http\Resources\RecurringItems\ItemUnitHolding;
use App\Models\Items\ItemUnit;
use App\Services\Items\RecurringItemAnswers;
use App\Services\Items\RecurringItems;
use App\Support\Api\Caller;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Confirm a unit of an extra item found empty (docs/design.md SVC-8, SVC-6): its holding has ended or
 * expired and whatever was in it was cleared, so the unit is free from now on, and the holding stands
 * ended. Recorded under the admin who confirms it. It takes an `Idempotency-Key`, and is refused without
 * one, so a second press is answered as the first.
 */
final readonly class ConfirmUnitEmpty
{
    /**
     * @param  RecurringItems  $holdings  Records the confirming.
     * @param  RecurringItemAnswers  $answers  The answer.
     * @param  PersonRecords  $people  The admin.
     */
    public function __construct(
        private RecurringItems $holdings,
        private RecurringItemAnswers $answers,
        private PersonRecords $people,
    ) {}

    /**
     * Confirm it.
     *
     * @param  Request  $request  The call, which takes no input.
     * @param  ItemUnit  $itemUnitId  The unit the path names.
     * @return ItemUnitHolding|Refusal A refusal: `unitNotHeld` for a unit no holding holds;
     *                                 `recurringItemStillRuns` for a unit whose holding is active or in grace, or whose last payment is not settled.
     */
    public function __invoke(Request $request, ItemUnit $itemUnitId): ItemUnitHolding|Refusal
    {
        $callerId = Caller::of($request)->personId;
        $by = $callerId === null ? null : $this->people->find($callerId->value);
        $release = $this->holdings->confirmEmpty($itemUnitId, $by);

        return $release instanceof Refusal ? $release : $this->answers->unit($itemUnitId, Caller::of($request));
    }
}
