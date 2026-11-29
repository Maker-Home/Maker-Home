<?php

declare(strict_types=1);

namespace App\Support\Access;

use App\Models\Areas\Area;
use App\Models\Tools\Tool;
use App\Services\Access\AccessDecision;
use App\Support\Areas\AreaChain;

/**
 * The one decider's second question (docs/design.md EVT-39, HW-16, ACC-1, ACC-12, HW-9): is the place a
 * piece of hardware is located at kept unlocked by itself at this moment, and until when. It names no
 * person. The place is in service or not as the chain's mark says, as {@see AccessQuestion::atPlace()} reads
 * it, the hardware asking is in a demonstration or not, and an admin's unlock of that piece holds or not.
 * An area and a tool are each unlocked; nowhere is asked about and answered locked. It is asked of
 * {@see AccessDecision} and nothing else.
 */
final readonly class UnlockQuestion
{
    /**
     * @param  Tool|Area|null  $place  Where the hardware is located; null for nowhere.
     * @param  \DateTimeImmutable  $at  The moment asked about.
     * @param  bool  $inService  Whether the place is in service: false while it, or an area above it, is marked out of service.
     * @param  bool  $inDemonstration  Whether the hardware asking is in a demonstration at the moment.
     * @param  ?HandUnlock  $byHand  An admin's unlock of the hardware asking that holds at the moment; null for none.
     */
    public function __construct(
        public Tool|Area|null $place,
        public \DateTimeImmutable $at,
        public bool $inService,
        public bool $inDemonstration,
        public ?HandUnlock $byHand = null,
    ) {}

    /**
     * The question at an area, in service where no mark is in force on it or above it.
     *
     * @param  Area  $area  The area the hardware is located at.
     * @param  AreaChain  $chain  The area and every area above it.
     * @param  \DateTimeImmutable  $at  The moment asked about.
     * @param  bool  $inDemonstration  Whether the hardware asking is in a demonstration at the moment.
     */
    public static function atArea(Area $area, AreaChain $chain, \DateTimeImmutable $at, bool $inDemonstration): self
    {
        return self::atPlace($area, $chain, $at, $inDemonstration);
    }

    /**
     * The question wherever the hardware is located: an area, a tool, or nowhere.
     *
     * @param  Tool|Area|null  $place  Where the hardware is located; null for nowhere.
     * @param  AreaChain  $chain  The place's areas: the area and every area above it, a tool's area and every area above it, empty for nowhere.
     * @param  \DateTimeImmutable  $at  The moment asked about.
     * @param  bool  $inDemonstration  Whether the hardware asking is in a demonstration at the moment.
     * @param  ?HandUnlock  $byHand  An admin's unlock of the hardware asking that holds at the moment; null for none.
     */
    public static function atPlace(Tool|Area|null $place, AreaChain $chain, \DateTimeImmutable $at, bool $inDemonstration, ?HandUnlock $byHand = null): self
    {
        return new self($place, $at, $place === null || $chain->markAt($place) === null, $inDemonstration, $byHand);
    }
}
