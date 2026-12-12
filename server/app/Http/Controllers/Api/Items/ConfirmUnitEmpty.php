<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Items;

use App\Http\Requests\Items\ConfirmUnitEmptyRequest;
use App\Http\Resources\RecurringItems\ItemUnitHolding;
use App\Models\Items\ItemUnit;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Items\RecurringItemResources;
use App\Services\Items\RecurringItems;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Confirm a unit of an extra item found empty (docs/design.md SVC-8, SVC-6): its holding has ended or
 * expired and whatever was in it was cleared, so the unit is free from now on, and the holding stands
 * ended. Recorded under the admin who confirms it, with the line they write of what was found in it and what
 * became of it, where there was anything to say (SVC-15); the holder is told nothing more about clearing it. It takes an `Idempotency-Key`, and is refused without
 * one, so a second press is answered as the first.
 *
 * An integration key given the permission confirms one too, and the release records the key as who
 * confirmed it (API-22). Until the migration that keeps the key has run, a key is refused as unavailable.
 */
final readonly class ConfirmUnitEmpty
{
    /**
     * @param  RecurringItems  $holdings  Records the confirming.
     * @param  RecurringItemResources  $resources  The answer.
     * @param  ActedByCaller  $actors  Who confirms it: the caller's person, or an integration key.
     * @param  KeyColumns  $keyColumns  Whether the record keeps the key yet.
     */
    public function __construct(
        private RecurringItems $holdings,
        private RecurringItemResources $resources,
        private ActedByCaller $actors,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * Confirm it.
     *
     * @param  ConfirmUnitEmptyRequest  $request  The line written, if any.
     * @param  ItemUnit  $itemUnitId  The unit the path names.
     * @return ItemUnitHolding|Refusal A refusal: `unavailable` for a key while the update that keeps it has not run; `unitNotHeld` for a unit no holding holds;
     *                                 `recurringItemStillRuns` for a unit whose holding is active or in grace, or whose last payment is not settled.
     */
    public function __invoke(ConfirmUnitEmptyRequest $request, ItemUnit $itemUnitId): ItemUnitHolding|Refusal
    {
        $by = $this->actors->of(Caller::of($request));
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $pending = $this->keyColumns->refusal($by, 'confirm units empty', ['unit_releases.confirmed_by_integration_key_id']);
        if ($pending !== null) {
            return $pending;
        }
        $release = $this->holdings->confirmEmpty($itemUnitId, $by, $request->note());

        return $release instanceof Refusal ? $release : $this->resources->unit($itemUnitId, Caller::of($request));
    }
}
