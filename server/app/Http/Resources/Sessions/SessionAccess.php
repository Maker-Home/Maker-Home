<?php

declare(strict_types=1);

namespace App\Http\Resources\Sessions;

use App\Http\Resources\Reference;
use App\Support\Contract\Example;
use App\Support\Contract\References;

/**
 * What a registration lets its holder into, as an admin set it (EVT-34, ACC-29): a session's own, or a
 * program's usual arrangement, which a session takes when it is made. With no area
 * and no tool it opens nothing. It also says which doors stay unlocked by themselves, and for how long
 * (EVT-39). What a reader then allows is the access decision's.
 */
#[Example(['startsBeforeSeconds' => 900, 'endsAfterSeconds' => 900, 'instructorFirstAtOutsideDoors' => false])]
final readonly class SessionAccess
{
    /**
     * @param  list<Reference>  $areas  The areas whose readers it opens, by name, 25 at most.
     * @param  list<SessionAccessTool>  $tools  The tools it opens, by name, 25 at most.
     * @param  int  $startsBeforeSeconds  How long before the session starts the window opens, in seconds, 0 to 7,200.
     * @param  int  $endsAfterSeconds  How long after the session ends the window closes, in seconds, 0 to 7,200.
     * @param  bool  $instructorFirstAtOutsideDoors  Whether an outside door, the way into an area inside no other, opens only once an instructor of the session has badged in at the building.
     * @param  list<SessionAccessUnlock>  $unlockAreas  The doors that stay unlocked by themselves, each one of the areas, with how long, by the area's name; none where no door does.
     */
    public function __construct(
        #[References('area')] public array $areas,
        public array $tools,
        public int $startsBeforeSeconds,
        public int $endsAfterSeconds,
        public bool $instructorFirstAtOutsideDoors,
        public array $unlockAreas,
    ) {}
}
