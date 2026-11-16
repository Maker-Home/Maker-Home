<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use App\Enums\Catalogue\HoldingLimitType;
use App\Models\Areas\Area;
use App\Support\Areas\AreaChain;
use App\Support\Permissions\HoldingLimit;

/**
 * A record under the limits of the areas of its chain (docs/design.md ACC-29, PRM-5, D284, D285): a
 * holding limited to an area reaches the area itself and everything inside it, so a record is under a
 * limit that names its area or any area above it. An area's chain starts at itself, a tool's at its
 * area, and hardware's at the area it belongs to. A record in no area is under no limit, so only a caller
 * who holds the permission for every record reaches it.
 */
trait UnderAreaLimit
{
    /** The chain of its area, where an answer read it already for a page of records; null to read it when asked. */
    private ?AreaChain $chainKnown = null;

    /**
     * Keep the chain of its area, read already with the chains of the other records of a page, so asking
     * whether it is under a limit reads nothing more.
     *
     * @param  AreaChain  $chain  The chain of {@see limitArea()}.
     */
    public function knowChain(AreaChain $chain): void
    {
        $this->chainKnown = $chain;
    }

    /**
     * The area its chain starts at; null for none.
     */
    abstract public function limitArea(): ?Area;

    /**
     * Whether it is under one of the limits: a limit to an area of its chain.
     *
     * @param  list<HoldingLimit>  $limits  The limits the caller's holdings carry.
     */
    #[\Override]
    public function isUnderLimits(array $limits): bool
    {
        $start = $this->limitArea();
        if ($start === null || $limits === []) {
            return false;
        }
        $chain = $this->chainKnown !== null && ($this->chainKnown->areas[0] ?? null)?->id === $start->id ? $this->chainKnown : $start->chain();
        foreach ($chain->publicIds() as $areaId) {
            foreach ($limits as $limit) {
                if ($limit->equals(new HoldingLimit(HoldingLimitType::Area, $areaId))) {
                    return true;
                }
            }
        }

        return false;
    }
}
