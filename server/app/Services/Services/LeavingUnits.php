<?php

declare(strict_types=1);

namespace App\Services\Services;

use App\Contracts\Queues\LeavingSource;
use App\Enums\Queues\HeldType;
use App\Support\Queues\HeldCount;

/**
 * The units of extra services a person still holds, for the Leaving queue (docs/design.md MEM-19, SVC-6,
 * SVC-8): each unit a holding of theirs took and an admin has not yet found empty, whether the holding
 * runs on, has ended or has expired, since the unit is held until it is found empty.
 */
final readonly class LeavingUnits implements LeavingSource
{
    /**
     * @param  ServiceHoldingReader  $holdings  Which holdings hold a unit.
     */
    public function __construct(private ServiceHoldingReader $holdings) {}

    /**
     * Units.
     */
    #[\Override]
    public function type(): HeldType
    {
        return HeldType::Unit;
    }

    /**
     * How many units each person holds, and since the oldest holding of them was taken.
     *
     * @param  ?list<int>  $personKeys  The people's row keys; null for everyone.
     * @return array<int, HeldCount>
     */
    #[\Override]
    public function heldBy(?array $personKeys): array
    {
        if ($personKeys === []) {
            return [];
        }
        $counts = [];
        $since = [];
        foreach ($this->holdings->holdingUnits($personKeys) as $holding) {
            $key = $holding->holder_person_id;
            $counts[$key] = ($counts[$key] ?? 0) + 1;
            $taken = $holding->created_at->toDateTimeImmutable();
            $since[$key] = isset($since[$key]) ? min($since[$key], $taken) : $taken;
        }
        $held = [];
        foreach ($counts as $key => $count) {
            $held[$key] = new HeldCount(HeldType::Unit, $count, $since[$key]);
        }

        return $held;
    }
}
